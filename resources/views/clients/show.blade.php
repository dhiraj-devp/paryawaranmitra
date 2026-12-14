@php
    $portal = auth()->user()->portal->value;
    $active = $client->status === \App\Enums\RecordStatus::Active;
@endphp

@extends('layouts.app')

@section('title', $client->legal_name)

@section('content')
    <p class="mb-4 text-sm"><a href="{{ route($portal.'.clients.index') }}" class="text-forest-800 hover:underline">{{ __('ui.clients.back') }}</a></p>

    <x-ui.page-header :title="$client->legal_name" :description="$client->trade_name">
        <x-slot:actions>
            <x-ui.badge :tone="$active ? 'success' : 'neutral'">{{ $client->status->label() }}</x-ui.badge>
            @can('update', $client)
                <x-ui.button variant="secondary" :href="route($portal.'.clients.edit', $client)">{{ __('ui.clients.edit') }}</x-ui.button>
            @endcan
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Client Profile KPIs --}}
    <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.clients.total_units') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $profileKpis['total_units'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.clients.total_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $profileKpis['total_files'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.clients.active_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-forest-800">{{ $profileKpis['active_files'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.clients.completed_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $profileKpis['completed_files'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.clients.outstanding_work') }}</p>
            <p class="mt-1 text-xl font-semibold text-amber-700">{{ $profileKpis['outstanding_work'] }}</p>
        </div>
    </div>

    @if ($client->agent)
        <x-ui.card class="mb-4">
            <h2 class="border-b border-line px-5 py-3 text-sm font-semibold">{{ __('filing.agent_heading') }}</h2>
            <dl class="grid gap-4 p-5 sm:grid-cols-2">
                <x-ui.definition :label="__('filing.agent_name')">
                    <a href="{{ route($portal.'.agents.show', $client->agent) }}" class="text-forest-800 hover:underline">{{ $client->agent->name }}</a>
                </x-ui.definition>
                <x-ui.definition :label="__('filing.agent_contact')">{{ $client->agent->contact_name }}</x-ui.definition>
                <x-ui.definition :label="__('filing.agent_mobile')">{{ $client->agent->mobile }}</x-ui.definition>
                <x-ui.definition :label="__('filing.agent_email')">{{ $client->agent->email }}</x-ui.definition>
                <div class="sm:col-span-2">
                    <x-ui.definition :label="__('filing.agent_address')">{{ $client->agent->office_address }}</x-ui.definition>
                </div>
            </dl>
        </x-ui.card>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card>
            <dl class="grid gap-4 p-5 sm:grid-cols-2">
                <x-ui.definition :label="__('ui.clients.constitution')">{{ $client->constitution->label() }}</x-ui.definition>
                <x-ui.definition :label="__('ui.clients.pan')">{{ $client->pan }}</x-ui.definition>
                <x-ui.definition :label="__('ui.clients.gstin')">{{ $client->gstin }}</x-ui.definition>
                <x-ui.definition :label="__('ui.clients.contact_name')">{{ $client->contact_name }}</x-ui.definition>
                <x-ui.definition :label="__('ui.clients.phone')">{{ $client->phone }}</x-ui.definition>
                <x-ui.definition :label="__('ui.clients.email')">{{ $client->email }}</x-ui.definition>
            </dl>
        </x-ui.card>
        <x-ui.card>
            <dl class="grid gap-4 p-5 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-ui.definition :label="__('ui.clients.office')">{{ $client->address_line }}</x-ui.definition>
                </div>
                <x-ui.definition :label="__('ui.clients.city')">{{ $client->city }}</x-ui.definition>
                <x-ui.definition :label="__('ui.clients.district')">{{ $client->district }}</x-ui.definition>
                <x-ui.definition :label="__('ui.clients.state')">{{ $client->state }}</x-ui.definition>
                <x-ui.definition :label="__('ui.clients.pincode')">{{ $client->pincode }}</x-ui.definition>
            </dl>
        </x-ui.card>
    </div>

    @if ($client->notes)
        <x-ui.card class="mt-4 p-5">
            <h2 class="text-sm font-semibold">{{ __('ui.clients.notes') }}</h2>
            <p class="mt-2 whitespace-pre-line text-sm text-ink">{{ $client->notes }}</p>
        </x-ui.card>
    @endif

    @include('follow-ups._card', ['parent' => $client, 'records' => $client->followUpRecords, 'staff' => $staff, 'returnTo' => 'parent'])

    @can('update', $client)
        <x-ui.card class="mt-4 p-5">
            <h2 class="text-sm font-semibold">{{ __('ui.status.change') }}</h2>
            <form method="post" action="{{ route($portal.'.clients.status', $client) }}" class="mt-4 grid gap-4 sm:grid-cols-[12rem_1fr_auto] sm:items-end">
                @csrf
                <x-ui.select id="client-status-change" name="status" :label="__('ui.status.label')" :error="$errors->first('status')">
                    @foreach (\App\Enums\RecordStatus::cases() as $option)
                        <option value="{{ $option->value }}" @selected(old('status', $client->status->value) === $option->value)>{{ $option->label() }}</option>
                    @endforeach
                </x-ui.select>
                <label class="flex items-start gap-2 text-sm text-ink">
                    <input type="checkbox" name="confirm_status" value="1" class="mt-1" @checked(old('confirm_status'))>
                    <span>{{ __('ui.status.confirm') }}</span>
                </label>
                <x-ui.button variant="secondary">{{ __('ui.status.change') }}</x-ui.button>
            </form>
            @error('confirm_status')
                <p class="mt-2 text-sm text-red-700">{{ $message }}</p>
            @enderror
        </x-ui.card>
    @endcan

    <div class="mt-8 mb-3 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <h2 class="text-base font-semibold">{{ __('ui.clients.units') }}</h2>
        @can('create', App\Models\IndustryUnit::class)
            @if ($active)
                <x-ui.button :href="route($portal.'.clients.units.create', $client)">{{ __('ui.units.create') }}</x-ui.button>
            @else
                <p class="text-sm text-muted">{{ __('ui.units.client_inactive') }}</p>
            @endif
        @endcan
    </div>

    <form method="get" class="mb-4 grid gap-4 sm:grid-cols-[minmax(0,20rem)_12rem_auto] sm:items-end">
        <x-ui.input id="unit-search" :label="__('ui.header.search')" type="search" name="q" value="{{ $search }}" placeholder="{{ __('ui.units.search_placeholder') }}" />
        <x-ui.select id="unit-status" name="status" :label="__('ui.status.label')">
            <option value="">{{ __('ui.status.all') }}</option>
            @foreach (\App\Enums\RecordStatus::cases() as $option)
                <option value="{{ $option->value }}" @selected($status === $option->value)>{{ $option->label() }}</option>
            @endforeach
        </x-select>
        <x-ui.button variant="secondary">{{ __('ui.clients.filter') }}</x-ui.button>
    </form>

    <x-ui.card>
        @if ($units->isEmpty())
            <x-ui.empty-state :title="__('ui.units.empty')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.units.name') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.units.category') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.units.district') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.clients.enquiries_count') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.clients.work_orders_count') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('ui.table.actions') }}</th>
                </x-slot:head>
                @foreach ($units as $unit)
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3 text-muted">{{ $units->firstItem() + $loop->index }}</td>
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.clients.units.show', [$client, $unit]) }}" class="font-medium text-forest-800 hover:underline">{{ $unit->name }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $unit->categoryLabel() }}</td>
                        <td class="px-4 py-3">{{ $unit->site_district }}</td>
                        <td class="px-4 py-3">{{ $unit->enquiries_count }}</td>
                        <td class="px-4 py-3">{{ $unit->work_orders_count }}</td>
                        <td class="px-4 py-3">
                            <x-ui.badge :tone="$unit->status === \App\Enums\RecordStatus::Active ? 'success' : 'neutral'">{{ $unit->status->label() }}</x-ui.badge>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route($portal.'.clients.units.show', [$client, $unit]) }}" class="text-sm font-medium text-forest-800 hover:underline">{{ __('ui.clients.open_unit') }}</a>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            @if ($units->hasPages())
                <div class="border-t border-line px-4 py-3">{{ $units->links() }}</div>
            @endif
        @endif
    </x-ui.card>

    <h2 class="mt-8 mb-3 text-base font-semibold">{{ __('ui.clients.recent_files') }}</h2>
    <x-ui.card>
        @if ($recentFiles->isEmpty())
            <x-ui.empty-state :title="__('ui.clients.no_recent_files')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.file_id') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.date') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.unit') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.service') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.original_agent') }} / {{ __('ui.enquiries.current_agent') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.assignee') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                </x-slot:head>
                @foreach ($recentFiles as $file)
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.enquiries.show', $file) }}" class="font-mono font-medium text-forest-800 hover:underline">{{ $file->displayIdentifier() }}</a>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $file->enquiry_date?->format('d-m-Y') }}</td>
                        <td class="px-4 py-3">
                            @if ($file->industryUnit)
                                <a href="{{ route($portal.'.clients.units.show', [$client, $file->industryUnit]) }}" class="text-forest-800 hover:underline">{{ $file->industryUnit->name }}</a>
                            @else
                                —
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $file->service?->name ?: '—' }}</td>
                        <td class="px-4 py-3 text-xs">
                            <div>{{ __('ui.enquiries.original_agent') }}: {{ $file->originalAgent?->name ?? __('ui.common.none') }}</div>
                            <div>{{ __('ui.enquiries.current_agent') }}: {{ $file->agent_involved && $file->agent ? $file->agent->name : __('ui.enquiries.direct_client') }}</div>
                        </td>
                        <td class="px-4 py-3">{{ $file->assignee?->name ?: '—' }}</td>
                        <td class="px-4 py-3">
                            <x-ui.badge :tone="$file->status->tone()">{{ $file->status->label() }}</x-ui.badge>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </x-ui.card>

    @if ($recentFileFollowUps->isNotEmpty())
        <h2 class="mt-8 mb-3 text-base font-semibold">{{ __('ui.clients.recent_follow_ups') }}</h2>
        <x-ui.card>
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.follow_ups.scheduled') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.follow_ups.type') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.follow_ups.col_subject') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.follow_ups.assignee') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                </x-slot:head>
                @foreach ($recentFileFollowUps as $fup)
                    <tr>
                        <td class="px-4 py-3 whitespace-nowrap text-muted">{{ $fup->scheduled_at?->format('d-m-Y H:i') }}</td>
                        <td class="px-4 py-3">{{ $fup->type?->label() }}</td>
                        <td class="px-4 py-3">{{ $fup->followable instanceof \App\Models\Enquiry ? $fup->followable->displayIdentifier() : ($fup->followable?->number ?? '—') }}</td>
                        <td class="px-4 py-3">{{ $fup->assignee?->name ?? '—' }}</td>
                        <td class="px-4 py-3"><x-ui.badge :tone="$fup->status->tone()">{{ $fup->status->label() }}</x-ui.badge></td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.card>
    @endif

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
