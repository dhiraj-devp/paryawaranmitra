@php $portal = auth()->user()->portal->value; @endphp

@extends('layouts.app')

@section('title', __('ui.payments.title'))

@section('content')
    <x-ui.page-header :title="__('ui.payments.title')" :description="__('ui.payments.intro')">
        <x-slot:actions>
            <x-ui.button variant="secondary" :href="route($portal.'.invoices.index')">{{ __('ui.invoices.title') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <form method="get" class="mb-4 grid gap-4 sm:grid-cols-[minmax(0,20rem)_14rem_auto] sm:items-end">
        <x-ui.input id="receipt-search" :label="__('ui.header.search')" type="search" name="q" value="{{ $search }}" placeholder="{{ __('ui.payments.search_placeholder') }}" />
        <x-ui.select id="receipt-mode" name="mode" :label="__('ui.payments.mode')">
            <option value="">{{ __('ui.status.all') }}</option>
            @foreach (\App\Enums\PaymentMode::cases() as $option)
                <option value="{{ $option->value }}" @selected($selectedMode === $option->value)>{{ $option->label() }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.button variant="secondary">{{ __('ui.payments.filter') }}</x-ui.button>
    </form>

    <x-ui.card class="w-full">
        @if ($receipts->isEmpty())
            <x-ui.empty-state :title="__('ui.payments.empty')" />
        @else
            <x-ui.table>
                <x-slot:head>
                    <th class="px-4 py-3 font-medium">{{ __('ui.table.serial') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.payments.receipt_number') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.payments.date') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.number') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.client') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.invoices.work_order') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.payments.amount') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.payments.mode') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.payments.reference_number') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('ui.payments.received_by') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('ui.table.actions') }}</th>
                </x-slot:head>
                @foreach ($receipts as $receipt)
                    <tr class="hover:bg-forest-50">
                        <td class="px-4 py-3 text-muted">{{ $receipts->firstItem() + $loop->index }}</td>
                        <td class="px-4 py-3 font-mono font-medium">
                            <a href="{{ route($portal.'.receipts.show', $receipt) }}" class="text-forest-800 hover:underline">{{ $receipt->receipt_number }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $receipt->receipt_date?->format('d-m-Y') }}</td>
                        <td class="px-4 py-3 font-mono">
                            <a href="{{ route($portal.'.invoices.show', $receipt->invoice_id) }}" class="text-forest-800 hover:underline">{{ $receipt->invoice?->invoice_number }}</a>
                        </td>
                        <td class="px-4 py-3">{{ $receipt->client?->legal_name }}</td>
                        <td class="px-4 py-3">
                            <a href="{{ route($portal.'.work-orders.show', $receipt->work_order_id) }}" class="text-forest-800 hover:underline">{{ $receipt->workOrder?->number }}</a>
                        </td>
                        <td class="px-4 py-3 font-medium text-forest-800">{{ \App\Support\Money::inr($receipt->amount) }}</td>
                        <td class="px-4 py-3">
                            <span class="inline-block rounded px-2 py-0.5 text-xs font-medium bg-forest-100 text-forest-800">
                                {{ $receipt->payment_mode->label() }}
                            </span>
                        </td>
                        <td class="px-4 py-3 font-mono text-xs">{{ $receipt->reference_number ?? '—' }}</td>
                        <td class="px-4 py-3 text-sm text-muted">{{ $receipt->receiver?->name ?? '—' }}</td>
                        <td class="px-4 py-3 text-right">
                            <div class="flex items-center justify-end gap-2">
                                <x-ui.button size="sm" variant="ghost" :href="route($portal.'.receipts.show', $receipt)">{{ __('ui.actions.view') }}</x-ui.button>
                                @can('delete', $receipt)
                                    <form method="post" action="{{ route($portal.'.receipts.destroy', $receipt) }}" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))">
                                        @csrf
                                        @method('delete')
                                        <x-ui.button size="sm" variant="danger" type="submit">{{ __('ui.actions.delete') }}</x-ui.button>
                                    </form>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="p-4 border-t border-mist-200">
                {{ $receipts->links() }}
            </div>
        @endif
    </x-ui.card>
@endsection
