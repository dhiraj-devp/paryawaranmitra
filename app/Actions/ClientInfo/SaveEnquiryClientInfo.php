<?php

namespace App\Actions\ClientInfo;

use App\Models\Enquiry;
use App\Models\EnquiryClientInfoDocument;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\ClientInfo\ClientInfoBlockNormalizer;
use App\Services\ClientInfo\InvestmentFeeBandValidator;
use App\Services\ClientInfo\ServiceDocumentChecklistResolver;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SaveEnquiryClientInfo
{
    public function __construct(
        private AuditLogger $audit,
        private InvestmentFeeBandValidator $feeValidator,
        private InitializeOrSyncEnquiryClientInfo $syncAction,
        private ClientInfoBlockNormalizer $blockNormalizer,
        private ServiceDocumentChecklistResolver $checklistResolver,
    ) {}

    /**
     * Save structured edits directly to the enquiry's independent working copy.
     * Master templates, other enquiries, clients, and industry units are never modified.
     *
     * @param  array<string, mixed>  $input
     */
    public function execute(Enquiry $enquiry, array $input, User $actor): EnquiryClientInfoDocument
    {
        [$capitalInvestment, $feeBands] = $this->normalizeContextInputs($input);

        return DB::transaction(function () use ($enquiry, $input, $actor, $capitalInvestment, $feeBands) {
            $doc = EnquiryClientInfoDocument::query()
                ->where('enquiry_id', $enquiry->id)
                ->lockForUpdate()
                ->first();

            if ($doc === null) {
                $doc = $this->syncAction->syncForEnquiry($enquiry, $actor);
            }

            $payload = $this->buildPayload($enquiry, $doc, $input, $feeBands);
            $hasPendingSync = (bool) ($payload['service_checklist_sync']['pending'] ?? false);

            if (! $hasPendingSync) {
                $doc->service_id_snapshot = $enquiry->service_id;
                $doc->pending_template_review = false;
            }
            $doc->application_type = $this->blank($input['application_type'] ?? null);
            $doc->project_activity = $this->blank($input['project_activity'] ?? null);
            $doc->location_type = $this->blank($input['location_type'] ?? null);
            $doc->capital_investment_lakhs = $capitalInvestment;
            $doc->header_subtitle = $payload['header_subtitle'];
            $doc->payload_json = $payload;
            $doc->template_status = 'customized';
            $doc->has_manual_edits = true;
            $doc->last_edited_by = $actor->id;
            $doc->last_edited_at = now();
            $doc->save();

            $this->audit->log(
                action: 'enquiry.client_info_updated',
                subject: $enquiry,
                newValues: [
                    'file_code' => $enquiry->displayIdentifier(),
                    'template_revision_id' => $doc->client_info_template_revision_id,
                    'template_status' => $doc->template_status,
                    'capital_investment_lakhs' => $capitalInvestment,
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $doc->fresh(['template', 'templateRevision', 'lastEditor', 'lastGenerator', 'versions.generator']);
        });
    }

    /**
     * Build an unsaved transient EnquiryClientInfoDocument for draft PDF preview without mutating DB state.
     *
     * @param  array<string, mixed>  $input
     */
    public function buildTransientDocument(
        Enquiry $enquiry,
        array $input,
        ?EnquiryClientInfoDocument $existing = null,
    ): EnquiryClientInfoDocument {
        [$capitalInvestment, $feeBands] = $this->normalizeContextInputs($input);

        $base = $existing ?? $enquiry->clientInfoDocument ?? new EnquiryClientInfoDocument;
        $payload = $this->buildPayload($enquiry, $base, $input, $feeBands);

        $doc = new EnquiryClientInfoDocument;
        $doc->enquiry_id = $enquiry->id;
        $doc->client_info_template_id = $base->client_info_template_id;
        $doc->client_info_template_revision_id = $base->client_info_template_revision_id;
        $doc->template_revision_number = $base->template_revision_number;
        $doc->template_name_snapshot = $base->template_name_snapshot;
        $doc->service_id_snapshot = $enquiry->service_id;
        $doc->fee_schedule_id_snapshot = $base->fee_schedule_id_snapshot;
        $doc->fee_schedule_government_fee = $base->fee_schedule_government_fee;
        $doc->fee_schedule_consultancy_fee = $base->fee_schedule_consultancy_fee;
        $doc->application_type = $this->blank($input['application_type'] ?? null);
        $doc->project_activity = $this->blank($input['project_activity'] ?? null);
        $doc->location_type = $this->blank($input['location_type'] ?? null);
        $doc->capital_investment_lakhs = $capitalInvestment;
        $doc->header_subtitle = $payload['header_subtitle'];
        $doc->payload_json = $payload;
        $doc->template_status = 'customized';
        $doc->has_manual_edits = true;

        return $doc;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: ?string, 1: list<array<string, mixed>>}
     */
    private function normalizeContextInputs(array $input): array
    {
        $capitalInvestment = null;
        $rawCapital = $input['capital_investment_lakhs'] ?? null;
        if ($rawCapital !== null && trim((string) $rawCapital) !== '') {
            try {
                $capitalInvestment = Decimal::normalize((string) $rawCapital);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'capital_investment_lakhs' => 'Capital investment must be a valid non-negative number in Lakhs.',
                ]);
            }
        }

        $rawBands = $input['fee_bands'] ?? [];
        $feeBands = $rawBands !== [] ? $this->feeValidator->validateAndNormalize($rawBands) : [];

        return [$capitalInvestment, $feeBands];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $feeBands
     * @return array<string, mixed>
     */
    private function buildPayload(Enquiry $enquiry, EnquiryClientInfoDocument $doc, array $input, array $feeBands): array
    {
        $existingPayload = $doc->payload_json ?? [];
        $existingDocList = $existingPayload['document_list'] ?? [];
        $existingFee = $existingPayload['fee_structure'] ?? [];

        $itemsSubmitted = array_key_exists('document_items', $input)
            || filter_var($input['document_items_submitted'] ?? false, FILTER_VALIDATE_BOOL);

        if ($itemsSubmitted) {
            $docItems = $this->checklistResolver->normalizeSubmittedChecklistItems(
                $enquiry,
                is_array($input['document_items'] ?? null) ? $input['document_items'] : [],
                is_array($existingDocList['items'] ?? null) ? $existingDocList['items'] : [],
            );
        } elseif (is_array($existingDocList['items'] ?? null)) {
            $docItems = $this->checklistResolver->hydrateForUi($existingDocList['items'], $enquiry->service_id);
        } else {
            $docItems = $this->checklistResolver->forServiceId($enquiry->service_id);
        }

        $docLabel = array_key_exists('document_list_label', $input)
            ? $this->blank($input['document_list_label'])
            : ($existingDocList['annexure_label'] ?? 'Annexure - A');

        $docTitle = array_key_exists('document_list_title', $input)
            ? (trim((string) ($input['document_list_title'] ?? '')) ?: '*MPCB INDUSTRY DOCUMENT LIST*')
            : ($existingDocList['title'] ?? '*MPCB INDUSTRY DOCUMENT LIST*');

        $sections = collect($input['sections'] ?? [])
            ->values()
            ->map(function (array $sec, int $idx): array {
                $type = (string) ($sec['section_type'] ?? 'flexible_annexure');
                $isCustom = filter_var($sec['is_custom'] ?? ($type === 'custom'), FILTER_VALIDATE_BOOL);

                $annexureLabel = array_key_exists('annexure_label', $sec)
                    ? $this->blank($sec['annexure_label'])
                    : ($isCustom ? 'Annexure - D' : null);

                $row = [
                    'section_key' => trim((string) ($sec['section_key'] ?? '')) ?: 'annexure_'.($idx + 1),
                    'annexure_label' => $annexureLabel,
                    'section_type' => $type,
                    'heading' => trim((string) ($sec['heading'] ?? 'Section '.($idx + 1))),
                    'subheading' => $this->blank($sec['subheading'] ?? null),
                    'is_optional' => filter_var($sec['is_optional'] ?? $isCustom, FILTER_VALIDATE_BOOL),
                    'is_visible' => filter_var($sec['is_visible'] ?? true, FILTER_VALIDATE_BOOL),
                    'is_custom' => $isCustom,
                    'display_order' => (int) ($sec['display_order'] ?? ($idx + 2)),
                ];

                if (array_key_exists('blocks', $sec)) {
                    $blocks = $this->blockNormalizer->normalizeBlocks($sec['blocks'] ?? []);
                    $derived = $this->blockNormalizer->legacyArraysFromBlocks($blocks);
                    $row['blocks'] = $blocks;
                    $row['paragraphs'] = $derived['paragraphs'];
                    $row['bullets'] = $derived['bullets'];
                    $row['numbered_points'] = $derived['numbered_points'];
                } elseif (filled($sec['blocks_json'] ?? null)) {
                    $decoded = json_decode((string) $sec['blocks_json'], true);
                    $blocks = is_array($decoded) ? $this->blockNormalizer->normalizeBlocks($decoded) : [];
                    $derived = $this->blockNormalizer->legacyArraysFromBlocks($blocks);
                    $row['blocks'] = $blocks;
                    $row['paragraphs'] = $derived['paragraphs'];
                    $row['bullets'] = $derived['bullets'];
                    $row['numbered_points'] = $derived['numbered_points'];
                } else {
                    $row['paragraphs'] = array_key_exists('paragraphs', $sec)
                        ? $this->cleanRepeater($sec['paragraphs'])
                        : $this->splitLines($sec['paragraphs_text'] ?? null);
                    $row['bullets'] = array_key_exists('bullets', $sec)
                        ? $this->cleanRepeater($sec['bullets'])
                        : $this->splitLines($sec['bullets_text'] ?? null);
                    $row['numbered_points'] = array_key_exists('numbered_points', $sec)
                        ? $this->cleanRepeater($sec['numbered_points'])
                        : $this->splitLines($sec['numbered_text'] ?? null);
                }

                return $row;
            })
            ->sortBy('display_order')
            ->values()
            ->all();

        $feeTitle = array_key_exists('fee_structure_title', $input)
            ? (trim((string) ($input['fee_structure_title'] ?? '')) ?: 'MPCB INDUSTRIES FEE STRUCTURE')
            : ($existingFee['title'] ?? 'MPCB INDUSTRIES FEE STRUCTURE');

        $resultPayload = [
            'header_subtitle' => $this->blank($input['header_subtitle'] ?? null),
            'document_list' => [
                'annexure_label' => $docLabel,
                'title' => $docTitle,
                'items' => $docItems,
                'closing_note' => $this->blank($input['document_list_note'] ?? null),
            ],
            'fee_structure' => [
                'title' => $feeTitle,
                'subtitle' => array_key_exists('fee_structure_subtitle', $input)
                    ? $this->blank($input['fee_structure_subtitle'])
                    : ($existingFee['subtitle'] ?? null),
                'bands' => $feeBands,
                'closing_note' => array_key_exists('fee_structure_note', $input)
                    ? $this->blank($input['fee_structure_note'])
                    : ($existingFee['closing_note'] ?? null),
                'fee_schedule' => $existingFee['fee_schedule'] ?? [
                    'configured' => $doc->fee_schedule_id_snapshot !== null,
                    'id' => $doc->fee_schedule_id_snapshot,
                    'government_fee' => $doc->fee_schedule_government_fee !== null ? (string) $doc->fee_schedule_government_fee : null,
                    'consultancy_fee' => $doc->fee_schedule_consultancy_fee !== null ? (string) $doc->fee_schedule_consultancy_fee : null,
                ],
            ],
            'sections' => $sections,
        ];

        if (! empty($existingPayload['service_checklist_sync']['pending'])) {
            $resultPayload['service_checklist_sync'] = $existingPayload['service_checklist_sync'];
        }

        return $resultPayload;
    }

    /**
     * @param  array<int, mixed>|null  $items
     * @return list<string>
     */
    private function cleanRepeater(?array $items): array
    {
        if ($items === null) {
            return [];
        }

        return collect($items)
            ->map(fn ($line): string => trim((string) ($line ?? '')))
            ->filter(fn (string $line): bool => $line !== '')
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function splitLines(?string $text): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }

        return collect(preg_split('/\r\n|\r|\n/', $text) ?: [])
            ->map(fn ($line): string => trim((string) $line))
            ->filter(fn (string $line): bool => $line !== '')
            ->values()
            ->all();
    }

    private function blank(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
