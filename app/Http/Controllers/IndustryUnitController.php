<?php

namespace App\Http\Controllers;

use App\Actions\Clients\SaveIndustryUnit;
use App\Actions\Clients\SetIndustryUnitStatus;
use App\Enums\EnquiryStatus;
use App\Enums\RecordStatus;
use App\Enums\WorkOrderStatus;
use App\Http\Requests\ChangeRecordStatusRequest;
use App\Http\Requests\SaveIndustryUnitRequest;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\IndustryUnit;
use App\Models\WorkOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class IndustryUnitController extends Controller
{
    public function create(Client $client): View
    {
        $this->authorize('view', $client);
        $this->authorize('create', IndustryUnit::class);

        abort_unless($client->status === RecordStatus::Active, 403);

        return view('industry-units.create', [
            'client' => $client,
            'unit' => new IndustryUnit([
                'site_state' => 'Maharashtra',
                'industry_category' => 'chemical',
            ]),
        ]);
    }

    public function forClient(Request $request, Client $client): JsonResponse
    {
        $this->authorize('view', $client);

        $includeId = $request->integer('include_id') ?: null;

        $units = $client->industryUnits()
            ->where(function ($query) use ($includeId) {
                $query->where('status', RecordStatus::Active);

                if ($includeId !== null) {
                    $query->orWhere('id', $includeId);
                }
            })
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $units->map(fn (IndustryUnit $unit) => $this->unitPayload($unit))->values(),
        ]);
    }

    public function store(SaveIndustryUnitRequest $request, Client $client, SaveIndustryUnit $action): RedirectResponse|JsonResponse
    {
        $this->authorize('view', $client);

        $unit = $action->execute($client, $request->unitAttributes(), $request->user());

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('ui.units.saved'),
                'unit' => $this->unitPayload($unit),
            ], 201);
        }

        return redirect()
            ->to($this->portalRoute('clients.units.show', [$client, $unit]))
            ->with('status', __('ui.units.saved'));
    }

    public function show(Request $request, Client $client, IndustryUnit $unit): View
    {
        $this->owned($client, $unit);
        $this->authorize('view', $client);
        $this->authorize('view', $unit);

        $actor = $request->user();

        $enquiries = $actor->hasPermission('enquiries.view')
            ? $unit->enquiries()
                ->with(['service', 'originalAgent', 'agent', 'assignee', 'workOrder.stages'])
                ->orderByDesc('enquiry_date')
                ->orderByDesc('id')
                ->get()
            : collect();

        $workOrders = $actor->hasPermission('work-orders.view')
            ? $unit->workOrders()
                ->with([
                    'service',
                    'assignee',
                    'stages',
                    'checklist.masterDocument.category',
                    'checklist.collection.collector',
                    'checklist.collection.currentVersion.uploader',
                    'invoices.lines',
                    'invoices.receipts.receiver',
                ])
                ->orderByDesc('start_date')
                ->orderByDesc('id')
                ->get()
            : collect();

        $documents = $actor->hasPermission('documents.view')
            ? $workOrders->flatMap(fn (WorkOrder $wo) => $wo->checklist->map(fn ($doc) => [
                'workOrder' => $wo,
                'document' => $doc,
            ]))
            : collect();

        $invoices = $actor->hasPermission('invoices.view')
            ? $workOrders->flatMap(fn (WorkOrder $wo) => $wo->invoices)
            : collect();

        $followUps = $actor->hasPermission('follow-ups.view')
            ? FollowUp::query()
                ->with(['assignee', 'creator', 'followable'])
                ->where(function ($q) use ($unit): void {
                    $q->where(function ($sq) use ($unit): void {
                        $sq->where('followable_type', Enquiry::class)
                            ->whereIn('followable_id', $unit->enquiries()->select('id'));
                    })->orWhere(function ($sq) use ($unit): void {
                        $sq->where('followable_type', WorkOrder::class)
                            ->whereIn('followable_id', $unit->workOrders()->select('id'));
                    });
                })
                ->orderByDesc('scheduled_at')
                ->orderByDesc('id')
                ->limit(25)
                ->get()
            : collect();

        $closedWorkOrderStatuses = [WorkOrderStatus::Completed->value, WorkOrderStatus::Closed->value];
        $activeEnquiriesCount = $enquiries
            ->reject(fn (Enquiry $e) => $e->status === EnquiryStatus::Lost
                || ($e->status === EnquiryStatus::Converted && $e->workOrder && in_array($e->workOrder->status->value, $closedWorkOrderStatuses, true)))
            ->count();

        return view('industry-units.show', [
            'client' => $client,
            'unit' => $unit,
            'enquiries' => $enquiries,
            'workOrders' => $workOrders,
            'documents' => $documents,
            'invoices' => $invoices,
            'followUps' => $followUps,
            'unitKpis' => [
                'enquiries' => $enquiries->count(),
                'active_files' => $activeEnquiriesCount,
                'work_orders' => $workOrders->count(),
                'documents' => $documents->count(),
            ],
        ]);
    }

    public function edit(Client $client, IndustryUnit $unit): View
    {
        $this->owned($client, $unit);
        $this->authorize('update', $unit);

        return view('industry-units.edit', [
            'client' => $client,
            'unit' => $unit,
        ]);
    }

    public function update(SaveIndustryUnitRequest $request, Client $client, IndustryUnit $unit, SaveIndustryUnit $action): RedirectResponse
    {
        $this->owned($client, $unit);

        $action->execute($client, $request->unitAttributes(), $request->user(), $unit);

        return redirect()
            ->to($this->portalRoute('clients.units.show', [$client, $unit]))
            ->with('status', __('ui.units.saved'));
    }

    public function status(ChangeRecordStatusRequest $request, Client $client, IndustryUnit $unit, SetIndustryUnitStatus $action): RedirectResponse
    {
        $this->owned($client, $unit);

        $action->execute($unit, RecordStatus::from($request->string('status')->toString()), $request->user());

        return redirect()
            ->to($this->portalRoute('clients.units.show', [$client, $unit]))
            ->with('status', __('ui.units.status_saved'));
    }

    private function owned(Client $client, IndustryUnit $unit): void
    {
        abort_unless($unit->client_id === $client->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function unitPayload(IndustryUnit $unit): array
    {
        return [
            'id' => $unit->id,
            'client_id' => $unit->client_id,
            'name' => $unit->name,
            'industry_category' => $unit->industry_category,
            'industry_category_label' => $unit->categoryLabel(),
            'activity' => $unit->activity,
            'product_name' => $unit->product_name,
            'site_address_line' => $unit->site_address_line,
            'site_village' => $unit->site_village,
            'site_taluka' => $unit->site_taluka,
            'site_district' => $unit->site_district,
            'site_state' => $unit->site_state,
            'site_pincode' => $unit->site_pincode,
            'site_contact_name' => $unit->site_contact_name,
            'site_contact_phone' => $unit->site_contact_phone,
            'owner_name' => $unit->owner_name,
            'status' => $unit->status?->value,
        ];
    }
}
