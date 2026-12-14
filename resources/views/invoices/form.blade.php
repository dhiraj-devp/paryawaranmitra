@php $portal = auth()->user()->portal->value; @endphp

@extends('layouts.app')

@section('title', __('ui.invoices.create'))

@section('content')
    <nav class="mb-3 text-sm text-muted">
        <a href="{{ route($portal.'.invoices.index') }}" class="text-forest-800 hover:underline">{{ __('ui.invoices.title') }}</a>
        <span class="px-1">/</span>
        <span>{{ __('ui.invoices.create') }}</span>
    </nav>

    <x-ui.page-header :title="__('ui.invoices.create')" />

    <x-ui.card class="p-5" x-data="{
        invoiceType: '{{ old('invoice_type', 'full') }}',
        partialPercentage: {{ old('partial_percentage', 50) }},
        rows: {{ json_encode(!empty($prefilledLines) ? $prefilledLines : [['description' => '', 'quantity' => 1, 'rate' => 0, 'tax_amount' => 0, 'line_total' => 0]]) }},
        addRow() {
            this.rows.push({ description: '', quantity: 1, rate: 0, tax_amount: 0, line_total: 0 });
        },
        removeRow(index) {
            if (this.rows.length > 1) {
                this.rows.splice(index, 1);
            }
        },
        get multiplier() {
            return (this.invoiceType === 'partial' && this.partialPercentage > 0 && this.partialPercentage <= 100)
                ? (this.partialPercentage / 100)
                : 1;
        },
        rowTotal(row) {
            const qty = parseFloat(row.quantity) || 0;
            const rate = parseFloat(row.rate) || 0;
            const tax = parseFloat(row.tax_amount) || 0;
            return ((qty * rate * this.multiplier) + (tax * this.multiplier)).toFixed(2);
        },
        get grandTotal() {
            let total = 0;
            for (const r of this.rows) {
                total += parseFloat(this.rowTotal(r)) || 0;
            }
            return total.toFixed(2);
        }
    }">
        <form method="post" action="{{ route($portal.'.invoices.store') }}" class="grid gap-4">
            @csrf

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.invoices.work_order') }} *</label>
                    @if ($workOrder)
                        <input type="hidden" name="work_order_id" value="{{ $workOrder->id }}">
                        <div class="rounded-md border border-line bg-canvas p-2.5 text-sm font-medium">
                            {{ $workOrder->number }} · {{ $workOrder->client?->legal_name }} ({{ $workOrder->service?->name }})
                        </div>
                    @else
                        <select name="work_order_id" class="w-full rounded-md border border-line p-2 text-sm" required>
                            <option value="">-- {{ __('ui.invoices.choose_work_order') }} --</option>
                            @foreach ($workOrders as $wo)
                                <option value="{{ $wo->id }}" @selected((string) old('work_order_id') === (string) $wo->id)>
                                    {{ $wo->number }} · {{ $wo->client?->legal_name }}
                                </option>
                            @endforeach
                        </select>
                    @endif
                </div>

                <div>
                    <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.invoices.invoice_date') }} *</label>
                    <input type="date" name="invoice_date" value="{{ old('invoice_date', date('Y-m-d')) }}" class="w-full rounded-md border border-line p-2 text-sm" required>
                </div>

                <div>
                    <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.invoices.due_date') }}</label>
                    <input type="date" name="due_date" value="{{ old('due_date', date('Y-m-d', strtotime('+30 days'))) }}" class="w-full rounded-md border border-line p-2 text-sm">
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 border-t border-line pt-4">
                <div>
                    <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.invoices.type') }} *</label>
                    <select name="invoice_type" x-model="invoiceType" class="w-full rounded-md border border-line p-2 text-sm">
                        <option value="full">{{ __('ui.invoices.full') }}</option>
                        <option value="partial">{{ __('ui.invoices.partial') }}</option>
                    </select>
                </div>

                <div x-show="invoiceType === 'partial'" x-cloak>
                    <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.invoices.percentage') }} (1% - 99%)</label>
                    <div class="flex items-center gap-2">
                        <input type="number" name="partial_percentage" x-model.number="partialPercentage" min="1" max="99" step="1" class="w-32 rounded-md border border-line p-2 text-sm">
                        <span class="text-sm font-semibold">%</span>
                        <div class="flex gap-1 ml-3">
                            <button type="button" @click="partialPercentage = 25" class="px-2 py-1 text-xs rounded border border-line hover:bg-forest-50">25%</button>
                            <button type="button" @click="partialPercentage = 50" class="px-2 py-1 text-xs rounded border border-line hover:bg-forest-50">50%</button>
                            <button type="button" @click="partialPercentage = 75" class="px-2 py-1 text-xs rounded border border-line hover:bg-forest-50">75%</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="border-t border-line pt-4">
                <div class="flex items-center justify-between mb-2">
                    <h3 class="text-sm font-semibold">{{ __('ui.invoices.lines') }}</h3>
                    <button type="button" @click="addRow()" class="text-xs text-forest-800 font-medium hover:underline">+ {{ __('ui.table.add_row', ['default' => 'Add line']) }}</button>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-canvas text-xs font-medium text-muted">
                            <tr>
                                <th class="p-2" style="width: 40px;">#</th>
                                <th class="p-2">{{ __('ui.invoices.description') }}</th>
                                <th class="p-2" style="width: 100px;">{{ __('ui.invoices.quantity') }}</th>
                                <th class="p-2" style="width: 140px;">{{ __('ui.invoices.rate') }}</th>
                                <th class="p-2" style="width: 120px;">{{ __('ui.invoices.tax') }}</th>
                                <th class="p-2 text-right" style="width: 140px;">{{ __('ui.invoices.line_total') }}</th>
                                <th class="p-2" style="width: 40px;"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <template x-for="(row, index) in rows" :key="index">
                                <tr>
                                    <td class="p-2 text-muted" x-text="index + 1"></td>
                                    <td class="p-2">
                                        <input type="text" :name="'lines[' + index + '][description]'" x-model="row.description" class="w-full rounded border border-line p-1.5 text-sm" placeholder="{{ __('ui.invoices.description') }}" required>
                                    </td>
                                    <td class="p-2">
                                        <input type="number" step="0.01" min="0.01" :name="'lines[' + index + '][quantity]'" x-model="row.quantity" class="w-full rounded border border-line p-1.5 text-sm" required>
                                    </td>
                                    <td class="p-2">
                                        <input type="number" step="0.01" min="0" :name="'lines[' + index + '][rate]'" x-model="row.rate" class="w-full rounded border border-line p-1.5 text-sm" required>
                                    </td>
                                    <td class="p-2">
                                        <input type="number" step="0.01" min="0" :name="'lines[' + index + '][tax_amount]'" x-model="row.tax_amount" class="w-full rounded border border-line p-1.5 text-sm">
                                    </td>
                                    <td class="p-2 text-right font-medium text-ink">
                                        ₹<span x-text="rowTotal(row)"></span>
                                    </td>
                                    <td class="p-2 text-center">
                                        <button type="button" @click="removeRow(index)" class="text-red-600 hover:text-red-800" title="Remove">&times;</button>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-line font-semibold">
                                <td colspan="5" class="p-3 text-right">{{ __('ui.invoices.total') }}:</td>
                                <td class="p-3 text-right text-forest-800 text-base">₹<span x-text="grandTotal"></span></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 border-t border-line pt-4">
                <div>
                    <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.invoices.customer_notes') }}</label>
                    <textarea name="notes" rows="3" class="w-full rounded-md border border-line p-2 text-sm" placeholder="Notes printed on invoice">{{ old('notes') }}</textarea>
                </div>
                <div>
                    <label class="block text-xs font-medium text-muted mb-1">{{ __('ui.invoices.terms') }}</label>
                    <textarea name="terms" rows="3" class="w-full rounded-md border border-line p-2 text-sm" placeholder="Payment terms, bank details, etc.">{{ old('terms') }}</textarea>
                </div>
            </div>

            <div class="flex gap-3 pt-3">
                <x-ui.button>{{ __('ui.invoices.create') }}</x-ui.button>
                <a href="{{ route($portal.'.invoices.index') }}" class="inline-flex items-center px-4 py-2 text-sm text-muted hover:text-ink">{{ __('ui.table.cancel', ['default' => 'Cancel']) }}</a>
            </div>
        </form>
    </x-ui.card>
@endsection
