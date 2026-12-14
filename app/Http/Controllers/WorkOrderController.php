<?php

namespace App\Http\Controllers;

use App\Actions\WorkOrders\AssignWorkOrder;
use App\Actions\WorkOrders\SaveWorkOrder;
use App\Actions\WorkOrders\SetWorkOrderStatus;
use App\Enums\WorkOrderStatus;
use App\Http\Requests\AssignStaffRequest;
use App\Http\Requests\ChangeWorkOrderStatusRequest;
use App\Http\Requests\SaveWorkOrderRequest;
use App\Enums\DocumentCollectionStatus;
use App\Enums\RecordStatus;
use App\Models\MasterDocument;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkflowTemplate;
use App\Services\Audit\SubjectHistory;
use App\Services\Enquiries\EnquiryOptions;
use App\Support\LikeTerm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkOrderController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', WorkOrder::class);

        $search = $this->term($request);
        $status = WorkOrderStatus::tryFrom((string) $request->query('status', ''));
        $serviceId = (int) $request->query('service_id', 0);
        $assigneeId = (int) $request->query('assigned_to', 0);
        $documents = (string) $request->query('documents', '');

        $workOrders = WorkOrder::query()
            ->with(['client', 'industryUnit', 'service', 'assignee', 'stages'])
            ->withCount([
                'checklist as required_documents_count' => fn ($query) => $query->where('is_required', true),
                'checklist as collected_documents_count' => fn ($query) => $query->where('is_required', true)->whereHas('collection', function ($query) {
                    $query->whereIn('status', [DocumentCollectionStatus::Collected->value, DocumentCollectionStatus::Verified->value])
                        ->where(fn ($query) => $query->whereNull('valid_until')->orWhereDate('valid_until', '>=', today()));
                }),
            ])
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($serviceId > 0, fn ($query) => $query->where('service_id', $serviceId))
            ->when($assigneeId > 0, fn ($query) => $query->where('assigned_to', $assigneeId))
            ->when($documents === 'pending', fn ($query) => $query->whereHas('checklist', fn ($query) => $query->where('is_required', true)->whereNull('document_collection_id')))
            ->when($documents === 'complete', function ($query) {
                $query->whereDoesntHave('checklist', fn ($query) => $query->where('is_required', true)->where(function ($query) {
                    $query->whereNull('document_collection_id')->orWhereHas('collection', function ($query) {
                        $query->whereNotIn('status', [DocumentCollectionStatus::Collected->value, DocumentCollectionStatus::Verified->value])
                            ->orWhereDate('valid_until', '<', today());
                    });
                }));
            })
            ->when($search !== null, function ($query) use ($search) {
                $like = LikeTerm::contains($search);

                $query->where(function ($query) use ($like) {
                    $query->where('number', 'like', $like)
                        ->orWhereHas('client', fn ($query) => $query->where('legal_name', 'like', $like))
                        ->orWhereHas('industryUnit', fn ($query) => $query->where('name', 'like', $like))
                        ->orWhereHas('service', fn ($query) => $query->where('name', 'like', $like)->orWhere('code', 'like', $like));
                });
            })
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('work-orders.index', [
            'workOrders' => $workOrders,
            'search' => $search ?? '',
            'status' => $status?->value ?? '',
            'serviceId' => $serviceId,
            'assigneeId' => $assigneeId,
            'documents' => $documents,
            'services' => Service::query()->where('status', RecordStatus::Active)->orderBy('name')->get(),
            'staff' => User::query()->where('is_active', true)->where('portal', 'staff')->orderBy('name')->get(),
        ]);
    }

    public function show(Request $request, WorkOrder $workOrder, EnquiryOptions $options, SubjectHistory $history): View
    {
        $this->authorize('view', $workOrder);

        $workOrder->load([
            'enquiry',
            'client.agent',
            'industryUnit',
            'service',
            'assignee',
            'creator',
            'editor',
            'checklist.masterDocument',
            'checklist.collection.collector',
            'checklist.collection.currentVersion',
            'checklist.collection.versions.uploader',
            'stages.assignee',
            'stages.history.actor',
            'tasks.assignee',
            'tasks.stage',
            'followUpRecords.assignee',
        ]);

        $invoices = collect();

        if ($request->user()?->hasPermission('invoices.view')) {
            $invoices = $workOrder->invoices()->with(['lines', 'receipts'])->orderByDesc('id')->get();
        }

        return view('work-orders.show', [
            'workOrder' => $workOrder,
            'staff' => $options->staff($workOrder->assigned_to),
            'history' => $history->for($workOrder),
            'invoices' => $invoices,
            'catalogue' => MasterDocument::query()->with('category')->where('status', RecordStatus::Active)->orderBy('name')->get(),
            'workflows' => WorkflowTemplate::query()->where('status', RecordStatus::Active)->orderBy('name')->get(),
        ]);
    }

    public function edit(WorkOrder $workOrder): View
    {
        $this->authorize('update', $workOrder);

        return view('work-orders.edit', [
            'workOrder' => $workOrder,
        ]);
    }

    public function update(SaveWorkOrderRequest $request, WorkOrder $workOrder, SaveWorkOrder $action): RedirectResponse
    {
        $action->execute($workOrder, $request->workOrderAttributes(), $request->user());

        return redirect()
            ->to($this->portalRoute('work-orders.show', $workOrder))
            ->with('status', __('ui.work_orders.saved'));
    }

    public function status(ChangeWorkOrderStatusRequest $request, WorkOrder $workOrder, SetWorkOrderStatus $action): RedirectResponse
    {
        $action->execute($workOrder, WorkOrderStatus::from($request->string('status')->toString()), $request->user());

        return redirect()
            ->to($this->portalRoute('work-orders.show', $workOrder))
            ->with('status', __('ui.work_orders.status_saved'));
    }

    public function assign(AssignStaffRequest $request, WorkOrder $workOrder, AssignWorkOrder $action): RedirectResponse
    {
        $assignee = $request->input('assigned_to');

        $action->execute($workOrder, $assignee === null ? null : (int) $assignee, $request->user());

        return redirect()
            ->to($this->portalRoute('work-orders.show', $workOrder))
            ->with('status', __('ui.work_orders.assignment_saved'));
    }

    private function term(Request $request): ?string
    {
        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) < 2) {
            return null;
        }

        return mb_substr($term, 0, 100);
    }
}
