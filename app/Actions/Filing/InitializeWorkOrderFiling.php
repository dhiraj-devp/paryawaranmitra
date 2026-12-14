<?php

namespace App\Actions\Filing;

use App\Enums\ChecklistSource;
use App\Enums\DocumentReuseScope;
use App\Enums\RecordStatus;
use App\Enums\StageState;
use App\Models\DocumentCollection;
use App\Models\MasterDocument;
use App\Models\ServiceDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderDocument;
use App\Models\WorkOrderStage;
use App\Models\WorkOrderStageHistory;
use App\Models\WorkflowTemplate;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InitializeWorkOrderFiling
{
    public function __construct(private AuditLogger $audit) {}

    public function execute(WorkOrder $workOrder, User $actor, ?WorkflowTemplate $template = null, bool $confirm = false): WorkOrder
    {
        return DB::transaction(function () use ($workOrder, $actor, $template, $confirm) {
            $workOrder->load(['service.requiredDocuments.document.category', 'service.requiredDocuments.document.industries', 'service.workflowAssignment.template.activeStages', 'industryUnit']);

            $this->snapshotDocuments($workOrder);
            $this->snapshotWorkflow($workOrder, $actor, $template, $confirm);

            return $workOrder->fresh(['checklist.collection', 'stages']);
        });
    }

    private function snapshotDocuments(WorkOrder $workOrder): void
    {
        $existing = $workOrder->checklist()->pluck('master_document_id')->all();
        $industry = $workOrder->industryUnit?->industry_category;

        foreach ($workOrder->service->requiredDocuments as $requirement) {
            $document = $requirement->document;

            if (! $document || in_array($document->id, $existing, true) || ! $this->applies($document, $industry)) {
                continue;
            }

            $row = $this->checklistRow($workOrder, $document, $requirement, ChecklistSource::Service);
            $this->linkReusable($workOrder, $row, $document);
        }
    }

    private function snapshotWorkflow(WorkOrder $workOrder, User $actor, ?WorkflowTemplate $template, bool $confirm): void
    {
        if ($workOrder->stages()->exists()) {
            return;
        }

        $chosen = $template ?? $workOrder->service->workflowAssignment?->template;

        if ($chosen === null) {
            return;
        }

        if ($template !== null && ! $confirm) {
            throw ValidationException::withMessages([
                'confirm_initialize' => __('filing.confirm_workflow'),
            ]);
        }

        if ($chosen->status !== RecordStatus::Active) {
            throw ValidationException::withMessages([
                'workflow_template_id' => __('filing.workflow_inactive'),
            ]);
        }

        $stages = $chosen->activeStages()->orderBy('sequence')->get();

        if ($stages->isEmpty()) {
            return;
        }

        foreach ($stages->values() as $index => $stage) {
            $row = new WorkOrderStage;
            $row->work_order_id = $workOrder->id;
            $row->workflow_stage_id = $stage->id;
            $row->name = $stage->name;
            $row->description = $stage->description;
            $row->sequence = $index + 1;
            $row->is_optional = $stage->is_optional;
            $row->color = $stage->color ?: 'forest';
            $row->is_terminal = $stage->is_terminal;
            $row->state = $index === 0 ? StageState::InProgress : StageState::Pending;
            $row->started_at = $index === 0 ? now() : null;
            $row->updated_by = $actor->id;
            $row->save();

            if ($index === 0) {
                $history = new WorkOrderStageHistory;
                $history->work_order_id = $workOrder->id;
                $history->work_order_stage_id = $row->id;
                $history->from_state = null;
                $history->to_state = StageState::InProgress;
                $history->notes = 'Workflow initialized';
                $history->actor_id = $actor->id;
                $history->save();
            }
        }

        $this->audit->log(
            action: 'work_order.workflow_initialized',
            subject: $workOrder,
            newValues: [
                'workflow_template_id' => $chosen->id,
                'workflow_name' => $chosen->name,
                'stages' => $stages->pluck('name')->all(),
            ],
            actor: $actor,
            portal: $actor->portal,
        );
    }

    private function applies(MasterDocument $document, ?string $industry): bool
    {
        $categories = $document->industries->pluck('industry_category');

        return $categories->isEmpty() || ($industry !== null && $categories->contains($industry));
    }

    private function checklistRow(WorkOrder $workOrder, MasterDocument $document, ?ServiceDocument $requirement, ChecklistSource $source): WorkOrderDocument
    {
        $row = new WorkOrderDocument;
        $row->work_order_id = $workOrder->id;
        $row->master_document_id = $document->id;
        $row->category_name = $document->category?->name ?? '';
        $row->document_name = $document->name;
        $row->document_code = $document->code;
        $row->description = $document->description;
        $row->reuse_scope = $document->reuse_scope;
        $row->is_required = $requirement?->is_required ?? true;
        $row->source = $source;
        $row->display_order = $requirement?->display_order ?? (($workOrder->checklist()->max('display_order') ?? 0) + 1);
        $row->instructions = $requirement?->instructions;
        $row->save();

        return $row;
    }

    public function addAdditional(WorkOrder $workOrder, MasterDocument $document, bool $required, User $actor): WorkOrderDocument
    {
        return DB::transaction(function () use ($workOrder, $document, $required, $actor) {
            if ($document->status !== RecordStatus::Active) {
                throw ValidationException::withMessages([
                    'master_document_id' => __('filing.document_inactive'),
                ]);
            }

            $alreadyHasInstance = $workOrder->checklist()->where('master_document_id', $document->id)->exists();

            $document->load('category', 'industries');
            $row = $this->checklistRow($workOrder, $document, null, ChecklistSource::Additional);
            $row->is_required = $required;
            $row->save();

            if (! $alreadyHasInstance) {
                $this->linkReusable($workOrder, $row, $document);
            }

            $this->audit->log(
                action: 'work_order.document_added',
                subject: $workOrder,
                newValues: [
                    'work_order_document_id' => $row->id,
                    'master_document_id' => $document->id,
                    'name' => $document->name,
                    'is_required' => $required,
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $row;
        });
    }

    private function linkReusable(WorkOrder $workOrder, WorkOrderDocument $row, MasterDocument $document): void
    {
        if ($row->reuse_scope === DocumentReuseScope::WorkOrder) {
            return;
        }

        $key = DocumentCollection::scopeKey(
            $row->reuse_scope,
            $workOrder->client_id,
            $document->id,
            $workOrder->industry_unit_id,
            null,
        );

        $collection = DocumentCollection::query()->where('scope_key', $key)->first();

        if ($collection?->isReusable()) {
            $row->document_collection_id = $collection->id;
            $row->save();
        }
    }
}
