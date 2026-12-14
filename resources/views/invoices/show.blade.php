@php $portal = auth()->user()->portal->value; @endphp

@extends('layouts.app')

@section('title', $invoice->invoice_number)

@section('content')
    <nav class="mb-3 text-sm text-muted">
        <a href="{{ route($portal.'.invoices.index') }}" class="text-forest-800 hover:underline">{{ __('ui.invoices.title') }}</a>
        <span class="px-1">/</span>
        <span>{{ $invoice->invoice_number }}</span>
    </nav>

    <x-ui.page-header class="!mb-4" :title="$invoice->invoice_number" :description="$invoice->client?->legal_name">
        <x-slot:actions>
            <x-ui.badge :tone="$invoice->status->tone()">{{ $invoice->status->label() }}</x-ui.badge>
            <span class="inline-block rounded px-2.5 py-1 text-xs font-medium {{ $invoice->invoice_type === \App\Enums\InvoiceType::Partial ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700' }}">
                {{ $invoice->invoice_type->label() }}
            </span>
            <x-ui.button variant="secondary" :href="route($portal.'.invoices.pdf', $invoice)" target="_blank">
                {{ __('ui.invoices.download') }}
            </x-ui.button>
            @if ($invoice->receipts->isEmpty() && auth()->user()->hasPermission('invoices.manage'))
                <form method="post" action="{{ route($portal.'.invoices.destroy', $invoice) }}" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))" class="inline">
                    @csrf @method('DELETE')
                    <button class="inline-flex items-center rounded-md border border-red-300 px-3 py-2 text-sm text-red-700 hover:bg-red-50">
                        {{ __('ui.table.delete') }}
                    </button>
                </form>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="grid gap-4 lg:col-span-2">
            <x-ui.card class="p-4">
                <div class="grid gap-3 sm:grid-cols-3 text-sm border-b border-line pb-3">
                    <div>
                        <span class="block text-xs text-muted">{{ __('ui.invoices.client') }}</span>
                        <span class="font-medium text-ink">{{ $invoice->client?->legal_name }}</span>
                    </div>
                    <div>
                        <span class="block text-xs text-muted">{{ __('ui.invoices.work_order') }}</span>
                        <a href="{{ route($portal.'.work-orders.show', $invoice->work_order_id) }}" class="font-medium text-forest-800 hover:underline">
                            {{ $invoice->workOrder?->number }}
                        </a>
                    </div>
                    <div>
                        <span class="block text-xs text-muted">{{ __('ui.invoices.invoice_date') }} / {{ __('ui.invoices.due_date') }}</span>
                        <span class="font-medium">{{ $invoice->invoice_date?->format('d-m-Y') }}</span>
                        @if ($invoice->due_date)
                            <span class="text-muted">· Due {{ $invoice->due_date?->format('d-m-Y') }}</span>
                        @endif
                    </div>
                </div>

                <div class="mt-4">
                    <h3 class="text-sm font-semibold mb-2">{{ __('ui.invoices.lines') }}</h3>
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.table.serial') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.invoices.description') }}</th>
                            <th class="px-4 py-2.5 font-medium text-right">{{ __('ui.invoices.quantity') }}</th>
                            <th class="px-4 py-2.5 font-medium text-right">{{ __('ui.invoices.rate') }}</th>
                            <th class="px-4 py-2.5 font-medium text-right">{{ __('ui.invoices.tax') }}</th>
                            <th class="px-4 py-2.5 font-medium text-right">{{ __('ui.invoices.line_total') }}</th>
                        </x-slot:head>
                        @foreach ($invoice->lines as $line)
                            <tr>
                                <td class="px-4 py-2.5 text-muted">{{ $loop->iteration }}</td>
                                <td class="px-4 py-2.5 font-medium text-ink">{{ $line->description }}</td>
                                <td class="px-4 py-2.5 text-right">{{ $line->quantity }}</td>
                                <td class="px-4 py-2.5 text-right">{{ \App\Support\Money::inr($line->rate) }}</td>
                                <td class="px-4 py-2.5 text-right">{{ \App\Support\Money::inr($line->tax_amount) }}</td>
                                <td class="px-4 py-2.5 text-right font-medium text-ink">{{ \App\Support\Money::inr($line->line_total) }}</td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </div>

                @if ($invoice->notes || $invoice->terms)
                    <div class="mt-4 grid gap-3 sm:grid-cols-2 border-t border-line pt-3 text-xs text-muted">
                        @if ($invoice->notes)
                            <div>
                                <span class="font-semibold block text-ink mb-1">{{ __('ui.invoices.customer_notes') }}</span>
                                <p>{{ $invoice->notes }}</p>
                            </div>
                        @endif
                        @if ($invoice->terms)
                            <div>
                                <span class="font-semibold block text-ink mb-1">{{ __('ui.invoices.terms') }}</span>
                                <p>{{ $invoice->terms }}</p>
                            </div>
                        @endif
                    </div>
                @endif
            </x-ui.card>

            <x-ui.card class="p-4">
                <div class="flex items-center justify-between border-b border-line pb-3 mb-3">
                    <h2 class="text-sm font-semibold">{{ __('ui.invoices.payment_history') }}</h2>
                    <span class="text-xs text-muted">{{ $invoice->receipts->count() }} {{ __('ui.payments.title') }}</span>
                </div>

                @if ($invoice->receipts->isEmpty())
                    <p class="py-4 text-center text-sm text-muted">{{ __('ui.payments.empty') }}</p>
                @else
                    <x-ui.table>
                        <x-slot:head>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.table.serial') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.payments.number') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.payments.receipt_date') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.payments.amount') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.payments.mode') }}</th>
                            <th class="px-4 py-2.5 font-medium">{{ __('ui.payments.reference') }}</th>
                            <th class="px-4 py-2.5 text-right font-medium">{{ __('ui.table.actions') }}</th>
                        </x-slot:head>
                        @foreach ($invoice->receipts as $receipt)
                            <tr>
                                <td class="px-4 py-2.5 text-muted">{{ $loop->iteration }}</td>
                                <td class="px-4 py-2.5 font-mono font-medium">
                                    <a href="{{ route($portal.'.receipts.show', $receipt) }}" class="text-forest-800 hover:underline">{{ $receipt->receipt_number }}</a>
                                </td>
                                <td class="px-4 py-2.5">{{ $receipt->receipt_date?->format('d-m-Y') }}</td>
                                <td class="px-4 py-2.5 font-semibold text-emerald-700">{{ \App\Support\Money::inr($receipt->amount) }}</td>
                                <td class="px-4 py-2.5">{{ $receipt->payment_mode->label() }}</td>
                                <td class="px-4 py-2.5 text-xs text-muted">{{ $receipt->reference_number ?: '—' }}</td>
                                <td class="px-4 py-2.5 text-right">
                                    <a href="{{ route($portal.'.receipts.show', $receipt) }}" class="text-xs font-medium text-forest-800 hover:underline mr-2">{{ __('ui.table.view') }}</a>
                                    @can('delete', $receipt)
                                        <form method="post" action="{{ route($portal.'.receipts.destroy', $receipt) }}" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))" class="inline">
                                            @csrf @method('DELETE')
                                            <button class="text-xs text-red-700 hover:underline">{{ __('ui.table.delete') }}</button>
                                        </form>
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>

        <div class="grid gap-4 auto-rows-max">
            <x-ui.card class="p-4">
                <h2 class="text-sm font-semibold border-b border-line pb-2 mb-3">{{ __('ui.invoices.total') }}</h2>
                <dl class="grid gap-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-muted">{{ __('ui.invoices.subtotal') }}:</dt>
                        <dd class="font-medium text-ink">{{ \App\Support\Money::inr($invoice->subtotal) }}</dd>
                    </div>
                    @if ($invoice->tax_amount > 0)
                        <div class="flex justify-between">
                            <dt class="text-muted">{{ __('ui.invoices.tax') }}:</dt>
                            <dd class="font-medium text-ink">{{ \App\Support\Money::inr($invoice->tax_amount) }}</dd>
                        </div>
                    @endif
                    <div class="flex justify-between border-t border-line pt-2 text-base font-semibold">
                        <dt>{{ __('ui.invoices.total') }}:</dt>
                        <dd class="text-forest-800">{{ \App\Support\Money::inr($invoice->grand_total) }}</dd>
                    </div>
                    <div class="flex justify-between text-emerald-700">
                        <dt>{{ __('ui.invoices.paid') }}:</dt>
                        <dd class="font-semibold">{{ \App\Support\Money::inr($invoice->paid_amount) }}</dd>
                    </div>
                    <div class="flex justify-between border-t border-line pt-2 font-semibold {{ $invoice->balance_due > 0 ? 'text-red-700' : 'text-muted' }}">
                        <dt>{{ __('ui.invoices.balance') }}:</dt>
                        <dd>{{ \App\Support\Money::inr($invoice->balance_due) }}</dd>
                    </div>
                </dl>

                @php
                    $percentPaid = $invoice->grand_total > 0 ? min(100, (int) round(($invoice->paid_amount / $invoice->grand_total) * 100)) : 0;
                @endphp
                <div class="mt-4">
                    <div class="flex justify-between text-xs text-muted mb-1">
                        <span>Payment progress</span>
                        <span>{{ $percentPaid }}%</span>
                    </div>
                    <div class="h-2 w-full rounded-full bg-slate-100 overflow-hidden">
                        <div class="h-full bg-emerald-600 transition-all" style="width: {{ $percentPaid }}%;"></div>
                    </div>
                </div>
            </x-ui.card>

            @if ($invoice->balance_due > 0 && auth()->user()->hasPermission('invoices.manage'))
                <x-ui.card class="p-4">
                    <h2 class="text-sm font-semibold border-b border-line pb-2 mb-3">{{ __('ui.invoices.record_payment') }}</h2>
                    <form method="post" action="{{ route($portal.'.invoices.receipts.store', $invoice) }}" class="grid gap-3 text-sm">
                        @csrf
                        <div>
                            <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.payments.receipt_date') }} *</label>
                            <input type="date" name="receipt_date" value="{{ date('Y-m-d') }}" class="w-full rounded border border-line p-2 text-sm" required>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.payments.amount') }} (₹) *</label>
                            <input type="number" step="0.01" min="0.01" max="{{ $invoice->balance_due }}" name="amount" value="{{ $invoice->balance_due }}" class="w-full rounded border border-line p-2 text-sm font-semibold" required>
                            <p class="text-xs text-muted mt-0.5">Max: {{ \App\Support\Money::inr($invoice->balance_due) }}</p>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.payments.mode') }} *</label>
                            <select name="payment_mode" class="w-full rounded border border-line p-2 text-sm" required>
                                @foreach (\App\Enums\PaymentMode::cases() as $mode)
                                    <option value="{{ $mode->value }}">{{ $mode->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.payments.reference') }}</label>
                            <input type="text" name="reference_number" placeholder="UTR, Cheque No, TXN ID..." class="w-full rounded border border-line p-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.work_orders.notes') }}</label>
                            <input type="text" name="notes" placeholder="Optional payment note" class="w-full rounded border border-line p-2 text-sm">
                        </div>
                        <x-ui.button class="w-full mt-1">{{ __('ui.invoices.record_payment') }}</x-ui.button>
                    </form>
                </x-ui.card>
            @endif
        </div>
    </div>
@endsection
