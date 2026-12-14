@php
    $portal = auth()->user()->portal->value;
    $active = $unit->status === \App\Enums\RecordStatus::Active;
@endphp

@extends('layouts.app')

@section('title', $unit->name)

@section('content')
    <p class="mb-4 text-sm"><a href="{{ route($portal.'.clients.show', $client) }}" class="text-forest-800 hover:underline">{{ $client->legal_name }}</a></p>

    <x-ui.page-header :title="$unit->name" :description="$client->legal_name.' · '.(__('ui.units.workspace'))">
        <x-slot:actions>
            <x-ui.badge :tone="$active ? 'success' : 'neutral'">{{ $unit->status->label() }}</x-ui.badge>
            @can('create', App\Models\Enquiry::class)
                @if ($active && $client->status === \App\Enums\RecordStatus::Active)
                    <x-ui.button :href="route($portal.'.enquiries.create')">{{ __('ui.units.new_enquiry_for_unit') }}</x-ui.button>
                @endif
            @endcan
            @can('update', $unit)
                <x-ui.button variant="secondary" :href="route($portal.'.clients.units.edit', [$client, $unit])">{{ __('ui.units.edit') }}</x-ui.button>
            @endcan
        </x-slot:actions>
    </x-ui.page-header>

    <div class="mb-4">
        <x-ui.alert tone="neutral">{{ __('ui.units.isolation_note') }}</x-ui.alert>
    </div>

    {{-- Unit KPIs --}}
    <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.units.enquiries_tab') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $unitKpis['enquiries'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.clients.active_files') }}</p>
            <p class="mt-1 text-xl font-semibold text-forest-800">{{ $unitKpis['active_files'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.units.work_orders_tab') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $unitKpis['work_orders'] }}</p>
        </div>
        <div class="rounded-lg border border-line bg-white p-3">
            <p class="text-xs text-muted">{{ __('ui.units.documents_tab') }}</p>
            <p class="mt-1 text-xl font-semibold text-ink">{{ $unitKpis['documents'] }}</p>
        </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card>
            <h2 class="border-b border-line px-5 py-3 text-sm font-semibold">{{ __('ui.units.business') }}</h2>
            <dl class="grid gap-4 p-5">
                <x-ui.definition :label="__('ui.units.category')">{{ $unit->categoryLabel() }}</x-ui.definition>
                <x-ui.definition :label="__('ui.units.activity')">{{ $unit->activity }}</x-ui.definition>
                <x-ui.definition :label="__('ui.units.product_name')">{{ $unit->product_name }}</x-ui.definition>
            </dl>
        </x-ui.card>
        <x-ui.card>
            <h2 class="border-b border-line px-5 py-3 text-sm font-semibold">{{ __('ui.units.site') }}</h2>
            <dl class="grid gap-4 p-5 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-ui.definition :label="__('ui.units.site_address')">{{ $unit->site_address_line }}</x-ui.definition>
                </div>
                <x-ui.definition :label="__('ui.units.plot')">{{ $unit->plot_number }}</x-ui.definition>
                <x-ui.definition :label="__('ui.units.landmark')">{{ $unit->site_landmark }}</x-ui.definition>
                <x-ui.definition :label="__('ui.units.village')">{{ $unit->site_village }}</x-ui.definition>
                <x-ui.definition :label="__('ui.units.taluka')">{{ $unit->site_taluka }}</x-ui.definition>
                <x-ui.definition :label="__('ui.units.district')">{{ $unit->site_district }}</x-ui.definition>
                <x-ui.definition :label="__('ui.units.state')">{{ $unit->site_state }}</x-ui.definition>
                <x-ui.definition :label="__('ui.units.pincode')">{{ $unit->site_pincode }}</x-ui.definition>
            </dl>
        </x-ui.card>
    </div>

    <x-ui.card class="mt-4">
        <h2 class="border-b border-line px-5 py-3 text-sm font-semibold">{{ __('ui.units.site_contact') }}</h2>
        <dl class="grid gap-4 p-5 sm:grid-cols-3">
            <x-ui.definition :label="__('ui.units.contact_name')">{{ $unit->site_contact_name }}</x-ui.definition>
            <x-ui.definition :label="__('ui.units.contact_phone')">{{ $unit->site_contact_phone }}</x-ui.definition>
            <x-ui.definition :label="__('ui.units.owner_name')">{{ $unit->owner_name }}</x-ui.definition>
        </dl>
    </x-ui.card>

    @if ($unit->notes)
        <x-ui.card class="mt-4 p-5">
            <h2 class="text-sm font-semibold">{{ __('ui.clients.notes') }}</h2>
            <p class="mt-2 whitespace-pre-line text-sm">{{ $unit->notes }}</p>
        </x-ui.card>
    @endif

    {{-- Unit-Isolated Workspace Tabs --}}
    <div x-data="{ unitTab: 'enquiries' }" class="mt-8">
        <div class="mb-4 overflow-x-auto border-b border-line">
            <nav class="flex min-w-max gap-1">
                @foreach ([
                    'enquiries' => __('ui.units.enquiries_tab'),
                    'work_orders' => __('ui.units.work_orders_tab'),
                    'documents' => __('ui.units.documents_tab'),
                    'fees' => __('ui.units.fees_tab'),
                    'follow_ups' => __('ui.units.follow_ups_tab'),
                ] as $tabKey => $tabLabel)
                    <button
                        type="button"
                        x-on:click="unitTab = '{{ $tabKey }}'"
                        :class="unitTab === '{{ $tabKey }}'
                            ? 'border-b-2 border-forest-700 text-forest-900 bg-forest-50/70'
                            : 'border-b-2 border-transparent text-muted hover:text-ink hover:bg-canvas'"
                        class="px-3.5 py-2.5 text-sm font-medium transition-colors"
                    >
                        {{ $tabLabel }}
                    </button>
                @endforeach
            </nav>
        </div>

        <div x-show="unitTab === 'enquiries'">
            <x-ui.card>
                @if ($enquiries->isEmpty())
                    <x-ui.empty-state :title="__('ui.enquiries.empty')" />
                @else
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.file_id') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.date') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.service') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.original_agent') }} / {{ __('ui.enquiries.current_agent') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.assignee') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                        </x-slot:head>
                        @foreach ($enquiries as $enquiry)
                            <tr class="hover:bg-forest-50">
                                <td class="px-4 py-3">
                                    <a href="{{ route($portal.'.enquiries.show', $enquiry) }}" class="font-mono font-medium text-forest-800 hover:underline">{{ $enquiry->displayIdentifier() }}</a>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ $enquiry->enquiry_date?->format('d-m-Y') }}</td>
                                <td class="px-4 py-3">{{ $enquiry->service?->name ?: '—' }}</td>
                                <td class="px-4 py-3 text-xs">
                                    <div>{{ __('ui.enquiries.original_agent') }}: {{ $enquiry->originalAgent?->name ?? __('ui.common.none') }}</div>
                                    <div>{{ __('ui.enquiries.current_agent') }}: {{ $enquiry->agent_involved && $enquiry->agent ? $enquiry->agent->name : __('ui.enquiries.direct_client') }}</div>
                                </td>
                                <td class="px-4 py-3">{{ $enquiry->assignee?->name ?: '—' }}</td>
                                <td class="px-4 py-3"><x-ui.badge :tone="$enquiry->status->tone()">{{ $enquiry->status->label() }}</x-ui.badge></td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>

        <div x-show="unitTab === 'work_orders'" x-cloak>
            <x-ui.card>
                @if ($workOrders->isEmpty())
                    <x-ui.empty-state :title="__('ui.units.no_work_orders')" />
                @else
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-3 font-medium">{{ __('ui.work_orders.number') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.service') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.assignee') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.enquiries.application_status') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                        </x-slot:head>
                        @foreach ($workOrders as $wo)
                            @php($stage = $wo->currentStage())
                            <tr class="hover:bg-forest-50">
                                <td class="px-4 py-3">
                                    <a href="{{ route($portal.'.work-orders.show', $wo) }}" class="font-medium text-forest-800 hover:underline">{{ $wo->number }}</a>
                                </td>
                                <td class="px-4 py-3">{{ $wo->service?->name ?? '—' }}</td>
                                <td class="px-4 py-3">{{ $wo->assignee?->name ?? '—' }}</td>
                                <td class="px-4 py-3 text-muted">{{ $stage?->name ?? '—' }}</td>
                                <td class="px-4 py-3"><x-ui.badge :tone="$wo->status->tone()">{{ $wo->status->label() }}</x-ui.badge></td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>

        <div x-show="unitTab === 'documents'" x-cloak>
            <x-ui.card>
                @if ($documents->isEmpty())
                    <x-ui.empty-state :title="__('ui.units.no_documents')" />
                @else
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-3 font-medium">{{ __('ui.work_orders.number') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('filing.document') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.table.actions') }}</th>
                        </x-slot:head>
                        @foreach ($documents as $entry)
                            @php($doc = $entry['document'])
                            @php($wo = $entry['workOrder'])
                            @php($collection = $doc->collection)
                            <tr>
                                <td class="px-4 py-3">
                                    <a href="{{ route($portal.'.work-orders.show', $wo) }}" class="font-medium text-forest-800 hover:underline">{{ $wo->number }}</a>
                                </td>
                                <td class="px-4 py-3">{{ $doc->document_name }}</td>
                                <td class="px-4 py-3">
                                    <x-ui.badge :tone="$collection ? $collection->status->tone() : 'neutral'">
                                        {{ $collection ? $collection->status->label() : __('filing.pending') }}
                                    </x-ui.badge>
                                </td>
                                <td class="px-4 py-3">
                                    @if ($collection?->currentVersion && auth()->user()->hasPermission('documents.view'))
                                        <a href="{{ route($portal.'.documents.download', ['version' => $collection->currentVersion, 'client_id' => $client->id, 'collection_id' => $collection->id]) }}" class="text-sm font-medium text-forest-800 hover:underline">{{ __('filing.download') }}</a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>

        <div x-show="unitTab === 'fees'" x-cloak class="grid gap-4">
            <x-ui.card>
                <div class="border-b border-line px-4 py-3">
                    <h3 class="text-sm font-semibold text-ink">{{ __('ui.invoices.title') }}</h3>
                </div>
                @if ($invoices->isEmpty())
                    <p class="p-4 text-sm text-muted">{{ __('ui.units.no_invoices') }}</p>
                @else
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-3 font-medium">{{ __('ui.invoices.number') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.invoices.total') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.invoices.paid') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                        </x-slot:head>
                        @foreach ($invoices as $invoice)
                            <tr>
                                <td class="px-4 py-3">
                                    <a href="{{ route($portal.'.invoices.show', $invoice) }}" class="font-medium text-forest-800 hover:underline">{{ $invoice->invoice_number }}</a>
                                </td>
                                <td class="px-4 py-3">{{ \App\Support\Money::inr((string) $invoice->grand_total) }}</td>
                                <td class="px-4 py-3">{{ \App\Support\Money::inr(number_format((float) $invoice->receipts->sum('amount_received'), 2, '.', '')) }}</td>
                                <td class="px-4 py-3"><x-ui.badge :tone="$invoice->status->tone()">{{ $invoice->status->label() }}</x-ui.badge></td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>

        <div x-show="unitTab === 'follow_ups'" x-cloak>
            <x-ui.card>
                @if ($followUps->isEmpty())
                    <x-ui.empty-state :title="__('ui.follow_ups.empty')" />
                @else
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-3 font-medium">{{ __('ui.follow_ups.scheduled') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.follow_ups.type') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.follow_ups.col_subject') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.follow_ups.assignee') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                        </x-slot:head>
                        @foreach ($followUps as $fup)
                            <tr>
                                <td class="px-4 py-3 whitespace-nowrap text-muted">{{ $fup->scheduled_at?->format('d-m-Y H:i') }}</td>
                                <td class="px-4 py-3">{{ $fup->type?->label() }}</td>
                                <td class="px-4 py-3">{{ $fup->followable instanceof \App\Models\Enquiry ? $fup->followable->displayIdentifier() : ($fup->followable?->number ?? '—') }}</td>
                                <td class="px-4 py-3">{{ $fup->assignee?->name ?? '—' }}</td>
                                <td class="px-4 py-3"><x-ui.badge :tone="$fup->status->tone()">{{ $fup->status->label() }}</x-ui.badge></td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>
    </div>

    @can('update', $unit)
        <x-ui.card class="mt-6 p-5">
            <h2 class="text-sm font-semibold">{{ __('ui.status.change') }}</h2>
            <form method="post" action="{{ route($portal.'.clients.units.status', [$client, $unit]) }}" class="mt-4 grid gap-4 sm:grid-cols-[12rem_1fr_auto] sm:items-end">
                @csrf
                <x-ui.select id="unit-status-change" name="status" :label="__('ui.status.label')" :error="$errors->first('status')">
                    @foreach (\App\Enums\RecordStatus::cases() as $option)
                        <option value="{{ $option->value }}" @selected(old('status', $unit->status->value) === $option->value)>{{ $option->label() }}</option>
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
@endsection
