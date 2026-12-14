<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->invoice_number }} - {{ __('ui.invoices.title') }}</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; font-size: 13px; color: #1c1917; margin: 0; padding: 24px; background: #fff; }
        .no-print { margin-bottom: 20px; display: flex; justify-content: flex-end; gap: 8px; }
        .btn { display: inline-block; padding: 6px 16px; font-size: 13px; font-weight: 500; text-decoration: none; border-radius: 4px; cursor: pointer; border: 1px solid #d6d3d1; background: #f5f5f4; color: #1c1917; }
        .btn-primary { background: #166534; color: #fff; border-color: #166534; }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #166534; padding-bottom: 16px; margin-bottom: 20px; }
        .company-title { font-size: 22px; font-weight: bold; color: #166534; margin: 0 0 4px; }
        .invoice-title { font-size: 24px; font-weight: bold; color: #1c1917; text-align: right; margin: 0 0 4px; }
        .muted { color: #57534e; font-size: 12px; }
        .meta-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 24px; }
        .meta-card { background: #fafaf9; border: 1px solid #e7e5e4; border-radius: 6px; padding: 12px 16px; }
        .meta-card h3 { font-size: 12px; font-weight: 600; text-transform: uppercase; color: #78716c; margin: 0 0 8px; letter-spacing: 0.05em; }
        .meta-table { width: 100%; font-size: 12px; }
        .meta-table td { padding: 2px 0; }
        .meta-table td:first-child { color: #78716c; width: 40%; }
        .meta-table td:last-child { font-weight: 500; text-align: right; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 12px; margin-bottom: 20px; }
        table.items th, table.items td { border: 1px solid #d6d3d1; padding: 8px 10px; text-align: left; }
        table.items th { background: #f5f5f4; font-size: 12px; font-weight: 600; }
        .right { text-align: right !important; }
        .center { text-align: center !important; }
        .totals-container { display: flex; justify-content: flex-end; margin-bottom: 24px; }
        .totals-table { width: 320px; border-collapse: collapse; }
        .totals-table td { padding: 6px 8px; font-size: 13px; }
        .totals-table tr.grand-total td { font-size: 15px; font-weight: bold; border-top: 2px solid #166534; border-bottom: 2px solid #166534; color: #166534; }
        .totals-table tr.balance-due td { font-size: 14px; font-weight: bold; background: #fef2f2; color: #991b1b; }
        .notes-section { margin-top: 24px; border-top: 1px solid #e7e5e4; padding-top: 16px; font-size: 12px; color: #44403c; }
        .badge { display: inline-block; padding: 2px 8px; font-size: 11px; font-weight: 600; border-radius: 9999px; text-transform: uppercase; }
        .badge-paid { background: #dcfce7; color: #166534; }
        .badge-partial { background: #fef3c7; color: #92400e; }
        .badge-issued { background: #dbeafe; color: #1e40af; }
        @media print {
            .no-print { display: none !important; }
            body { padding: 0; }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <button onclick="window.print()" class="btn btn-primary">{{ __('ui.invoices.print') }}</button>
        <button onclick="window.close()" class="btn">{{ __('ui.actions.close') }}</button>
    </div>

    <div class="header">
        <div>
            <div class="company-title">{{ $company['legal_name'] ?? 'Paryavaran Mitra' }}</div>
            @if (! empty($company['address']))
                <div class="muted">{{ $company['address'] }}</div>
            @endif
            @if (! empty($company['phone']) || ! empty($company['email']))
                <div class="muted">{{ collect([$company['phone'] ?? null, $company['email'] ?? null])->filter()->implode(' · ') }}</div>
            @endif
            @if (! empty($company['gstin']))
                <div class="muted"><strong>{{ __('ui.invoices.gstin') }}:</strong> {{ $company['gstin'] }}</div>
            @endif
        </div>
        <div>
            <div class="invoice-title">{{ __('ui.invoices.title') }}</div>
            <div class="right" style="font-size: 16px; font-weight: bold; font-family: monospace;">{{ $invoice->invoice_number }}</div>
            <div class="right" style="margin-top: 4px;">
                @if ($invoice->status === \App\Enums\InvoiceStatus::Paid)
                    <span class="badge badge-paid">{{ $invoice->status->label() }}</span>
                @elseif ($invoice->status === \App\Enums\InvoiceStatus::PartiallyPaid)
                    <span class="badge badge-partial">{{ $invoice->status->label() }}</span>
                @else
                    <span class="badge badge-issued">{{ $invoice->status->label() }}</span>
                @endif
            </div>
        </div>
    </div>

    <div class="meta-grid">
        <div class="meta-card">
            <h3>{{ __('ui.invoices.billed_to') }}</h3>
            <div style="font-weight: 600; font-size: 14px; margin-bottom: 4px;">{{ $invoice->client?->legal_name }}</div>
            @if ($invoice->client?->address_line)
                <div class="muted">{{ $invoice->client->address_line }}</div>
            @endif
            <div class="muted">
                {{ collect([$invoice->client?->city, $invoice->client?->district, $invoice->client?->state, $invoice->client?->pincode])->filter()->implode(', ') }}
            </div>
            @if ($invoice->client?->pan)
                <div class="muted" style="margin-top: 4px;"><strong>PAN:</strong> {{ $invoice->client->pan }}</div>
            @endif
            @if ($invoice->client?->gstin)
                <div class="muted"><strong>GSTIN:</strong> {{ $invoice->client->gstin }}</div>
            @endif
        </div>

        <div class="meta-card">
            <h3>{{ __('ui.invoices.invoice_details') }}</h3>
            <table class="meta-table">
                <tr>
                    <td>{{ __('ui.invoices.invoice_date') }}:</td>
                    <td>{{ $invoice->invoice_date?->format('d-m-Y') }}</td>
                </tr>
                <tr>
                    <td>{{ __('ui.invoices.due_date') }}:</td>
                    <td>{{ $invoice->due_date ? $invoice->due_date->format('d-m-Y') : '—' }}</td>
                </tr>
                <tr>
                    <td>{{ __('ui.invoices.work_order') }}:</td>
                    <td>{{ $invoice->workOrder?->number }}</td>
                </tr>
                <tr>
                    <td>{{ __('ui.invoices.type') }}:</td>
                    <td>{{ $invoice->invoice_type->label() }}</td>
                </tr>
            </table>
        </div>
    </div>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 5%;" class="center">{{ __('ui.table.serial') }}</th>
                <th>{{ __('ui.invoices.description') }}</th>
                <th class="right" style="width: 10%;">{{ __('ui.invoices.quantity') }}</th>
                <th class="right" style="width: 15%;">{{ __('ui.invoices.rate') }}</th>
                <th class="right" style="width: 12%;">{{ __('ui.invoices.tax') }}</th>
                <th class="right" style="width: 18%;">{{ __('ui.invoices.line_total') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice->lines as $line)
                <tr>
                    <td class="center">{{ $loop->iteration }}</td>
                    <td>{{ $line->description }}</td>
                    <td class="right">{{ $line->quantity }}</td>
                    <td class="right">{{ \App\Support\Money::inr($line->rate) }}</td>
                    <td class="right">{{ \App\Support\Money::inr($line->tax_amount) }}</td>
                    <td class="right">{{ \App\Support\Money::inr($line->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="totals-container">
        <table class="totals-table">
            <tr>
                <td class="muted">{{ __('ui.invoices.subtotal') }}:</td>
                <td class="right">{{ \App\Support\Money::inr($invoice->subtotal) }}</td>
            </tr>
            @if ((float) $invoice->tax_amount > 0)
                <tr>
                    <td class="muted">{{ __('ui.invoices.tax') }}:</td>
                    <td class="right">{{ \App\Support\Money::inr($invoice->tax_amount) }}</td>
                </tr>
            @endif
            @if ((float) $invoice->discount_amount > 0)
                <tr>
                    <td class="muted">{{ __('ui.invoices.discount') }}:</td>
                    <td class="right">- {{ \App\Support\Money::inr($invoice->discount_amount) }}</td>
                </tr>
            @endif
            <tr class="grand-total">
                <td>{{ __('ui.invoices.grand_total') }}:</td>
                <td class="right">{{ \App\Support\Money::inr($invoice->grand_total) }}</td>
            </tr>
            <tr>
                <td class="muted">{{ __('ui.invoices.paid_amount') }}:</td>
                <td class="right" style="color: #166534; font-weight: 600;">{{ \App\Support\Money::inr($invoice->paid_amount) }}</td>
            </tr>
            <tr class="balance-due">
                <td>{{ __('ui.invoices.balance_due') }}:</td>
                <td class="right">{{ \App\Support\Money::inr($invoice->balance_due) }}</td>
            </tr>
        </table>
    </div>

    @if ($invoice->receipts->isNotEmpty())
        <div style="margin-top: 16px;">
            <h3 style="font-size: 13px; font-weight: 600; text-transform: uppercase; color: #78716c; margin-bottom: 8px;">{{ __('ui.payments.receipt_history') }}</h3>
            <table class="items" style="margin-top: 4px;">
                <thead>
                    <tr>
                        <th style="width: 5%;" class="center">{{ __('ui.table.serial') }}</th>
                        <th>{{ __('ui.payments.receipt_number') }}</th>
                        <th>{{ __('ui.payments.date') }}</th>
                        <th>{{ __('ui.payments.mode') }}</th>
                        <th>{{ __('ui.payments.reference_number') }}</th>
                        <th class="right">{{ __('ui.payments.amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoice->receipts as $receipt)
                        <tr>
                            <td class="center">{{ $loop->iteration }}</td>
                            <td style="font-family: monospace; font-weight: 500;">{{ $receipt->receipt_number }}</td>
                            <td>{{ $receipt->receipt_date?->format('d-m-Y') }}</td>
                            <td>{{ $receipt->payment_mode->label() }}</td>
                            <td>{{ $receipt->reference_number ?? '—' }}</td>
                            <td class="right" style="font-weight: 600;">{{ \App\Support\Money::inr($receipt->amount) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($invoice->notes || $invoice->terms)
        <div class="notes-section">
            @if ($invoice->notes)
                <p><strong>{{ __('ui.invoices.notes') }}:</strong> {{ $invoice->notes }}</p>
            @endif
            @if ($invoice->terms)
                <p><strong>{{ __('ui.invoices.terms') }}:</strong> {{ $invoice->terms }}</p>
            @endif
        </div>
    @endif
</body>
</html>
