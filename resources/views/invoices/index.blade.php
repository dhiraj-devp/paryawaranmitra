@php $portal = auth()->user()->portal->value; @endphp

@extends('layouts.app')

@section('title', __('ui.invoices.title'))

@section('content')
    <x-ui.page-header :title="__('ui.invoices.title')" :description="__('ui.invoices.intro')">
        <x-slot:actions>
            @can('create', \App\Models\Invoice::class)
                <x-ui.button :href="route($portal.'.invoices.create')">{{ __('ui.invoices.create') }}</x-ui.button>
            @endcan
        </x-slot:actions>
    </x-ui.page-header>

    <form method="get" class="mb-4 grid gap-4 sm:grid-cols-[minmax(0,20rem)_14rem_auto] sm:items-end">
        <x-ui.input id="invoice-search" :label="__('ui.header.search')" type="search" name="q" value="{{ $search }}" placeholder="{{ __('ui.invoices.search_placeholder') }}" />
        <x-ui.select id="invoice-status" name="status" :label="__('ui.status.label')">
            <option value="">{{ __('ui.status.all') }}</option>
            @foreach (\App\Enums\InvoiceStatus::cases() as $option)
                <option value="{{ $option->value }}" @selected($selectedStatus === $option->value)>{{ $option->label() }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.button variant="secondary">{{ __('ui.invoices.filter') }}</x-ui.button>
    </form>

    <x-ui.card class="w-full">
        @if ($invoices->isEmpty())
            <x-ui.empty-state :title="__('ui.invoices.empty')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.number') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.client') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.work_order') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.type') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.total') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.paid') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.balance') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.status.label') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.invoice_date') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('ui.table.actions') }}</th>
                </x-slot:head>
                @foreach ($invoices as $invoice)
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3 text-muted">{{ $invoices->firstItem() + $loop->index }}</td>
                        <td class="px-4 py-3 font-mono font-medium">
                            <a href="{{ route($portal.'.invoices.show', $invoice) }}" class="text-forest-800 hover:underline">{{ $invoice->invoice_number }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $invoice->client?->legal_name }}</td>
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.work-orders.show', $invoice->work_order_id) }}" class="text-forest-800 hover:underline">{{ $invoice->workOrder?->number }}</a>
                        </td>
                        <td class="px-4 py-3">
                            <span class="inline-block rounded px-2 py-0.5 text-xs font-medium {{ $invoice->invoice_type === \App\Enums\InvoiceType::Partial ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700' }}">
                                {{ $invoice->invoice_type->label() }}
                            </span>
                        </td>
                        <td class="px-4 py-3 font-medium">{{ \App\Support\Money::inr($invoice->grand_total) }}</td>
                        <td class="px-4 py-3 text-emerald-700">{{ \App\Support\Money::inr($invoice->paid_amount) }}</td>
                        <td class="px-4 py-3 font-medium {{ $invoice->balance_due > 0 ? 'text-red-700' : 'text-muted' }}">{{ \App\Support\Money::inr($invoice->balance_due) }}</td>
                        <td class="px-4 py-3">
                            <x-ui.badge :tone="$invoice->status->tone()">{{ $invoice->status->label() }}</x-ui.badge>
                        </td>
                        <td class="px-4 py-3 text-muted">{{ $invoice->invoice_date?->format('d-m-Y') }}</td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route($portal.'.invoices.show', $invoice) }}" class="text-xs font-medium text-forest-800 hover:underline mr-2">{{ __('ui.table.view') }}</a>
                            <a href="{{ route($portal.'.invoices.pdf', $invoice) }}" target="_blank" class="text-xs font-medium text-muted hover:text-ink">{{ __('ui.invoices.download') }}</a>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="border-t border-line px-4 py-3">{{ $invoices->links() }}</div>
        @endif
    </x-ui.card>
@endsection
