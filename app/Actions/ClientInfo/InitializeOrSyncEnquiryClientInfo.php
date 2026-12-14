<?php

namespace App\Actions\ClientInfo;

use App\Enums\RecordStatus;
use App\Models\ClientInfoTemplate;
use App\Models\Enquiry;
use App\Models\EnquiryClientInfoDocument;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\ClientInfo\ClientInfoTemplateMatcher;
use App\Services\ClientInfo\EnquiryChecklistReconciler;
use App\Services\ClientInfo\ServiceDocumentChecklistResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InitializeOrSyncEnquiryClientInfo
{
    public function __construct(
        private ClientInfoTemplateMatcher $matcher,
        private BuildEnquiryClientInfoPayload $builder,
        private AuditLogger $audit,
        private ServiceDocumentChecklistResolver $checklistResolver,
        private EnquiryChecklistReconciler $checklistReconciler,
    ) {}

    public function syncForEnquiry(Enquiry $enquiry, User $actor, bool $forceOnUnedited = false): EnquiryClientInfoDocument
    {
        return DB::transaction(function () use ($enquiry, $actor, $forceOnUnedited) {
            $doc = EnquiryClientInfoDocument::query()
                ->where('enquiry_id', $enquiry->id)
                ->lockForUpdate()
                ->first();

            $serviceChanged = $doc !== null && (int) ($doc->service_id_snapshot ?? 0) !== (int) ($enquiry->service_id ?? 0);

            if ($doc !== null && ! $serviceChanged && ! $forceOnUnedited) {
                return $doc;
            }

            // Never silently overwrite an enquiry working copy that already has manual edits.
            // Reconcile automatically ONLY when no customized entries would be replaced or removed;
            // otherwise record a pending reconciliation preview requiring explicit confirmation.
            if ($doc !== null && $doc->has_manual_edits) {
                if ($serviceChanged) {
                    $enquiry->loadMissing('service');
                    $payload = $doc->payload_json ?? [];
                    $pendingSync = $payload['service_checklist_sync'] ?? null;

                    if (
                        is_array($pendingSync)
                        && ($pendingSync['pending'] ?? false) === true
                        && (int) ($pendingSync['to_service_id'] ?? 0) === (int) ($enquiry->service_id ?? 0)
                    ) {
                        return $doc;
                    }

                    $docList = $payload['document_list'] ?? [
                        'annexure_label' => 'Annexure - A',
                        'title' => '*MPCB INDUSTRY DOCUMENT LIST*',
                        'items' => [],
                        'closing_note' => null,
                    ];

                    $plan = $this->checklistReconciler->analyze(
                        $docList['items'] ?? [],
                        $doc->service_id_snapshot,
                        $enquiry->service_id,
                        $enquiry->service?->name,
                    );

                    if ($plan['requires_confirmation']) {
                        unset($plan['auto_merged_items']);
                        $payload['service_checklist_sync'] = $plan;
                        $doc->pending_template_review = true;
                        $doc->payload_json = $payload;
                        $doc->save();

                        $this->audit->log(
                            action: 'enquiry.client_info_checklist_reconciliation_pending',
                            subject: $enquiry,
                            newValues: [
                                'file_code' => $enquiry->displayIdentifier(),
                                'from_service_id' => $doc->service_id_snapshot,
                                'to_service_id' => $enquiry->service_id,
                                'at_risk_customized_count' => count($plan['at_risk_customized']),
                            ],
                            actor: $actor,
                            portal: $actor->portal,
                        );
                    } else {
                        $docList['items'] = $plan['auto_merged_items'];
                        $payload['document_list'] = $docList;
                        unset($payload['service_checklist_sync']);

                        $doc->service_id_snapshot = $enquiry->service_id;
                        $doc->pending_template_review = true;
                        $doc->payload_json = $payload;
                        $doc->save();

                        $this->audit->log(
                            action: 'enquiry.client_info_template_review_flagged',
                            subject: $enquiry,
                            newValues: [
                                'file_code' => $enquiry->displayIdentifier(),
                                'service_id' => $enquiry->service_id,
                                'reason' => 'Service changed: unmodified checklist entries updated while preserving custom items and sections.',
                            ],
                            actor: $actor,
                            portal: $actor->portal,
                        );
                    }
                }

                return $doc;
            }

            $match = $this->matcher->match(
                $enquiry,
                $doc?->application_type,
                $doc?->project_activity,
                $doc?->location_type,
            );

            $target = $doc ?? new EnquiryClientInfoDocument;
            $target->enquiry_id = $enquiry->id;
            $target->service_id_snapshot = $enquiry->service_id;
            $target->pending_template_review = false;
            $target->has_manual_edits = false;

            if ($match['status'] === 'matched' && $match['template'] !== null && $match['template']->currentRevision !== null) {
                $template = $match['template'];
                $revision = $template->currentRevision;
                $built = $this->builder->build($enquiry, $revision);

                $target->client_info_template_id = $template->id;
                $target->client_info_template_revision_id = $revision->id;
                $target->template_revision_number = $revision->revision_number;
                $target->template_name_snapshot = $template->name;
                $target->fee_schedule_id_snapshot = $built['fee_schedule_id'];
                $target->fee_schedule_government_fee = $built['government_fee'];
                $target->fee_schedule_consultancy_fee = $built['consultancy_fee'];
                $target->application_type = $target->application_type ?? $template->application_type;
                $target->project_activity = $target->project_activity ?? $template->project_activity;
                $target->location_type = $target->location_type ?? $template->location_type;
                $target->header_subtitle = $built['payload']['header_subtitle'] ?? null;
                $target->payload_json = $built['payload'];
                $target->template_status = 'matched';
            } else {
                $target->client_info_template_id = null;
                $target->client_info_template_revision_id = null;
                $target->template_revision_number = null;
                $target->template_name_snapshot = null;
                $target->fee_schedule_id_snapshot = null;
                $target->fee_schedule_government_fee = null;
                $target->fee_schedule_consultancy_fee = null;
                $target->payload_json = [
                    'header_subtitle' => null,
                    'document_list' => [
                        'annexure_label' => 'Annexure - A',
                        'title' => '*MPCB INDUSTRY DOCUMENT LIST*',
                        'items' => $this->checklistResolver->resolveChecklistItems(
                            $enquiry->service_id,
                            [],
                            serviceChanged: true,
                        ),
                        'closing_note' => null,
                    ],
                    'fee_structure' => [
                        'title' => 'MPCB INDUSTRIES FEE STRUCTURE',
                        'subtitle' => null,
                        'bands' => [],
                        'closing_note' => null,
                        'fee_schedule' => ['configured' => false, 'id' => null, 'government_fee' => null, 'consultancy_fee' => null],
                    ],
                    'sections' => [],
                ];
                $target->template_status = $match['status'];
            }

            $target->save();

            return $target;
        });
    }

    public function reapplyTemplate(
        Enquiry $enquiry,
        ClientInfoTemplate $template,
        User $actor,
        bool $preserveCustomNotes = true,
    ): EnquiryClientInfoDocument {
        $template->loadMissing('currentRevision');

        if ($template->status !== RecordStatus::Active || $template->currentRevision === null) {
            throw ValidationException::withMessages([
                'template_id' => 'Choose an active template with a published revision.',
            ]);
        }

        if ($template->service_id !== null && $enquiry->service_id !== null && (int) $template->service_id !== (int) $enquiry->service_id) {
            throw ValidationException::withMessages([
                'template_id' => 'The selected template belongs to a different service.',
            ]);
        }

        return DB::transaction(function () use ($enquiry, $template, $actor, $preserveCustomNotes) {
            $doc = EnquiryClientInfoDocument::query()
                ->where('enquiry_id', $enquiry->id)
                ->lockForUpdate()
                ->first();

            if ($doc === null) {
                $doc = new EnquiryClientInfoDocument;
                $doc->enquiry_id = $enquiry->id;
            }

            $preservedCustomSections = [];
            $preservedCustomDocs = [];
            if ($preserveCustomNotes && is_array($doc->payload_json ?? null)) {
                $preservedCustomSections = collect($doc->payload_json['sections'] ?? [])
                    ->filter(fn (array $section): bool => ($section['is_custom'] ?? false) === true)
                    ->values()
                    ->all();

                $preservedCustomDocs = collect($doc->payload_json['document_list']['items'] ?? [])
                    ->filter(fn ($item): bool => is_array($item) && ($item['source_type'] ?? '') === 'custom')
                    ->values()
                    ->all();
            }

            $revision = $template->currentRevision;
            $built = $this->builder->build($enquiry, $revision);
            $payload = $built['payload'];

            if ($preservedCustomDocs !== []) {
                $mergedDocs = collect($payload['document_list']['items'] ?? [])
                    ->concat($preservedCustomDocs)
                    ->values()
                    ->map(function (array $row, int $idx): array {
                        $row['display_order'] = $idx + 1;

                        return $row;
                    })
                    ->all();
                $payload['document_list']['items'] = $mergedDocs;
            }

            if ($preservedCustomSections !== []) {
                $existingKeys = collect($payload['sections'])->pluck('section_key')->filter()->all();
                $maxOrder = collect($payload['sections'])->max('display_order') ?? 1;
                foreach ($preservedCustomSections as $custom) {
                    $maxOrder++;
                    $custom['is_custom'] = true;
                    $custom['display_order'] = $maxOrder;
                    if (in_array($custom['section_key'] ?? '', $existingKeys, true)) {
                        $custom['section_key'] = ($custom['section_key'] ?? 'custom').'_enquiry_'.$maxOrder;
                    }
                    $existingKeys[] = $custom['section_key'];
                    $payload['sections'][] = $custom;
                }
            }

            $preservedAny = $preservedCustomSections !== [] || $preservedCustomDocs !== [];

            $doc->client_info_template_id = $template->id;
            $doc->client_info_template_revision_id = $revision->id;
            $doc->template_revision_number = $revision->revision_number;
            $doc->template_name_snapshot = $template->name;
            $doc->service_id_snapshot = $enquiry->service_id;
            $doc->fee_schedule_id_snapshot = $built['fee_schedule_id'];
            $doc->fee_schedule_government_fee = $built['government_fee'];
            $doc->fee_schedule_consultancy_fee = $built['consultancy_fee'];
            $doc->application_type = $template->application_type;
            $doc->project_activity = $template->project_activity;
            $doc->location_type = $template->location_type;
            $doc->header_subtitle = $payload['header_subtitle'] ?? null;
            $doc->payload_json = $payload;
            $doc->template_status = $preservedAny ? 'customized' : 'matched';
            $doc->has_manual_edits = $preservedAny;
            $doc->pending_template_review = false;
            $doc->last_edited_by = $actor->id;
            $doc->last_edited_at = now();
            $doc->save();

            $this->audit->log(
                action: 'enquiry.client_info_template_applied',
                subject: $enquiry,
                newValues: [
                    'file_code' => $enquiry->displayIdentifier(),
                    'template_id' => $template->id,
                    'template_revision_id' => $revision->id,
                    'revision_number' => $revision->revision_number,
                    'preserved_custom_notes_count' => count($preservedCustomSections),
                    'preserved_custom_docs_count' => count($preservedCustomDocs),
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $doc;
        });
    }

    /**
     * Explicitly reconcile the enquiry checklist after a Requested Service change,
     * preserving custom items and either converting or removing incompatible customized defaults.
     */
    public function reconcileServiceChecklist(
        Enquiry $enquiry,
        User $actor,
        string $atRiskStrategy = 'keep_as_custom',
    ): EnquiryClientInfoDocument {
        $strategy = in_array($atRiskStrategy, ['keep_as_custom', 'remove_customized'], true)
            ? $atRiskStrategy
            : 'keep_as_custom';

        return DB::transaction(function () use ($enquiry, $actor, $strategy) {
            $doc = EnquiryClientInfoDocument::query()
                ->where('enquiry_id', $enquiry->id)
                ->lockForUpdate()
                ->first();

            if ($doc === null) {
                return $this->syncForEnquiry($enquiry, $actor);
            }

            $payload = $doc->payload_json ?? [];
            $docList = $payload['document_list'] ?? [
                'annexure_label' => 'Annexure - A',
                'title' => '*MPCB INDUSTRY DOCUMENT LIST*',
                'items' => [],
                'closing_note' => null,
            ];

            $docList['items'] = $this->checklistReconciler->apply(
                $docList['items'] ?? [],
                $doc->service_id_snapshot,
                $enquiry->service_id,
                $strategy,
            );

            $payload['document_list'] = $docList;
            unset($payload['service_checklist_sync']);

            $doc->service_id_snapshot = $enquiry->service_id;
            $doc->payload_json = $payload;
            $doc->has_manual_edits = true;
            $doc->pending_template_review = false;
            $doc->last_edited_by = $actor->id;
            $doc->last_edited_at = now();
            $doc->save();

            $this->audit->log(
                action: 'enquiry.client_info_checklist_reconciled',
                subject: $enquiry,
                newValues: [
                    'file_code' => $enquiry->displayIdentifier(),
                    'service_id' => $enquiry->service_id,
                    'at_risk_strategy' => $strategy,
                    'resulting_item_count' => count($docList['items']),
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $doc->fresh(['template', 'templateRevision', 'lastEditor', 'lastGenerator', 'versions.generator']);
        });
    }
}
