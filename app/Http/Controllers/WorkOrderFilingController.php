<?php

namespace App\Http\Controllers;

use App\Actions\Filing\CollectWorkOrderDocument;
use App\Actions\Filing\InitializeWorkOrderFiling;
use App\Actions\Filing\SaveWorkOrderTask;
use App\Actions\Filing\SetWorkOrderStage;
use App\Enums\ChecklistSource;
use App\Enums\DocumentCollectionStatus;
use App\Enums\StageState;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Client;
use App\Models\DocumentCollectionVersion;
use App\Models\MasterDocument;
use App\Models\WorkOrder;
use App\Models\WorkOrderDocument;
use App\Models\WorkOrderStage;
use App\Models\WorkOrderTask;
use App\Models\WorkflowTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkOrderFilingController extends Controller
{
    public function collect(Request $request, WorkOrder $workOrder, WorkOrderDocument $document, CollectWorkOrderDocument $action): RedirectResponse
    {
        $this->owns($workOrder, $document);
        abort_unless($request->user()?->hasPermission('documents.collect'), 403);
        $data = $request->validate([
            'collected' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'valid_until' => ['nullable', 'date'],
            'file' => ['nullable', 'file', 'max:20480'],
        ]);

        $action->execute($document, $data, $request->user(), $request->file('file'));

        return back()->with('status', __('filing.collected'));
    }

    public function review(Request $request, WorkOrder $workOrder, WorkOrderDocument $document, CollectWorkOrderDocument $action): RedirectResponse
    {
        $this->owns($workOrder, $document);
        abort_unless($request->user()?->hasPermission('documents.verify'), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in([DocumentCollectionStatus::Verified->value, DocumentCollectionStatus::Rejected->value, DocumentCollectionStatus::Invalid->value])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $action->review($document, DocumentCollectionStatus::from($data['status']), $request->user(), $data['notes'] ?? null);

        return back()->with('status', __('filing.reviewed'));
    }

    public function addDocument(Request $request, WorkOrder $workOrder, InitializeWorkOrderFiling $action): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('documents.collect') || $request->user()?->hasPermission('work-orders.manage'), 403);
        $data = $request->validate([
            'master_document_id' => ['required', 'integer', Rule::exists('master_documents', 'id')],
            'is_required' => ['sometimes', 'boolean'],
        ]);
        $master = MasterDocument::query()->findOrFail($data['master_document_id']);
        $action->addAdditional($workOrder, $master, $request->boolean('is_required'), $request->user());

        return back()->with('status', __('filing.document_added'));
    }

    public function removeDocument(Request $request, WorkOrder $workOrder, WorkOrderDocument $document): RedirectResponse
    {
        $this->owns($workOrder, $document);
        abort_unless($request->user()?->hasPermission('work-orders.manage'), 403);
        abort_unless($document->source === ChecklistSource::Additional, 422);
        $document->delete();

        return back()->with('status', __('filing.document_removed'));
    }

    public function initialize(Request $request, WorkOrder $workOrder, InitializeWorkOrderFiling $action): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('work-orders.manage'), 403);
        $data = $request->validate([
            'workflow_template_id' => ['required', 'integer', Rule::exists('workflow_templates', 'id')],
            'confirm_initialize' => ['accepted'],
        ]);
        $template = WorkflowTemplate::query()->findOrFail($data['workflow_template_id']);
        $action->execute($workOrder, $request->user(), $template, true);

        return back()->with('status', __('filing.workflow_applied'));
    }

    public function stage(Request $request, WorkOrder $workOrder, WorkOrderStage $stage, SetWorkOrderStage $action): RedirectResponse
    {
        abort_unless($stage->work_order_id === $workOrder->id, 404);
        abort_unless($request->user()?->hasPermission('work-orders.manage'), 403);
        $data = $request->validate([
            'state' => ['required', Rule::enum(StageState::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'skip_reason' => ['nullable', 'string', 'max:500'],
            'assigned_to' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(function ($query) use ($stage) {
                    if ($stage->assigned_to) {
                        $query->where(fn ($inner) => $inner->where('is_active', true)->orWhere('id', $stage->assigned_to));
                    } else {
                        $query->where('is_active', true);
                    }
                }),
            ],
            'advance' => ['sometimes', 'boolean'],
        ]);

        if ($request->boolean('advance')) {
            $action->advance($stage, $request->user());
        } else {
            $action->execute(
                stage: $stage,
                state: StageState::from($data['state']),
                actor: $request->user(),
                notes: $data['notes'] ?? null,
                skipReason: $data['skip_reason'] ?? null,
                assigneeId: isset($data['assigned_to']) ? (int) $data['assigned_to'] : null,
                syncAssignee: array_key_exists('assigned_to', $data),
                syncNotes: array_key_exists('notes', $data),
            );
        }

        return back()->with('status', __('filing.stage_updated'));
    }

    public function repeatStage(Request $request, WorkOrder $workOrder, WorkOrderStage $stage, SetWorkOrderStage $action): RedirectResponse
    {
        abort_unless($stage->work_order_id === $workOrder->id, 404);
        abort_unless($request->user()?->hasPermission('work-orders.manage'), 403);

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $action->repeat($stage, $request->user(), $data['notes'] ?? null);

        return back()->with('status', __('filing.stage_repeated', ['default' => 'Stage repeated successfully.']));
    }

    public function destroyStage(Request $request, WorkOrder $workOrder, WorkOrderStage $stage, SetWorkOrderStage $action): RedirectResponse
    {
        abort_unless($stage->work_order_id === $workOrder->id, 404);
        abort_unless($request->user()?->hasPermission('work-orders.manage'), 403);

        $action->deleteStage($stage, $request->user());

        return back()->with('status', __('filing.stage_deleted', ['default' => 'Stage deleted successfully.']));
    }

    public function storeStage(Request $request, WorkOrder $workOrder, SetWorkOrderStage $action): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('work-orders.manage'), 403);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:160'],
            'existing_stage_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'activate_now' => ['sometimes', 'boolean'],
        ]);

        $name = null;
        $templateStage = null;

        if (! empty($data['existing_stage_id'])) {
            $existing = WorkOrderStage::query()->where('work_order_id', $workOrder->id)->find($data['existing_stage_id']);
            if ($existing) {
                $name = $existing->name;
                $templateStage = $existing->templateStage;
            }
        }

        if (blank($name)) {
            $name = $data['name'] ?? null;
        }

        if (blank($name)) {
            return back()->withErrors(['name' => __('filing.stage_name_required', ['default' => 'Please select or enter a stage name.'])]);
        }

        $action->addStage(
            order: $workOrder,
            name: $name,
            actor: $request->user(),
            templateStage: $templateStage,
            activateNow: $request->boolean('activate_now', true),
            notes: $data['notes'] ?? null
        );

        return back()->with('status', __('filing.stage_added', ['default' => 'Stage added successfully.']));
    }

    public function storeTask(Request $request, WorkOrder $workOrder, SaveWorkOrderTask $action): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('tasks.manage'), 403);

        $action->execute($workOrder, $this->taskData($request), $request->user());

        return back()->with('status', __('filing.task_saved'));
    }

    public function updateTask(Request $request, WorkOrder $workOrder, WorkOrderTask $task, SaveWorkOrderTask $action): RedirectResponse
    {
        abort_unless($task->work_order_id === $workOrder->id, 404);
        abort_unless($request->user()?->hasPermission('tasks.manage'), 403);
        $action->execute($workOrder, $this->taskData($request, true), $request->user(), $task);

        return back()->with('status', __('filing.task_saved'));
    }

    public function destroyTask(Request $request, WorkOrder $workOrder, WorkOrderTask $task, SaveWorkOrderTask $action): RedirectResponse
    {
        abort_unless($task->work_order_id === $workOrder->id, 404);
        abort_unless($request->user()?->hasPermission('tasks.manage'), 403);
        $request->validate(['confirm_delete' => ['accepted']]);
        $action->delete($task, $request->user());

        return back()->with('status', __('filing.task_deleted'));
    }

    public function download(Request $request, DocumentCollectionVersion $version): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('documents.view'), 403);

        $version->load('collection');
        $collection = $version->collection;
        abort_unless($collection !== null, 404);

        if ($request->filled('collection_id')) {
            abort_unless((int) $collection->id === $request->integer('collection_id'), 404);
        }

        if ($request->filled('client_id')) {
            $client = Client::query()->find($request->integer('client_id'));
            abort_unless($client !== null && (int) $collection->client_id === (int) $client->id, 403);
        }

        if ($request->filled('work_order_id')) {
            $workOrder = WorkOrder::query()->find($request->integer('work_order_id'));
            abort_unless($workOrder !== null, 404);
            abort_unless($user->can('view', $workOrder), 403);
            abort_unless((int) $collection->client_id === (int) $workOrder->client_id, 403);
            abort_unless($workOrder->checklist()->where('document_collection_id', $collection->id)->exists(), 403);
        } elseif ($collection->work_order_id !== null) {
            abort_unless($user->hasPermission('work-orders.view'), 403);
        }

        return $this->streamVersion($version);
    }

    public function downloadWorkOrderVersion(
        Request $request,
        WorkOrder $workOrder,
        WorkOrderDocument $document,
        DocumentCollectionVersion $version,
    ): StreamedResponse {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('documents.view') && $user->hasPermission('work-orders.view'), 403);

        $this->owns($workOrder, $document);
        $version->load('collection');

        abort_unless(
            $document->document_collection_id !== null
                && (int) $version->document_collection_id === (int) $document->document_collection_id,
            404,
        );

        $collection = $version->collection;
        abort_unless($collection !== null && (int) $collection->client_id === (int) $workOrder->client_id, 403);

        return $this->streamVersion($version);
    }

    private function streamVersion(DocumentCollectionVersion $version): StreamedResponse
    {
        abort_unless(
            $version->path && $version->disk && Storage::disk($version->disk)->exists($version->path),
            404,
        );

        return Storage::disk($version->disk)->download($version->path, $version->original_name ?: 'document');
    }

    private function owns(WorkOrder $workOrder, WorkOrderDocument $document): void
    {
        abort_unless($document->work_order_id === $workOrder->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function taskData(Request $request, bool $isUpdate = false): array
    {
        $data = $request->validate([
            'title' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'work_order_stage_id' => ['nullable', 'integer', Rule::exists('work_order_stages', 'id')],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'due_at' => ['nullable', 'date'],
            'priority' => [$isUpdate ? 'sometimes' : 'required', Rule::enum(TaskPriority::class)],
            'status' => ['sometimes', 'nullable', Rule::enum(TaskStatus::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (empty($data['status'])) {
            $data['status'] = TaskStatus::Todo->value;
        }

        if (isset($data['work_order_stage_id'])) {
            $stage = WorkOrderStage::query()->find($data['work_order_stage_id']);
            abort_unless($stage && $stage->work_order_id === $request->route('workOrder')->id, 422);
        }

        return $data;
    }
}
