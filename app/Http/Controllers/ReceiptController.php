<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMode;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Services\Audit\AuditLogger;
use App\Services\Numbers\DocumentNumber;
use App\Support\Decimal;
use App\Support\LikeTerm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ReceiptController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Receipt::class);

        $search = $request->string('q')->trim()->toString();
        $mode = PaymentMode::tryFrom((string) $request->query('mode', ''));

        $receipts = Receipt::query()
            ->with(['invoice', 'client', 'workOrder.service', 'receiver'])
            ->when($mode !== null, fn ($query) => $query->where('payment_mode', $mode))
            ->when($search !== '', function ($query) use ($search) {
                $like = LikeTerm::contains($search);
                $query->where(function ($query) use ($like) {
                    $query->where('receipt_number', 'like', $like)
                        ->orWhere('reference_number', 'like', $like)
                        ->orWhereHas('client', fn ($q) => $q->where('legal_name', 'like', $like)->orWhere('trade_name', 'like', $like))
                        ->orWhereHas('invoice', fn ($q) => $q->where('invoice_number', 'like', $like));
                });
            })
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('receipts.index', [
            'receipts' => $receipts,
            'search' => $search,
            'selectedMode' => $mode?->value,
        ]);
    }

    public function store(Request $request, Invoice $invoice, DocumentNumber $numbers, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('create', Receipt::class);

        $data = $request->validate([
            'receipt_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01', 'regex:/^\d+(\.\d{1,2})?$/'],
            'payment_mode' => ['required', Rule::enum(PaymentMode::class)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $paymentAmount = Decimal::normalize((string) $data['amount']);

        $receipt = DB::transaction(function () use ($data, $invoice, $numbers, $audit, $request, $paymentAmount) {
            $lockedInvoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($lockedInvoice->status === InvoiceStatus::Cancelled) {
                throw ValidationException::withMessages([
                    'amount' => __('ui.payments.cancelled_invoice', ['default' => 'Cannot record payment against a cancelled invoice.']),
                ]);
            }

            $alreadyPaid = Decimal::normalize((string) ($lockedInvoice->receipts()->sum('amount') ?? '0'));
            $grandTotal = Decimal::normalize((string) $lockedInvoice->grand_total);
            $remainingBalance = Decimal::comp($grandTotal, $alreadyPaid) === 1
                ? Decimal::sub($grandTotal, $alreadyPaid)
                : '0.00';

            if (Decimal::comp($paymentAmount, '0.00') !== 1 || Decimal::comp($paymentAmount, $remainingBalance) === 1) {
                throw ValidationException::withMessages([
                    'amount' => __('validation.max.numeric', ['attribute' => 'amount', 'max' => $remainingBalance]),
                ]);
            }

            $receiptNumber = $numbers->allocate('receipt', (int) now()->format('Y'));

            $receipt = new Receipt;
            $receipt->receipt_number = $receiptNumber;
            $receipt->invoice_id = $lockedInvoice->id;
            $receipt->client_id = $lockedInvoice->client_id;
            $receipt->work_order_id = $lockedInvoice->work_order_id;
            $receipt->receipt_date = $data['receipt_date'];
            $receipt->amount = $paymentAmount;
            $receipt->payment_mode = PaymentMode::from($data['payment_mode']);
            $receipt->reference_number = $data['reference_number'] ?? null;
            $receipt->notes = $data['notes'] ?? null;
            $receipt->received_by = $request->user()->id;
            $receipt->created_by = $request->user()->id;
            $receipt->save();

            $lockedInvoice->recalculatePayments();

            $audit->log(
                action: 'payment.recorded',
                subject: $receipt,
                newValues: [
                    'receipt_number' => $receipt->receipt_number,
                    'invoice_number' => $lockedInvoice->invoice_number,
                    'amount' => $receipt->amount,
                    'mode' => $receipt->payment_mode->value,
                ],
                actor: $request->user(),
                portal: $request->user()->portal
            );

            return $receipt;
        });

        return back()->with('status', __('ui.payments.saved', ['default' => 'Receipt '.$receipt->receipt_number.' generated successfully.']));
    }

    public function show(Receipt $receipt): View
    {
        $this->authorize('view', $receipt);
        $receipt->load(['invoice.lines', 'client', 'workOrder.service', 'receiver']);

        return view('receipts.show', [
            'receipt' => $receipt,
        ]);
    }

    public function destroy(Receipt $receipt, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('delete', $receipt);

        DB::transaction(function () use ($receipt, $audit) {
            $lockedInvoice = Invoice::query()->whereKey($receipt->invoice_id)->lockForUpdate()->firstOrFail();

            $audit->log(
                action: 'payment.deleted',
                subject: $receipt,
                oldValues: [
                    'receipt_number' => $receipt->receipt_number,
                    'amount' => $receipt->amount,
                ],
                actor: request()->user(),
                portal: request()->user()->portal
            );

            $receipt->delete();
            $lockedInvoice->recalculatePayments();
        });

        return back()->with('status', __('ui.payments.deleted', ['default' => 'Receipt deleted successfully.']));
    }
}
