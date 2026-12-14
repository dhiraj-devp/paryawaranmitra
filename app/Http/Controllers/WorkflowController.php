<?php

namespace App\Http\Controllers;

use App\Enums\RecordStatus;
use App\Models\WorkflowStage;
use App\Models\WorkflowTemplate;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class WorkflowController extends Controller
{
    public function index(): View
    {
        abort_unless(request()->user()?->hasPermission('workflows.view'), 403);

        return view('workflows.index', [
            'templates' => WorkflowTemplate::query()->withCount('stages')->orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        abort_unless(request()->user()?->hasPermission('workflows.manage'), 403);

        $template = new WorkflowTemplate;
        $template->status = RecordStatus::Active;

        return view('workflows.form', ['template' => $template]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('workflows.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
        $template = new WorkflowTemplate;
        $template->fill($data);
        $template->status = RecordStatus::Active;
        $template->created_by = $request->user()->id;
        $template->updated_by = $request->user()->id;
        $template->save();
        $audit->log(action: 'workflow.created', subject: $template, newValues: ['name' => $template->name], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('workflows.show', $template))->with('status', __('filing.workflow_saved'));
    }

    public function show(WorkflowTemplate $workflow): View
    {
        abort_unless(request()->user()?->hasPermission('workflows.view'), 403);
        $workflow->load('stages');

        return view('workflows.show', ['template' => $workflow]);
    }

    public function update(Request $request, WorkflowTemplate $workflow, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('workflows.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $workflow->fill($data);
        $workflow->status = $request->boolean('is_active') ? RecordStatus::Active : RecordStatus::Inactive;
        $workflow->updated_by = $request->user()->id;
        $workflow->save();
        $audit->log(action: 'workflow.updated', subject: $workflow, newValues: ['name' => $workflow->name, 'status' => $workflow->status->value], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('workflows.show', $workflow))->with('status', __('filing.workflow_saved'));
    }

    public function storeStage(Request $request, WorkflowTemplate $workflow, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('workflows.manage'), 403);
        $data = $this->stageData($request);
        $stage = new WorkflowStage;
        $stage->workflow_template_id = $workflow->id;
        $stage->fill($data);
        $stage->status = 'active';
        $stage->sequence = (int) $workflow->stages()->max('sequence') + 1;
        $stage->save();
        $audit->log(action: 'workflow.stage_created', subject: $workflow, newValues: ['stage' => $stage->name], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('workflows.show', $workflow))->with('status', __('filing.stage_saved'));
    }

    public function updateStage(Request $request, WorkflowTemplate $workflow, WorkflowStage $stage, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('workflows.manage'), 403);
        abort_unless($stage->workflow_template_id === $workflow->id, 404);
        $stage->fill($this->stageData($request));
        $stage->status = $request->boolean('is_active', true) ? 'active' : 'archived';
        $stage->save();
        $audit->log(action: 'workflow.stage_updated', subject: $workflow, newValues: ['stage' => $stage->name, 'status' => $stage->status], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('workflows.show', $workflow))->with('status', __('filing.stage_saved'));
    }

    public function destroyStage(Request $request, WorkflowTemplate $workflow, WorkflowStage $stage, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('workflows.manage'), 403);
        abort_unless($stage->workflow_template_id === $workflow->id, 404);

        if ($stage->isUsed()) {
            $stage->status = 'archived';
            $stage->save();

            return redirect()->to($this->portalRoute('workflows.show', $workflow))->with('status', __('filing.stage_archived'));
        }

        $audit->log(action: 'workflow.stage_deleted', subject: $workflow, oldValues: ['stage' => $stage->name], actor: $request->user(), portal: $request->user()->portal);
        $stage->delete();

        return redirect()->to($this->portalRoute('workflows.show', $workflow))->with('status', __('filing.stage_deleted'));
    }

    public function reorder(Request $request, WorkflowTemplate $workflow, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('workflows.manage'), 403);
        $ids = $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['integer'],
        ])['order'];

        DB::transaction(function () use ($workflow, $ids) {
            foreach (array_values($ids) as $index => $id) {
                WorkflowStage::query()->where('workflow_template_id', $workflow->id)->whereKey($id)->update(['sequence' => $index + 1]);
            }
        });

        $audit->log(action: 'workflow.reordered', subject: $workflow, newValues: ['order' => $ids], actor: $request->user(), portal: $request->user()->portal);

        return redirect()->to($this->portalRoute('workflows.show', $workflow))->with('status', __('filing.stage_saved'));
    }

    /**
     * @return array<string, mixed>
     */
    private function stageData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_optional' => ['sometimes', 'boolean'],
            'is_terminal' => ['sometimes', 'boolean'],
            'color' => ['nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'is_optional' => $request->boolean('is_optional'),
            'is_terminal' => $request->boolean('is_terminal'),
            'color' => $data['color'] ?? 'forest',
        ];
    }
}
