<?php

namespace App\Http\Controllers;

use App\Actions\Clients\DeleteClient;
use App\Actions\Clients\SaveClient;
use App\Actions\Clients\SetClientStatus;
use App\Enums\ClientConstitution;
use App\Enums\EnquiryStatus;
use App\Enums\RecordStatus;
use App\Enums\WorkOrderStatus;
use App\Http\Requests\ChangeRecordStatusRequest;
use App\Http\Requests\SaveClientRequest;
use App\Models\Agent;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\WorkOrder;
use App\Services\Clients\ClientHistory;
use App\Services\Enquiries\EnquiryOptions;
use App\Support\LikeTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ClientController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Client::class);

        $search = $this->term($request);
        $status = $this->requestedStatus($request);

        $clients = Client::query()
            ->withCount('industryUnits')
            ->withExists(['enquiries', 'workOrders', 'followUpRecords'])
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($search !== null, function ($query) use ($search) {
                $like = LikeTerm::contains($search);

                $query->where(function ($query) use ($like) {
                    $query->where('legal_name', 'like', $like)
                        ->orWhere('trade_name', 'like', $like)
                        ->orWhere('pan', 'like', $like)
                        ->orWhere('gstin', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('district', 'like', $like)
                        ->orWhere('city', 'like', $like)
                        ->orWhereHas('industryUnits', fn ($query) => $query->where('name', 'like', $like));
                });
            })
            ->orderBy('legal_name')
            ->paginate(15)
            ->withQueryString();

        return view('clients.index', [
            'clients' => $clients,
            'search' => $search ?? '',
            'status' => $status?->value ?? '',
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Client::class);

        $term = trim((string) $request->query('q', ''));
        $like = $term !== '' ? LikeTerm::contains(mb_substr($term, 0, 100)) : null;

        $clients = Client::query()
            ->where('status', RecordStatus::Active)
            ->when($like !== null, function ($query) use ($like) {
                $query->where(function ($query) use ($like) {
                    $query->where('legal_name', 'like', $like)
                        ->orWhere('trade_name', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('gstin', 'like', $like)
                        ->orWhere('pan', 'like', $like);
                });
            })
            ->orderBy('legal_name')
            ->limit(20)
            ->get([
                'id',
                'legal_name',
                'trade_name',
                'phone',
                'email',
                'contact_name',
                'gstin',
                'pan',
                'district',
                'city',
            ]);

        return response()->json([
            'data' => $clients->map(fn (Client $client) => [
                'id' => $client->id,
                'legal_name' => $client->legal_name,
                'trade_name' => $client->trade_name,
                'phone' => $client->phone,
                'email' => $client->email,
                'contact_name' => $client->contact_name,
                'gstin' => $client->gstin,
                'pan' => $client->pan,
                'district' => $client->district,
                'city' => $client->city,
            ])->values(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Client::class);

        return view('clients.create', [
            'client' => new Client([
                'state' => 'Maharashtra',
                'constitution' => ClientConstitution::PrivateLimited,
            ]),
            'agents' => Agent::query()->where('status', RecordStatus::Active)->orderBy('name')->get(),
        ]);
    }

    public function store(SaveClientRequest $request, SaveClient $action): RedirectResponse|JsonResponse
    {
        $client = $action->execute(
            $request->clientAttributes(),
            $request->user(),
            duplicateAcknowledged: $request->boolean('acknowledge_duplicate'),
            newAgent: $request->newAgent(),
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('ui.clients.saved'),
                'client' => [
                    'id' => $client->id,
                    'legal_name' => $client->legal_name,
                    'trade_name' => $client->trade_name,
                    'phone' => $client->phone,
                    'email' => $client->email,
                    'contact_name' => $client->contact_name,
                    'gstin' => $client->gstin,
                    'pan' => $client->pan,
                    'district' => $client->district,
                    'city' => $client->city,
                ],
            ], 201);
        }

        return redirect()
            ->to($this->portalRoute('clients.show', $client))
            ->with('status', __('ui.clients.saved'));
    }

    public function show(Client $client, Request $request, ClientHistory $history, EnquiryOptions $options): View
    {
        $this->authorize('view', $client);

        $search = $this->term($request);
        $status = $this->requestedStatus($request);

        $units = $client->industryUnits()
            ->withCount(['enquiries', 'workOrders'])
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($search !== null, fn ($query) => $query->where('name', 'like', LikeTerm::contains($search)))
            ->orderBy('name')
            ->paginate(15, ['*'], 'units')
            ->withQueryString();

        $client->load(['followUpRecords.assignee', 'agent']);

        $closedWorkOrderStatuses = [WorkOrderStatus::Completed->value, WorkOrderStatus::Closed->value];
        $totalFiles = $client->enquiries()->count();
        $completedFiles = $client->enquiries()
            ->where('status', EnquiryStatus::Converted->value)
            ->whereHas('workOrder', fn ($q) => $q->whereIn('status', $closedWorkOrderStatuses))
            ->count();
        $activeFiles = $client->enquiries()
            ->where('status', '!=', EnquiryStatus::Lost->value)
            ->where(function ($q) use ($closedWorkOrderStatuses): void {
                $q->where('status', '!=', EnquiryStatus::Converted->value)
                    ->orWhereHas('workOrder', fn ($wo) => $wo->whereNotIn('status', $closedWorkOrderStatuses));
            })
            ->count();
        $outstandingWorkOrders = $client->workOrders()
            ->whereNotIn('status', $closedWorkOrderStatuses)
            ->count();

        $recentFiles = $client->enquiries()
            ->with(['industryUnit', 'service', 'originalAgent', 'agent', 'assignee', 'workOrder.stages'])
            ->orderByDesc('enquiry_date')
            ->orderByDesc('id')
            ->limit(15)
            ->get();

        $recentFileFollowUps = FollowUp::query()
            ->with(['assignee', 'creator', 'followable'])
            ->where(function ($q) use ($client): void {
                $q->where(function ($sq) use ($client): void {
                    $sq->where('followable_type', Enquiry::class)
                        ->whereIn('followable_id', $client->enquiries()->select('id'));
                })->orWhere(function ($sq) use ($client): void {
                    $sq->where('followable_type', WorkOrder::class)
                        ->whereIn('followable_id', $client->workOrders()->select('id'));
                });
            })
            ->orderByDesc('scheduled_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return view('clients.show', [
            'client' => $client,
            'units' => $units,
            'history' => $history->forClient($client),
            'search' => $search ?? '',
            'status' => $status?->value ?? '',
            'staff' => $options->staff(),
            'profileKpis' => [
                'total_units' => $client->industryUnits()->count(),
                'total_files' => $totalFiles,
                'active_files' => $activeFiles,
                'completed_files' => $completedFiles,
                'outstanding_work' => $outstandingWorkOrders,
            ],
            'recentFiles' => $recentFiles,
            'recentFileFollowUps' => $recentFileFollowUps,
        ]);
    }

    public function edit(Client $client): View
    {
        $this->authorize('update', $client);

        return view('clients.edit', [
            'client' => $client,
            'agents' => Agent::query()
                ->where(fn ($query) => $query->where('status', RecordStatus::Active)->orWhere('id', $client->agent_id))
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function update(SaveClientRequest $request, Client $client, SaveClient $action): RedirectResponse
    {
        $action->execute(
            $request->clientAttributes(),
            $request->user(),
            $client,
            $request->boolean('acknowledge_duplicate'),
            $request->newAgent(),
        );

        return redirect()
            ->to($this->portalRoute('clients.show', $client))
            ->with('status', __('ui.clients.saved'));
    }

    public function status(ChangeRecordStatusRequest $request, Client $client, SetClientStatus $action): RedirectResponse
    {
        $action->execute($client, RecordStatus::from($request->string('status')->toString()), $request->user());

        return redirect()
            ->to($this->portalRoute('clients.show', $client))
            ->with('status', __('ui.clients.status_saved'));
    }

    private function term(Request $request): ?string
    {
        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) < 2) {
            return null;
        }

        return mb_substr($term, 0, 100);
    }

    private function requestedStatus(Request $request): ?RecordStatus
    {
        $status = (string) $request->query('status', '');

        return RecordStatus::tryFrom($status);
    }

    public function destroy(Request $request, Client $client, DeleteClient $action): RedirectResponse
    {
        $this->authorize('delete', $client);
        $request->validate(['confirm_delete' => ['accepted']]);
        $action->execute($client, $request->user());

        return redirect()->to($this->portalRoute('clients.index'))->with('status', __('ui.clients.deleted'));
    }

    public function destroyMany(Request $request, DeleteClient $action): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'confirm_delete' => ['accepted'],
        ]);

        $rows = Client::query()->whereIn('id', $data['ids'])->get();
        abort_if($rows->count() !== count(array_unique($data['ids'])), 404);

        foreach ($rows as $client) {
            $this->authorize('delete', $client);
        }

        foreach ($rows as $client) {
            $action->execute($client, $request->user());
        }

        return redirect()->to($this->portalRoute('clients.index'))->with('status', __('ui.clients.deleted'));
    }
}
