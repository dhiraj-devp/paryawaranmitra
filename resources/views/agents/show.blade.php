@php
    $portal = auth()->user()->portal->value;
    $active = $agent->status === \App\Enums\RecordStatus::Active;
    $dash = fn ($value) => filled($value) ? $value : '—';
@endphp

@extends('layouts.app')

@section('title', $agent->name)

@section('content')
    <p class="mb-4 text-sm">
        <a href="{{ route($portal.'.agents.index') }}" class="text-forest-800 hover:underline">{{ __('filing.agents') }}</a>
    </p>

    <x-ui.page-header :title="$agent->name" :description="$agent->contact_name">
        <x-slot:actions>
            <x-ui.badge :tone="$active ? 'success' : 'neutral'">{{ $agent->status->label() }}</x-ui.badge>
            @can('update', $agent)
                <x-ui.button variant="secondary" :href="route($portal.'.agents.edit', $agent)">{{ __('ui.table.edit') }}</x-ui.button>
            @endcan
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Agent KPI Metrics (deduplicated) --}}
    <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-7">
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('filing.agent_referrals') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $metrics['total_referrals'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('filing.agent_active_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-forest-800">{{ $metrics['active_files'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('filing.agent_historical_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $metrics['historical_files'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('filing.agent_completed_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $metrics['completed_files'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('filing.agent_removed_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-amber-700">{{ $metrics['removed_files'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('filing.agent_total_clients') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $metrics['total_clients'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('filing.agent_total_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $metrics['total_enquiries'] }}</p>
        </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card class="lg:col-span-2">
            <dl class="grid gap-4 p-5 sm:grid-cols-2">
                <x-ui.definition :label="__('filing.agent_name')">{{ $agent->name }}</x-ui.definition>
                <x-ui.definition :label="__('filing.agent_contact')">{{ $dash($agent->contact_name) }}</x-ui.definition>
                <x-ui.definition :label="__('filing.agent_mobile')">{{ $dash($agent->mobile) }}</x-ui.definition>
                <x-ui.definition :label="__('filing.agent_alternate_mobile')">{{ $dash($agent->alternate_mobile) }}</x-ui.definition>
                <x-ui.definition :label="__('filing.agent_email')">{{ $dash($agent->email) }}</x-ui.definition>
                <x-ui.definition :label="__('filing.agent_address')">{{ $dash($agent->office_address) }}</x-ui.definition>
            </dl>
            @if (filled($agent->notes))
                <div class="border-t border-line px-5 py-4">
                    <h2 class="text-xs font-medium text-muted">{{ __('filing.agent_notes') }}</h2>
                    <p class="mt-1 whitespace-pre-line text-sm text-ink">{{ $agent->notes }}</p>
                </div>
            @endif
        </x-ui.card>

        @can('update', $agent)
            <x-ui.card class="p-5">
                <h2 class="text-sm font-semibold">{{ __('ui.status.change') }}</h2>
                <form method="post" action="{{ route($portal.'.agents.status', $agent) }}" class="mt-4 grid gap-3">
                    @csrf
                    <x-ui.select id="agent-status-change" name="status" :label="__('ui.status.label')" :error="$errors->first('status')">
                        @foreach (\App\Enums\RecordStatus::cases() as $option)
                            <option value="{{ $option->value }}" @selected(old('status', $agent->status->value) === $option->value)>{{ $option->label() }}</option>
                        @endforeach
                    </x-ui.select>
                    <label class="flex items-start gap-2 text-sm text-ink">
                        <input type="checkbox" name="confirm_status" value="1" class="mt-1" @checked(old('confirm_status'))>
                        <span>{{ __('ui.status.confirm') }}</span>
                    </label>
                    @error('confirm_status')
                        <p class="text-sm text-red-700">{{ $message }}</p>
                    @enderror
                    <div>
                        <x-ui.button variant="secondary">{{ __('ui.status.change') }}</x-ui.button>
                    </div>
                </form>
            </x-ui.card>
        @endcan
    </div>

    {{-- Filter Bar for Agent Files & History --}}
    <x-ui.card class="mt-6 p-4">
        <form method="get" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[14rem_11rem_11rem_auto] lg:items-end">
            <x-ui.select id="agent-view-filter" name="view" :label="__('ui.enquiries.file_state')">
                <option value="all" @selected($viewFilter === 'all')>{{ __('filing.agent_filter_all') }}</option>
                <option value="active" @selected($viewFilter === 'active')>{{ __('filing.agent_filter_active') }}</option>
                <option value="historical" @selected($viewFilter === 'historical')>{{ __('filing.agent_filter_historical') }}</option>
                <option value="removed" @selected($viewFilter === 'removed')>{{ __('filing.agent_filter_removed') }}</option>
                <option value="completed" @selected($viewFilter === 'completed')>{{ __('filing.agent_filter_completed') }}</option>
                <option value="referrals" @selected($viewFilter === 'referrals')>{{ __('filing.agent_filter_referrals') }}</option>
            </x-ui.select>
            <x-ui.input id="agent-from-date" type="date" name="from_date" :label="__('filing.agent_from_date')" :value="$fromDate" />
            <x-ui.input id="agent-to-date" type="date" name="to_date" :label="__('filing.agent_to_date')" :value="$toDate" />
            <div class="flex gap-2">
                <x-ui.button variant="secondary">{{ __('ui.enquiries.filter') }}</x-ui.button>
                <a href="{{ route($portal.'.agents.show', $agent) }}" class="inline-flex items-center rounded-md border border-line px-3 py-2 text-sm text-muted hover:bg-canvas hover:text-ink">{{ __('ui.common.clear') }}</a>
            </div>
        </form>
    </x-ui.card>

    <h2 class="mt-6 mb-3 text-base font-semibold">{{ __('filing.agent_enquiries') }}</h2>
    <x-ui.card>
        @if ($enquiries->isEmpty())
            <x-ui.empty-state :title="__('filing.agent_no_enquiries')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.file_id') }} / {{ __('ui.enquiries.number') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.date') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.client') }} / {{ __('ui.enquiries.unit') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.service') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.agent') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                </x-slot:head>
                @foreach ($enquiries as $enquiry)
                    @php
                        $isOriginal = (int) $enquiry->original_agent_id === (int) $agent->id;
                        $isCurrent = $enquiry->agent_involved && (int) $enquiry->agent_id === (int) $agent->id;
                    @endphp
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3 text-muted">{{ $loop->iteration }}</td>
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.enquiries.show', $enquiry) }}" class="font-mono font-medium text-forest-800 hover:underline">{{ $enquiry->displayIdentifier() }}</a>
                            @if ($enquiry->workOrder)
                                <p class="text-xs text-muted">{{ $enquiry->workOrder->number }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $enquiry->enquiry_date?->format('d-m-Y') }}</td>
                        <td class="px-4 py-3">
                            <div>{{ $enquiry->client?->legal_name ?: $enquiry->contact_name }}</div>
                            @if ($enquiry->industryUnit)
                                <p class="text-xs text-muted">{{ $enquiry->industryUnit->name }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $enquiry->service?->name ?: '—' }}</td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-1">
                                @if ($isOriginal)
                                    <x-ui.badge tone="warning">{{ __('filing.agent_role_original') }}</x-ui.badge>
                                @endif
                                @if ($isCurrent)
                                    <x-ui.badge tone="success">{{ __('filing.agent_role_current') }}</x-ui.badge>
                                @else
                                    <x-ui.badge tone="neutral">{{ __('filing.agent_role_past') }}</x-ui.badge>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <x-ui.badge :tone="$enquiry->status->tone()">{{ $enquiry->status->label() }}</x-ui.badge>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </x-ui.card>

    <h2 class="mt-8 mb-3 text-base font-semibold">{{ __('filing.agent_original_referrals') }}</h2>
    <x-ui.card>
        @if ($originalReferrals->isEmpty())
            <x-ui.empty-state :title="__('filing.agent_no_referrals')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.file_id') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.date') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.client') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.current_agent') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                </x-slot:head>
                @foreach ($originalReferrals as $ref)
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3 text-muted">{{ $loop->iteration }}</td>
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.enquiries.show', $ref) }}" class="font-mono font-medium text-forest-800 hover:underline">{{ $ref->displayIdentifier() }}</a>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $ref->enquiry_date?->format('d-m-Y') }}</td>
                        <td class="px-4 py-3">{{ $ref->client?->legal_name ?: $ref->contact_name }}</td>
                        <td class="px-4 py-3">{{ $ref->agent_involved && $ref->agent ? $ref->agent->name : __('ui.enquiries.direct_client') }}</td>
                        <td class="px-4 py-3"><x-ui.badge :tone="$ref->status->tone()">{{ $ref->status->label() }}</x-ui.badge></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </x-ui.card>

    <h2 class="mt-8 mb-3 text-base font-semibold">{{ __('filing.agent_removed_history') }}</h2>
    <x-ui.card>
        @if ($agentHistories->isEmpty())
            <x-ui.empty-state :title="__('filing.agent_no_history')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.audit.when') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.file_id') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.audit.action') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.previous_agent') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.new_agent') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.reason') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.changed_by') }}</th>
                </x-slot:head>
                @foreach ($agentHistories as $agentLog)
                    <tr>
                        <td class="whitespace-nowrap px-4 py-3 text-muted">{{ $agentLog->assigned_at?->timezone(config('app.timezone'))->format('d-m-Y H:i') }}</td>
                        <td class="px-4 py-3">
                            @if ($agentLog->enquiry)
                                <a href="{{ route($portal.'.enquiries.show', [$agentLog->enquiry, 'tab' => 'agents']) }}" class="font-medium text-forest-800 hover:underline">
                                    {{ $agentLog->enquiry->displayIdentifier() }}
                                </a>
                            @else
                                —
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <x-ui.badge :tone="$agentLog->action === 'removed' ? 'danger' : ($agentLog->action === 'reassigned' ? 'warning' : 'success')">
                                {{ __('ui.enquiries.agent_action_'.$agentLog->action) }}
                            </x-ui.badge>
                        </td>
                        <td class="px-4 py-3">{{ $agentLog->previousAgent?->name ?? __('ui.common.none') }}</td>
                        <td class="px-4 py-3">{{ $agentLog->newAgent?->name ?? __('ui.common.none') }}</td>
                        <td class="px-4 py-3 text-muted">{{ $dash($agentLog->reason) }}</td>
                        <td class="px-4 py-3">{{ $agentLog->actor?->name ?? __('ui.audit.system') }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </x-ui.card>

    <h2 class="mt-8 mb-3 text-base font-semibold">{{ __('filing.agent_clients') }}</h2>
    <x-ui.card>
        @if ($clients->isEmpty())
            <x-ui.empty-state :title="__('filing.agent_no_clients')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.clients.legal_name') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.clients.district') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.clients.units') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.clients.enquiries_count') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                </x-slot:head>
                @foreach ($clients as $client)
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3 text-muted">{{ $loop->iteration }}</td>
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.clients.show', $client) }}" class="font-medium text-forest-800 hover:underline">{{ $client->legal_name }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $client->district ?: '—' }}</td>
                        <td class="px-4 py-3">{{ $client->industry_units_count }}</td>
                        <td class="px-4 py-3">{{ $client->enquiries_count }}</td>
                        <td class="px-4 py-3">
                            <x-ui.badge :tone="$client->status === \App\Enums\RecordStatus::Active ? 'success' : 'neutral'">{{ $client->status->label() }}</x-ui.badge>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </x-ui.card>

    <h2 class="mt-8 mb-3 text-base font-semibold">{{ __('ui.clients.history') }}</h2>
    <x-ui.card>
        @if ($history->isEmpty())
            <x-ui.empty-state :title="__('ui.clients.no_history')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.audit.when') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.audit.actor') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.audit.action') }}</th>
                </x-slot:head>
                @foreach ($history as $log)
                    <tr>
                        <td class="px-4 py-3 text-muted">{{ $loop->iteration }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-muted">{{ $log->created_at?->timezone(config('app.timezone'))->format('d-m-Y H:i') }}</td>
                        <td class="px-4 py-3">{{ $log->actor?->name ?? __('ui.audit.system') }}</td>
                        <td class="px-4 py-3">{{ $log->label() }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </x-ui.card>
@endsection
