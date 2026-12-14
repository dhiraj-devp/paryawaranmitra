<?php

namespace App\Actions\Catalog;

use App\Enums\RecordStatus;
use App\Models\Service;
use App\Models\ServiceDocument;
use App\Models\ServiceWorkflow;
use App\Models\User;
use App\Services\Audit\AuditDiff;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaveService
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $industries
     * @param  list<array{master_document_id: int, is_required: bool, instructions: ?string}>|null  $documents
     */
    public function execute(array $attributes, array $industries, User $actor, ?Service $service = null, ?array $documents = null, bool $syncWorkflow = false, ?int $workflowId = null): Service
    {
        $industries = collect($industries)->unique()->sort()->values()->all();

        return DB::transaction(function () use ($attributes, $industries, $actor, $service, $documents, $syncWorkflow, $workflowId) {
            $service ??= new Service;
            $before = $service->exists ? $service->auditSnapshot() : null;
            $previousIndustries = $service->exists
                ? $service->industries()->orderBy('industry_category')->pluck('industry_category')->all()
                : [];

            $service->fill($attributes);
            $fieldsChanged = $service->isDirty();
            $eligibilityChanged = $previousIndustries !== $industries;

            if ($service->exists && ! $fieldsChanged && ! $eligibilityChanged && $documents === null && ! $syncWorkflow) {
                return $service;
            }

            if (! $service->exists) {
                $service->status = RecordStatus::Active;
                $service->created_by = $actor->id;
            }

            $service->updated_by = $actor->id;

            try {
                $service->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'code' => __('ui.services.code_taken'),
                ]);
            }

            if ($eligibilityChanged) {
                $service->industries()->delete();

                foreach ($industries as $category) {
                    $service->industries()->create([
                        'industry_category' => $category,
                    ]);
                }
            }

            if ($fieldsChanged || $before === null) {
                $after = $service->auditSnapshot();
                [$oldValues, $newValues] = $before === null ? [[], $after] : AuditDiff::changed($before, $after);

                $this->audit->log(
                    action: $before === null ? 'service.created' : 'service.updated',
                    subject: $service,
                    oldValues: $oldValues,
                    newValues: $newValues,
                    actor: $actor,
                    portal: $actor->portal,
                );
            }

            if ($eligibilityChanged) {
                $this->audit->log(
                    action: 'service.eligibility_changed',
                    subject: $service,
                    oldValues: ['industries' => $previousIndustries],
                    newValues: ['industries' => $industries],
                    actor: $actor,
                    portal: $actor->portal,
                );
            }

            if ($documents !== null) {
                $previousDocuments = $service->requiredDocuments()->orderBy('display_order')->get(['master_document_id', 'is_required'])->toArray();
                $service->requiredDocuments()->delete();

                foreach (array_values($documents) as $index => $row) {
                    $link = new ServiceDocument;
                    $link->service_id = $service->id;
                    $link->master_document_id = (int) $row['master_document_id'];
                    $link->is_required = (bool) $row['is_required'];
                    $link->display_order = $index + 1;
                    $link->instructions = $row['instructions'] ?? null;
                    $link->save();
                }

                $this->audit->log(
                    action: 'service.documents_changed',
                    subject: $service,
                    oldValues: ['documents' => $previousDocuments],
                    newValues: ['documents' => $documents],
                    actor: $actor,
                    portal: $actor->portal,
                );
            }

            if ($syncWorkflow) {
                $previousWorkflow = $service->workflowAssignment?->workflow_template_id;

                if ($workflowId) {
                    $assignment = $service->workflowAssignment ?? new ServiceWorkflow;
                    $assignment->service_id = $service->id;
                    $assignment->workflow_template_id = $workflowId;
                    $assignment->save();
                } else {
                    $service->workflowAssignment()?->delete();
                }

                $this->audit->log(
                    action: 'service.workflow_changed',
                    subject: $service,
                    oldValues: ['workflow_template_id' => $previousWorkflow],
                    newValues: ['workflow_template_id' => $workflowId],
                    actor: $actor,
                    portal: $actor->portal,
                );
            }

            return $service;
        });
    }
}
