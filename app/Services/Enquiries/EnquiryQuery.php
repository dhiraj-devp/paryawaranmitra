<?php

namespace App\Services\Enquiries;

use App\Enums\EnquiryStatus;
use App\Enums\WorkOrderStatus;
use App\Models\Enquiry;
use App\Support\LikeTerm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class EnquiryQuery
{
    /**
     * @return array<string, string>
     */
    public function filters(Request $request): array
    {
        $search = trim((string) $request->query('q', ''));
        $search = mb_strlen($search) >= 2 ? mb_substr($search, 0, 100) : '';

        return [
            'q' => $search,
            'from_date' => $this->cleanDate($request->query('from_date')),
            'to_date' => $this->cleanDate($request->query('to_date')),
            'client_id' => $this->cleanIntString($request->query('client_id')),
            'industry_unit_id' => $this->cleanIntString($request->query('industry_unit_id')),
            'original_agent_id' => $this->cleanAgentFilter($request->query('original_agent_id')),
            'current_agent_id' => $this->cleanAgentFilter($request->query('current_agent_id')),
            'official_person' => in_array((string) $request->query('official_person', ''), ['yes', 'no'], true)
                ? (string) $request->query('official_person')
                : '',
            'assigned_to' => $this->cleanAssigneeFilter($request->query('assigned_to')),
            'service_id' => $this->cleanIntString($request->query('service_id')),
            'application_status' => $this->cleanApplicationStatus($request->query('application_status')),
            'status' => EnquiryStatus::tryFrom((string) $request->query('status', ''))?->value ?? '',
            'follow_up' => in_array((string) $request->query('follow_up', ''), ['today', 'overdue', 'upcoming', 'none'], true)
                ? (string) $request->query('follow_up')
                : '',
            'file_state' => in_array((string) $request->query('file_state', ''), ['active', 'completed'], true)
                ? (string) $request->query('file_state')
                : '',
            'sort' => in_array((string) $request->query('sort', ''), ['newest', 'oldest', 'number', 'client', 'follow_up', 'status'], true)
                ? (string) $request->query('sort')
                : 'newest',
        ];
    }

    /**
     * @param  array<string, string>  $filters
     */
    public function query(array $filters): Builder
    {
        $query = Enquiry::query()
            ->with([
                'client',
                'industryUnit',
                'service',
                'assignee',
                'agent',
                'originalAgent',
                'workOrder.stages',
            ])
            ->withExists(['workOrder', 'followUps', 'followUpRecords', 'clientInfoPdfVersions'])
            ->withExists(['clientInfoDocument as has_manual_client_info_edits' => fn (Builder $q) => $q->where('has_manual_edits', true)]);

        if ($filters['from_date'] !== '') {
            $query->whereDate('enquiries.enquiry_date', '>=', $filters['from_date']);
        }

        if ($filters['to_date'] !== '') {
            $query->whereDate('enquiries.enquiry_date', '<=', $filters['to_date']);
        }

        if ($filters['client_id'] !== '') {
            $query->where('enquiries.client_id', (int) $filters['client_id']);
        }

        if ($filters['industry_unit_id'] !== '') {
            $query->where('enquiries.industry_unit_id', (int) $filters['industry_unit_id']);
        }

        if ($filters['original_agent_id'] === 'none') {
            $query->whereNull('enquiries.original_agent_id');
        } elseif ($filters['original_agent_id'] !== '') {
            $query->where('enquiries.original_agent_id', (int) $filters['original_agent_id']);
        }

        if ($filters['current_agent_id'] === 'none') {
            $query->where(function (Builder $q): void {
                $q->where('enquiries.agent_involved', false)->orWhereNull('enquiries.agent_id');
            });
        } elseif ($filters['current_agent_id'] !== '') {
            $query->where('enquiries.agent_involved', true)
                ->where('enquiries.agent_id', (int) $filters['current_agent_id']);
        }

        if ($filters['official_person'] === 'yes') {
            $query->where('enquiries.official_person_involved', true);
        } elseif ($filters['official_person'] === 'no') {
            $query->where('enquiries.official_person_involved', false);
        }

        if ($filters['assigned_to'] === 'unassigned') {
            $query->whereNull('enquiries.assigned_to');
        } elseif ($filters['assigned_to'] !== '') {
            $query->where('enquiries.assigned_to', (int) $filters['assigned_to']);
        }

        if ($filters['service_id'] !== '') {
            $query->where('enquiries.service_id', (int) $filters['service_id']);
        }

        if ($filters['status'] !== '') {
            $query->where('enquiries.status', $filters['status']);
        }

        if ($filters['application_status'] === 'not_converted') {
            $query->whereDoesntHave('workOrder');
        } elseif ($filters['application_status'] !== '') {
            $query->whereHas('workOrder', fn (Builder $wo) => $wo->where('status', $filters['application_status']));
        }

        if ($filters['follow_up'] === 'today') {
            $query->whereDate('enquiries.next_follow_up_on', '=', today())
                ->whereNotIn('enquiries.status', [EnquiryStatus::Converted->value, EnquiryStatus::Lost->value]);
        } elseif ($filters['follow_up'] === 'overdue') {
            $query->whereDate('enquiries.next_follow_up_on', '<', today())
                ->whereNotIn('enquiries.status', [EnquiryStatus::Converted->value, EnquiryStatus::Lost->value]);
        } elseif ($filters['follow_up'] === 'upcoming') {
            $query->whereDate('enquiries.next_follow_up_on', '>=', today());
        } elseif ($filters['follow_up'] === 'none') {
            $query->whereNull('enquiries.next_follow_up_on');
        }

        if ($filters['file_state'] === 'active') {
            $this->applyActiveScope($query);
        } elseif ($filters['file_state'] === 'completed') {
            $this->applyCompletedScope($query);
        }

        if ($filters['q'] !== '') {
            $like = LikeTerm::contains($filters['q']);

            $query->where(function (Builder $q) use ($like): void {
                $q->where('enquiries.number', 'like', $like)
                    ->orWhere('enquiries.file_code', 'like', $like)
                    ->orWhere('enquiries.contact_name', 'like', $like)
                    ->orWhere('enquiries.mobile', 'like', $like)
                    ->orWhere('enquiries.email', 'like', $like)
                    ->orWhere('enquiries.product_name', 'like', $like)
                    ->orWhere('enquiries.official_person_name', 'like', $like)
                    ->orWhere('enquiries.official_person_mobile', 'like', $like)
                    ->orWhereHas('client', fn (Builder $c) => $c->where('legal_name', 'like', $like)->orWhere('trade_name', 'like', $like))
                    ->orWhereHas('industryUnit', fn (Builder $u) => $u->where('name', 'like', $like)->orWhere('site_district', 'like', $like)->orWhere('owner_name', 'like', $like))
                    ->orWhereHas('agent', fn (Builder $a) => $a->where('name', 'like', $like)->orWhere('mobile', 'like', $like))
                    ->orWhereHas('originalAgent', fn (Builder $oa) => $oa->where('name', 'like', $like)->orWhere('mobile', 'like', $like))
                    ->orWhereHas('service', fn (Builder $s) => $s->where('name', 'like', $like)->orWhere('code', 'like', $like))
                    ->orWhereHas('assignee', fn (Builder $u) => $u->where('name', 'like', $like))
                    ->orWhereHas('workOrder', fn (Builder $wo) => $wo->where('number', 'like', $like));
            });
        }

        return match ($filters['sort']) {
            'oldest' => $query->orderBy('enquiries.enquiry_date')->orderBy('enquiries.id'),
            'number' => $query->orderByRaw('COALESCE(enquiries.file_code, enquiries.number)'),
            'client' => $query->orderBy(
                \App\Models\Client::query()
                    ->select('legal_name')
                    ->whereColumn('clients.id', 'enquiries.client_id')
                    ->limit(1)
            )->orderByDesc('enquiries.id'),
            'follow_up' => $query->orderByRaw('CASE WHEN enquiries.next_follow_up_on IS NULL THEN 1 ELSE 0 END')
                ->orderBy('enquiries.next_follow_up_on')
                ->orderByDesc('enquiries.id'),
            'status' => $query->orderBy('enquiries.status')->orderByDesc('enquiries.id'),
            default => $query->orderByDesc('enquiries.enquiry_date')->orderByDesc('enquiries.id'),
        };
    }

    /**
     * @return array<string, int>
     */
    public function summary(): array
    {
        $closedWorkOrderStatuses = [WorkOrderStatus::Completed->value, WorkOrderStatus::Closed->value];

        return [
            'total' => Enquiry::query()->count(),
            'new' => Enquiry::query()->where('status', EnquiryStatus::New->value)->count(),
            'active' => Enquiry::query()->tap(fn (Builder $q) => $this->applyActiveScope($q))->count(),
            'due_today' => Enquiry::query()
                ->whereDate('next_follow_up_on', '=', today())
                ->whereNotIn('status', [EnquiryStatus::Converted->value, EnquiryStatus::Lost->value])
                ->count(),
            'overdue' => Enquiry::query()
                ->whereDate('next_follow_up_on', '<', today())
                ->whereNotIn('status', [EnquiryStatus::Converted->value, EnquiryStatus::Lost->value])
                ->count(),
            'completed' => Enquiry::query()
                ->where('status', EnquiryStatus::Converted->value)
                ->whereHas('workOrder', fn (Builder $wo) => $wo->whereIn('status', $closedWorkOrderStatuses))
                ->count(),
            'unassigned' => Enquiry::query()
                ->whereNull('assigned_to')
                ->whereNotIn('status', [EnquiryStatus::Converted->value, EnquiryStatus::Lost->value])
                ->count(),
        ];
    }

    private function applyActiveScope(Builder $query): void
    {
        $closed = [WorkOrderStatus::Completed->value, WorkOrderStatus::Closed->value];

        $query->where('enquiries.status', '!=', EnquiryStatus::Lost->value)
            ->where(function (Builder $q) use ($closed): void {
                $q->where('enquiries.status', '!=', EnquiryStatus::Converted->value)
                    ->orWhereHas('workOrder', fn (Builder $wo) => $wo->whereNotIn('status', $closed));
            });
    }

    private function applyCompletedScope(Builder $query): void
    {
        $closed = [WorkOrderStatus::Completed->value, WorkOrderStatus::Closed->value];

        $query->where('enquiries.status', EnquiryStatus::Converted->value)
            ->whereHas('workOrder', fn (Builder $wo) => $wo->whereIn('status', $closed));
    }

    private function cleanDate(mixed $value): string
    {
        $raw = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1 ? $raw : '';
    }

    private function cleanIntString(mixed $value): string
    {
        $id = (int) $value;

        return $id > 0 ? (string) $id : '';
    }

    private function cleanAgentFilter(mixed $value): string
    {
        $raw = trim((string) $value);
        if ($raw === 'none') {
            return 'none';
        }

        return $this->cleanIntString($raw);
    }

    private function cleanAssigneeFilter(mixed $value): string
    {
        $raw = trim((string) $value);
        if ($raw === 'unassigned') {
            return 'unassigned';
        }

        return $this->cleanIntString($raw);
    }

    private function cleanApplicationStatus(mixed $value): string
    {
        $raw = trim((string) $value);
        if ($raw === 'not_converted') {
            return 'not_converted';
        }

        return WorkOrderStatus::tryFrom($raw)?->value ?? '';
    }
}
