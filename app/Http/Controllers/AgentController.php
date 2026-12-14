<?php

namespace App\Http\Controllers;

use App\Actions\Agents\SaveAgent;
use App\Actions\Agents\SetAgentStatus;
use App\Enums\EnquiryStatus;
use App\Enums\RecordStatus;
use App\Enums\WorkOrderStatus;
use App\Http\Requests\ChangeRecordStatusRequest;
use App\Http\Requests\SaveAgentRequest;
use App\Models\Agent;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\EnquiryAgentHistory;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\SubjectHistory;
use App\Support\LikeTerm;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AgentController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Agent::class);

        $search = $this->term($request);
        $status = RecordStatus::tryFrom((string) $request->query('status', ''));

        $agents = Agent::query()
            ->withCount(['clients', 'enquiries', 'activeEnquiries'])
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($search !== null, function ($query) use ($search) {
                $like = LikeTerm::contains($search);

                $query->where(function ($query) use ($like) {
                    $query->where('name', 'like', $like)
                        ->orWhere('contact_name', 'like', $like)
                        ->orWhere('mobile', 'like', $like)
                        ->orWhere('alternate_mobile', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('office_address', 'like', $like);
                });
            })
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('agents.index', [
            'agents' => $agents,
            'search' => $search ?? '',
            'status' => $status?->value ?? '',
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Agent::class);

        $term = trim((string) $request->query('q', ''));
        $like = $term !== '' ? LikeTerm::contains(mb_substr($term, 0, 100)) : null;

        $agents = Agent::query()
            ->active()
            ->when($like !== null, function ($query) use ($like) {
                $query->where(function ($query) use ($like) {
                    $query->where('name', 'like', $like)
                        ->orWhere('contact_name', 'like', $like)
                        ->orWhere('mobile', 'like', $like)
                        ->orWhere('alternate_mobile', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });
            })
            ->orderBy('name')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => $agents->map(fn (Agent $agent) => $this->agentPayload($agent))->values(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Agent::class);

        $agent = new Agent;
        $agent->status = RecordStatus::Active;

        return view('agents.form', ['agent' => $agent]);
    }

    public function store(SaveAgentRequest $request, SaveAgent $action): RedirectResponse|JsonResponse
    {
        $agent = $action->execute($request->agentAttributes(), $request->user());

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('filing.agent_saved'),
                'agent' => $this->agentPayload($agent),
            ], 201);
        }

        return redirect()->to($this->portalRoute('agents.index'))->with('status', __('filing.agent_saved'));
    }

    public function show(Request $request, Agent $agent, SubjectHistory $history): View
    {
        $this->authorize('view', $agent);

        $viewFilter = in_array((string) $request->query('view', 'all'), ['all', 'active', 'historical', 'removed', 'completed', 'referrals'], true)
            ? (string) $request->query('view', 'all')
            : 'all';
        $fromDate = $this->cleanDate($request->query('from_date'));
        $toDate = $this->cleanDate($request->query('to_date'));

        $closedWorkOrderStatuses = [WorkOrderStatus::Completed->value, WorkOrderStatus::Closed->value];

        // Deduplicated counts across distinct enquiries.
        $totalReferralsCount = Enquiry::query()
            ->where('original_agent_id', $agent->id)
            ->count();

        $activeFilesCount = Enquiry::query()
            ->where('agent_involved', true)
            ->where('agent_id', $agent->id)
            ->where('status', '!=', EnquiryStatus::Lost->value)
            ->where(function (Builder $q) use ($closedWorkOrderStatuses): void {
                $q->where('status', '!=', EnquiryStatus::Converted->value)
                    ->orWhereHas('workOrder', fn (Builder $wo) => $wo->whereNotIn('status', $closedWorkOrderStatuses));
            })
            ->count();

        $associatedBase = fn (): Builder => Enquiry::query()->where(function (Builder $q) use ($agent): void {
            $q->where('original_agent_id', $agent->id)
                ->orWhere(function (Builder $cur) use ($agent): void {
                    $cur->where('agent_involved', true)->where('agent_id', $agent->id);
                })
                ->orWhereHas('agentHistories', function (Builder $hq) use ($agent): void {
                    $hq->where('previous_agent_id', $agent->id)->orWhere('new_agent_id', $agent->id);
                });
        });

        $completedFilesCount = $associatedBase()
            ->where('status', EnquiryStatus::Converted->value)
            ->whereHas('workOrder', fn (Builder $wo) => $wo->whereIn('status', $closedWorkOrderStatuses))
            ->count();

        $historicalFilesCount = $associatedBase()
            ->where(function (Builder $q) use ($agent): void {
                $q->where('agent_involved', false)
                    ->orWhereNull('agent_id')
                    ->orWhere('agent_id', '!=', $agent->id);
            })
            ->count();

        $removedHistoryQuery = EnquiryAgentHistory::query()
            ->with(['enquiry.client', 'enquiry.industryUnit', 'previousAgent', 'newAgent', 'actor'])
            ->where(function (Builder $q) use ($agent): void {
                $q->where('previous_agent_id', $agent->id)
                    ->orWhere('new_agent_id', $agent->id);
            })
            ->when($fromDate !== '', fn (Builder $q) => $q->whereDate('created_at', '>=', $fromDate))
            ->when($toDate !== '', fn (Builder $q) => $q->whereDate('created_at', '<=', $toDate))
            ->orderByDesc('id');

        $removedCount = EnquiryAgentHistory::query()
            ->where('previous_agent_id', $agent->id)
            ->whereIn('action', ['reassigned', 'removed'])
            ->distinct('enquiry_id')
            ->count('enquiry_id');

        $agentHistories = $removedHistoryQuery->get();

        $filteredEnquiriesQuery = $associatedBase()
            ->with(['client', 'industryUnit', 'service', 'assignee', 'originalAgent', 'agent', 'workOrder.stages'])
            ->when($fromDate !== '', fn (Builder $q) => $q->whereDate('enquiry_date', '>=', $fromDate))
            ->when($toDate !== '', fn (Builder $q) => $q->whereDate('enquiry_date', '<=', $toDate));

        if ($viewFilter === 'active') {
            $filteredEnquiriesQuery
                ->where('agent_involved', true)
                ->where('agent_id', $agent->id)
                ->where('status', '!=', EnquiryStatus::Lost->value)
                ->where(function (Builder $q) use ($closedWorkOrderStatuses): void {
                    $q->where('status', '!=', EnquiryStatus::Converted->value)
                        ->orWhereHas('workOrder', fn (Builder $wo) => $wo->whereNotIn('status', $closedWorkOrderStatuses));
                });
        } elseif ($viewFilter === 'historical') {
            $filteredEnquiriesQuery->where(function (Builder $q) use ($agent): void {
                $q->where('agent_involved', false)
                    ->orWhereNull('agent_id')
                    ->orWhere('agent_id', '!=', $agent->id);
            });
        } elseif ($viewFilter === 'removed') {
            $filteredEnquiriesQuery->whereHas('agentHistories', function (Builder $hq) use ($agent): void {
                $hq->where('previous_agent_id', $agent->id)->whereIn('action', ['reassigned', 'removed']);
            });
        } elseif ($viewFilter === 'completed') {
            $filteredEnquiriesQuery
                ->where('status', EnquiryStatus::Converted->value)
                ->whereHas('workOrder', fn (Builder $wo) => $wo->whereIn('status', $closedWorkOrderStatuses));
        } elseif ($viewFilter === 'referrals') {
            $filteredEnquiriesQuery->where('original_agent_id', $agent->id);
        }

        $enquiries = $filteredEnquiriesQuery
            ->orderByDesc('enquiry_date')
            ->orderByDesc('id')
            ->get();

        $originalReferrals = Enquiry::query()
            ->where('original_agent_id', $agent->id)
            ->with(['client', 'industryUnit', 'service', 'agent', 'workOrder'])
            ->when($fromDate !== '', fn (Builder $q) => $q->whereDate('enquiry_date', '>=', $fromDate))
            ->when($toDate !== '', fn (Builder $q) => $q->whereDate('enquiry_date', '<=', $toDate))
            ->orderByDesc('enquiry_date')
            ->orderByDesc('id')
            ->get();

        $clients = Client::query()
            ->where(function (Builder $q) use ($agent): void {
                $q->where('agent_id', $agent->id)
                    ->orWhereHas('enquiries', function (Builder $eq) use ($agent): void {
                        $eq->where('original_agent_id', $agent->id)
                            ->orWhere(fn (Builder $c) => $c->where('agent_involved', true)->where('agent_id', $agent->id))
                            ->orWhereHas('agentHistories', fn (Builder $hq) => $hq->where('previous_agent_id', $agent->id)->orWhere('new_agent_id', $agent->id));
                    });
            })
            ->withCount(['industryUnits', 'enquiries'])
            ->orderBy('legal_name')
            ->get();

        return view('agents.show', [
            'agent' => $agent,
            'clients' => $clients,
            'enquiries' => $enquiries,
            'originalReferrals' => $originalReferrals,
            'agentHistories' => $agentHistories,
            'history' => $history->for($agent),
            'viewFilter' => $viewFilter,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
            'metrics' => [
                'total_referrals' => $totalReferralsCount,
                'active_files' => $activeFilesCount,
                'historical_files' => $historicalFilesCount,
                'completed_files' => $completedFilesCount,
                'removed_files' => $removedCount,
                'total_clients' => $clients->count(),
                'total_enquiries' => $associatedBase()->count(),
            ],
        ]);
    }

    public function edit(Agent $agent): View
    {
        $this->authorize('update', $agent);

        return view('agents.form', ['agent' => $agent]);
    }

    public function update(SaveAgentRequest $request, Agent $agent, SaveAgent $action): RedirectResponse
    {
        $status = $request->boolean('is_active') ? RecordStatus::Active : RecordStatus::Inactive;
        $action->execute($request->agentAttributes(), $request->user(), $agent, $status);

        return redirect()->to($this->portalRoute('agents.show', $agent))->with('status', __('filing.agent_saved'));
    }

    public function status(ChangeRecordStatusRequest $request, Agent $agent, SetAgentStatus $action): RedirectResponse
    {
        $this->authorize('update', $agent);

        $action->execute($agent, RecordStatus::from($request->string('status')->toString()), $request->user());

        return redirect()->to($this->portalRoute('agents.show', $agent))->with('status', __('filing.agent_status_saved'));
    }

    public function destroy(Request $request, Agent $agent, AuditLogger $audit, SetAgentStatus $statusAction): RedirectResponse
    {
        $this->authorize('delete', $agent);

        if ($agent->isReferenced()) {
            $statusAction->execute($agent, RecordStatus::Inactive, $request->user());

            return redirect()->to($this->portalRoute('agents.index'))->with('status', __('filing.agent_archived'));
        }

        $audit->log(
            action: 'agent.deleted',
            subject: $agent,
            oldValues: $agent->auditSnapshot(),
            actor: $request->user(),
            portal: $request->user()->portal,
        );
        $agent->delete();

        return redirect()->to($this->portalRoute('agents.index'))->with('status', __('filing.agent_deleted'));
    }

    private function term(Request $request): ?string
    {
        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) < 2) {
            return null;
        }

        return mb_substr($term, 0, 100);
    }

    private function cleanDate(mixed $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return '';
        }

        return $raw;
    }

    /**
     * @return array<string, mixed>
     */
    private function agentPayload(Agent $agent): array
    {
        return [
            'id' => $agent->id,
            'name' => $agent->name,
            'contact_name' => $agent->contact_name,
            'mobile' => $agent->mobile,
            'alternate_mobile' => $agent->alternate_mobile,
            'email' => $agent->email,
            'office_address' => $agent->office_address,
            'status' => $agent->status?->value,
            'status_label' => $agent->status?->label(),
        ];
    }
}
