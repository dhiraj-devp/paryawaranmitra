<?php

namespace App\Actions\ClientInfo;

use App\Enums\Portal;
use App\Enums\RecordStatus;
use App\Models\ClientInfoTemplate;
use App\Models\ClientInfoTemplateFeeBand;
use App\Models\ClientInfoTemplateRevision;
use App\Models\ClientInfoTemplateSection;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\ClientInfo\InvestmentFeeBandValidator;
use Illuminate\Support\Facades\DB;

class SaveClientInfoTemplate
{
    public function __construct(
        private AuditLogger $audit,
        private InvestmentFeeBandValidator $feeValidator,
    ) {}

    /**
     * Create a master template or publish a new immutable revision on edit.
     * Existing revisions and enquiry working copies are never altered.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $feeBands
     * @param  array<int, array<string, mixed>>  $sections
     */
    public function execute(
        array $attributes,
        array $feeBands,
        array $sections,
        ?User $actor = null,
        ?ClientInfoTemplate $template = null,
    ): ClientInfoTemplate {
        $normalizedBands = $this->feeValidator->validateAndNormalize($feeBands);

        return DB::transaction(function () use ($attributes, $normalizedBands, $sections, $actor, $template) {
            $creating = $template === null;
            $before = $template?->auditSnapshot();
            $target = $template ?? new ClientInfoTemplate;
            $actorId = $actor?->exists ? $actor->id : null;

            if ($creating) {
                $target->code = strtoupper(trim((string) $attributes['code']));
                $target->created_by = $actorId;
            }

            $target->name = trim((string) $attributes['name']);
            $target->service_id = isset($attributes['service_id']) && $attributes['service_id'] !== '' ? (int) $attributes['service_id'] : null;
            $target->application_type = $this->blank($attributes['application_type'] ?? null);
            $target->project_activity = $this->blank($attributes['project_activity'] ?? null);
            $target->industry_category = $this->blank($attributes['industry_category'] ?? null);
            $target->location_type = $this->blank($attributes['location_type'] ?? null);
            $target->status = isset($attributes['status']) && $attributes['status'] instanceof RecordStatus
                ? $attributes['status']
                : RecordStatus::from((string) ($attributes['status'] ?? RecordStatus::Active->value));
            $target->is_default = filter_var($attributes['is_default'] ?? false, FILTER_VALIDATE_BOOL);
            $target->updated_by = $actorId;
            $target->save();

            $nextRevisionNumber = ((int) $target->revisions()->max('revision_number')) + 1;

            $revision = new ClientInfoTemplateRevision;
            $revision->client_info_template_id = $target->id;
            $revision->revision_number = $nextRevisionNumber;
            $revision->header_subtitle = $this->blank($attributes['header_subtitle'] ?? null);
            $revision->document_list_title = trim((string) ($attributes['document_list_title'] ?? 'MPCB INDUSTRY DOCUMENT LIST'));
            $revision->document_list_note = $this->blank($attributes['document_list_note'] ?? null);
            $revision->fee_structure_title = trim((string) ($attributes['fee_structure_title'] ?? 'MPCB INDUSTRIES FEE STRUCTURE'));
            $revision->fee_structure_subtitle = $this->blank($attributes['fee_structure_subtitle'] ?? null);
            $revision->fee_structure_note = $this->blank($attributes['fee_structure_note'] ?? null);
            $revision->fee_schedule_id = isset($attributes['fee_schedule_id']) && $attributes['fee_schedule_id'] !== '' ? (int) $attributes['fee_schedule_id'] : null;
            $revision->change_notes = $this->blank($attributes['change_notes'] ?? null);
            $revision->created_by = $actorId;
            $revision->save();

            foreach ($normalizedBands as $index => $band) {
                $row = new ClientInfoTemplateFeeBand;
                $row->client_info_template_revision_id = $revision->id;
                $row->band_type = $band['band_type'];
                $row->label = $band['label'];
                $row->min_investment_lakhs = $band['min_investment_lakhs'];
                $row->min_inclusive = $band['min_inclusive'];
                $row->max_investment_lakhs = $band['max_investment_lakhs'];
                $row->max_inclusive = $band['max_inclusive'];
                $row->term_label = $band['term_label'];
                $row->amount = $band['amount'];
                $row->display_order = $index + 1;
                $row->save();
            }

            foreach (array_values($sections) as $index => $section) {
                $row = new ClientInfoTemplateSection;
                $row->client_info_template_revision_id = $revision->id;
                $row->section_key = trim((string) ($section['section_key'] ?? 'custom_'.($index + 1)));
                $row->annexure_label = $this->blank($section['annexure_label'] ?? null);
                $row->section_type = trim((string) ($section['section_type'] ?? 'info_block'));
                $row->heading = trim((string) ($section['heading'] ?? 'Section '.($index + 1)));
                $row->subheading = $this->blank($section['subheading'] ?? null);
                $row->content_json = is_array($section['content_json'] ?? null) ? $section['content_json'] : [];
                $row->is_optional = filter_var($section['is_optional'] ?? false, FILTER_VALIDATE_BOOL);
                $row->is_visible = filter_var($section['is_visible'] ?? true, FILTER_VALIDATE_BOOL);
                $row->display_order = (int) ($section['display_order'] ?? ($index + 1));
                $row->save();
            }

            $target->current_revision_id = $revision->id;
            $target->save();

            $this->audit->log(
                action: $creating ? 'client_info_template.created' : 'client_info_template.revision_created',
                subject: $target,
                oldValues: $before ?? [],
                newValues: array_merge($target->auditSnapshot(), [
                    'revision_number' => $revision->revision_number,
                    'change_notes' => $revision->change_notes,
                ]),
                actor: $actor,
                portal: $actor?->portal ?? Portal::Admin,
            );

            return $target->fresh(['service', 'currentRevision.feeBands', 'currentRevision.sections']);
        });
    }

    public function setStatus(ClientInfoTemplate $template, RecordStatus $status, User $actor): ClientInfoTemplate
    {
        return DB::transaction(function () use ($template, $status, $actor) {
            $oldStatus = $template->status?->value;
            $template->status = $status;
            $template->updated_by = $actor->id;
            $template->save();

            $this->audit->log(
                action: 'client_info_template.status_changed',
                subject: $template,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => $status->value],
                actor: $actor,
                portal: $actor?->portal ?? Portal::Admin,
            );

            return $template;
        });
    }

    private function blank(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
