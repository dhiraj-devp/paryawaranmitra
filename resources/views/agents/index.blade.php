@php $portal = auth()->user()->portal->value; @endphp

@extends('layouts.app')

@section('title', __('filing.agents'))

@section('content')
    <x-ui.page-header :title="__('filing.agents')" :description="__('filing.agents_intro')">
        @can('create', App\Models\Agent::class)
            <x-slot:actions>
                <x-ui.button :href="route($portal.'.agents.create')">{{ __('filing.agent_new') }}</x-ui.button>
            </x-slot:actions>
        @endcan
    </x-ui.page-header>

    <form method="get" class="mb-4 grid gap-4 sm:grid-cols-[minmax(0,22rem)_12rem_auto] sm:items-end">
        <x-ui.input id="agent-search" :label="__('ui.header.search')" type="search" name="q" value="{{ $search }}" placeholder="{{ __('filing.agent_search_placeholder') }}" />
        <x-ui.select id="agent-status" name="status" :label="__('ui.status.label')">
            <option value="">{{ __('ui.status.all') }}</option>
            @foreach (\App\Enums\RecordStatus::cases() as $option)
                <option value="{{ $option->value }}" @selected($status === $option->value)>{{ $option->label() }}</option>
            @endforeach
        </x-ui.select>
        <div class="flex items-center gap-2">
            <x-ui.button variant="secondary">{{ __('ui.clients.filter') }}</x-ui.button>
            @if ($search !== '' || $status !== '')
                <a href="{{ route($portal.'.agents.index') }}" class="text-sm text-muted hover:underline">{{ __('ui.clients.cancel') }}</a>
            @endif
        </div>
    </form>

    <x-ui.card class="w-full">
        @if ($agents->isEmpty())
            <x-ui.empty-state :title="__('filing.agents_empty')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('filing.agent_name') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('filing.agent_contact') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('filing.agent_mobile') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('filing.agent_alternate_mobile') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('filing.agent_email') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('filing.agent_address') }}</th>
                    <th class="px-4 py-3 text-center font-medium">{{ __('filing.agent_total_files') }}</th>
                    <th class="px-4 py-3 text-center font-medium">{{ __('filing.agent_active_files') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('ui.table.actions') }}</th>
                </x-slot:head>
                @foreach ($agents as $agent)
                    @php
                        $isActive = $agent->status === \App\Enums\RecordStatus::Active;
                    @endphp
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3 text-muted">{{ $agents->firstItem() + $loop->index }}</td>
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.agents.show', $agent) }}" class="font-medium text-forest-800 hover:underline">{{ $agent->name }}</a>
                            @if ($agent->clients_count > 0)
                                <p class="text-xs text-muted">{{ $agent->clients_count }} {{ __('ui.nav.items.clients') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $agent->contact_name ?: '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ $agent->mobile ?: '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ $agent->alternate_mobile ?: '—' }}</td>
                        <td class="px-4 py-3">{{ $agent->email ?: '—' }}</td>
                        <td class="max-w-[12rem] truncate px-4 py-3" title="{{ $agent->office_address }}">{{ $agent->office_address ?: '—' }}</td>
                        <td class="px-4 py-3 text-center font-medium">{{ $agent->enquiries_count }}</td>
                        <td class="px-4 py-3 text-center font-medium">{{ $agent->active_enquiries_count }}</td>
                        <td class="px-4 py-3">
                            <x-ui.badge :tone="$isActive ? 'success' : 'neutral'">{{ $agent->status->label() }}</x-ui.badge>
                        </td>
                        <td class="px-4 py-3">
                            <x-ui.row-actions :view="route($portal.'.agents.show', $agent)" :edit="auth()->user()->can('update', $agent) ? route($portal.'.agents.edit', $agent) : null">
                                @can('update', $agent)
                                    <form method="post" action="{{ route($portal.'.agents.status', $agent) }}" class="inline">
                                        @csrf
                                        <input type="hidden" name="status" value="{{ $isActive ? \App\Enums\RecordStatus::Inactive->value : \App\Enums\RecordStatus::Active->value }}">
                                        <input type="hidden" name="confirm_status" value="1">
                                        <button
                                            type="submit"
                                            title="{{ $isActive ? __('ui.status.inactive') : __('ui.status.active') }}"
                                            aria-label="{{ $isActive ? __('ui.status.inactive') : __('ui.status.active') }}"
                                            class="inline-flex h-8 w-8 items-center justify-center rounded-md text-muted hover:bg-forest-50 hover:text-forest-800 focus:outline-none focus:ring-2 focus:ring-forest-700"
                                        >
                                            <x-ui.icon name="refresh" class="h-4 w-4" />
                                        </button>
                                    </form>
                                @endcan
                                @can('delete', $agent)
                                    <form method="post" action="{{ route($portal.'.agents.destroy', $agent) }}" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))" class="inline">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" title="{{ __('ui.table.delete') }}" aria-label="{{ __('ui.table.delete') }}" class="inline-flex h-8 w-8 items-center justify-center rounded-md text-red-700 hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-700">
                                            <x-ui.icon name="trash" class="h-4 w-4" />
                                        </button>
                                    </form>
                                @endcan
                            </x-ui.row-actions>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            @if ($agents->hasPages())
                <div class="border-t border-line px-4 py-3">{{ $agents->links() }}</div>
            @endif
        @endif
    </x-ui.card>
@endsection
