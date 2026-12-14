@php
    $portal = auth()->user()->portal->value;
    $company = config('company', [
        'legal_name' => 'Paryavaran Mitra',
        'address' => 'Plot No. 12, Industrial Area, Solapur, Maharashtra - 413006',
        'phone' => '+91 98765 43210',
        'email' => 'contact@paryavaranmitra.org',
    ]);
@endphp

@extends('layouts.app')

@section('title', __('ui.payments.receipt_voucher') . ' ' . $receipt->receipt_number)

@section('content')
    <div class="mx-auto max-w-4xl space-y-6">
        <div class="flex items-center justify-between no-print">
            <x-ui.button variant="secondary" :href="route($portal.'.invoices.show', $receipt->invoice_id)">
                &larr; {{ __('ui.payments.back_to_invoice') }}
            </x-ui.button>
            <div class="flex items-center gap-2">
                <x-ui.button onclick="window.print()">{{ __('ui.invoices.print') }}</x-ui.button>
                @can('delete', $receipt)
                    <form method="post" action="{{ route($portal.'.receipts.destroy', $receipt) }}" onsubmit="return confirm(@js(__('ui.table.confirm_delete')))">
                        @csrf
                        @method('delete')
                        <x-ui.button variant="danger" type="submit">{{ __('ui.actions.delete') }}</x-ui.button>
                    </form>
                @endcan
            </div>
        </div>

        <x-ui.card class="p-8 print:p-0 print:border-none print:shadow-none bg-white">
            <div class="border-b-2 border-forest-800 pb-4 mb-6 flex justify-between items-start">
                <div>
                    <h1 class="text-2xl font-bold text-forest-800">{{ $company['legal_name'] ?? 'Paryavaran Mitra' }}</h1>
                    @if (! empty($company['address']))
                        <p class="text-xs text-muted">{{ $company['address'] }}</p>
                    @endif
                    @if (! empty($company['phone']) || ! empty($company['email']))
                        <p class="text-xs text-muted">{{ collect([$company['phone'] ?? null, $company['email'] ?? null])->filter()->implode(' · ') }}</p>
                    @endif
                    @if (! empty($company['gstin']))
                        <p class="text-xs text-muted font-medium">GSTIN: {{ $company['gstin'] }}</p>
                    @endif
                </div>
                <div class="text-right">
                    <span class="inline-block rounded bg-forest-100 px-3 py-1 text-xs font-bold uppercase tracking-wider text-forest-900 mb-1">
                        {{ __('ui.payments.receipt_voucher') }}
                    </span>
                    <div class="font-mono text-xl font-bold text-forest-900">{{ $receipt->receipt_number }}</div>
                    <div class="text-xs text-muted mt-1">{{ __('ui.payments.date') }}: {{ $receipt->receipt_date?->format('d-m-Y') }}</div>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-6 mb-6 text-sm">
                <div class="rounded-lg border border-mist-200 bg-sand-50 p-4">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-muted mb-2">{{ __('ui.payments.received_from') }}</h3>
                    <div class="font-bold text-base text-forest-950">{{ $receipt->client?->legal_name }}</div>
                    @if ($receipt->client?->address_line)
                        <div class="text-xs text-muted mt-1">{{ $receipt->client->address_line }}</div>
                    @endif
                    <div class="text-xs text-muted">
                        {{ collect([$receipt->client?->city, $receipt->client?->district, $receipt->client?->state, $receipt->client?->pincode])->filter()->implode(', ') }}
                    </div>
                    @if ($receipt->client?->gstin)
                        <div class="text-xs text-muted mt-1">GSTIN: {{ $receipt->client->gstin }}</div>
                    @endif
                </div>

                <div class="rounded-lg border border-mist-200 bg-sand-50 p-4">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-muted mb-2">{{ __('ui.payments.payment_details') }}</h3>
                    <table class="w-full text-xs">
                        <tr>
                            <td class="py-1 text-muted">{{ __('ui.invoices.number') }}:</td>
                            <td class="py-1 font-mono font-medium text-right">
                                <a href="{{ route($portal.'.invoices.show', $receipt->invoice_id) }}" class="text-forest-800 hover:underline">{{ $receipt->invoice?->invoice_number }}</a>
                            </td>
                        </tr>
                        <tr>
                            <td class="py-1 text-muted">{{ __('ui.invoices.work_order') }}:</td>
                            <td class="py-1 font-medium text-right">
                                <a href="{{ route($portal.'.work-orders.show', $receipt->work_order_id) }}" class="text-forest-800 hover:underline">{{ $receipt->workOrder?->number }}</a>
                            </td>
                        </tr>
                        <tr>
                            <td class="py-1 text-muted">{{ __('ui.payments.mode') }}:</td>
                            <td class="py-1 font-medium text-right">{{ $receipt->payment_mode->label() }}</td>
                        </tr>
                        @if ($receipt->reference_number)
                            <tr>
                                <td class="py-1 text-muted">{{ __('ui.payments.reference_number') }}:</td>
                                <td class="py-1 font-mono font-medium text-right">{{ $receipt->reference_number }}</td>
                            </tr>
                        @endif
                    </table>
                </div>
            </div>

            <div class="mb-6 rounded-lg border-2 border-forest-700 bg-forest-50 p-5 text-center">
                <div class="text-xs font-medium uppercase tracking-wider text-forest-800 mb-1">{{ __('ui.payments.amount_received') }}</div>
                <div class="text-3xl font-extrabold text-forest-900">{{ \App\Support\Money::inr($receipt->amount) }}</div>
            </div>

            <div class="mb-6 rounded-lg border border-mist-200 p-4 text-xs">
                <h4 class="font-semibold text-muted uppercase tracking-wider mb-2">{{ __('ui.payments.invoice_summary') }}</h4>
                <div class="grid grid-cols-3 gap-4 text-center">
                    <div class="p-2 bg-mist-50 rounded">
                        <div class="text-muted">{{ __('ui.invoices.total') }}</div>
                        <div class="text-sm font-bold text-forest-950 mt-1">{{ \App\Support\Money::inr($receipt->invoice?->grand_total ?? 0) }}</div>
                    </div>
                    <div class="p-2 bg-emerald-50 rounded">
                        <div class="text-emerald-800">{{ __('ui.invoices.paid') }}</div>
                        <div class="text-sm font-bold text-emerald-900 mt-1">{{ \App\Support\Money::inr($receipt->invoice?->paid_amount ?? 0) }}</div>
                    </div>
                    <div class="p-2 bg-amber-50 rounded">
                        <div class="text-amber-800">{{ __('ui.invoices.balance') }}</div>
                        <div class="text-sm font-bold text-amber-900 mt-1">{{ \App\Support\Money::inr($receipt->invoice?->balance_due ?? 0) }}</div>
                    </div>
                </div>
            </div>

            @if ($receipt->notes)
                <div class="mb-6 text-xs text-muted bg-sand-50 p-3 rounded border border-mist-200">
                    <span class="font-semibold">{{ __('ui.payments.notes') }}:</span> {{ $receipt->notes }}
                </div>
            @endif

            <div class="pt-8 border-t border-mist-200 flex justify-between items-end text-xs text-muted">
                <div>
                    <div><strong>{{ __('ui.payments.received_by') }}:</strong> {{ $receipt->receiver?->name ?? 'System' }}</div>
                    <div><strong>{{ __('ui.payments.recorded_on') }}:</strong> {{ $receipt->created_at?->format('d-m-Y H:i') }}</div>
                </div>
                <div class="text-center">
                    <div class="w-48 border-b border-mist-400 mb-2"></div>
                    <div>{{ __('ui.payments.authorized_signatory') }}</div>
                </div>
            </div>
        </x-ui.card>
    </div>
@endsection
