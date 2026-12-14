<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\WorkOrder;
use App\Services\Audit\AuditLogger;
use App\Services\Numbers\DocumentNumber;
use App\Support\LikeTerm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InvoiceController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->hasPermission('invoices.view'), 403);

        $search = $request->string('q')->trim()->toString();
        $status = InvoiceStatus::tryFrom((string) $request->query('status', ''));

        $invoices = Invoice::query()
            ->with(['client', 'workOrder.service'])
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($search !== '', function ($query) use ($search) {
                $like = LikeTerm::contains($search);
                $query->where(function ($query) use ($like) {
                    $query->where('invoice_number', 'like', $like)
                        ->orWhereHas('client', fn ($q) => $q->where('legal_name', 'like', $like)->orWhere('trade_name', 'like', $like))
                        ->orWhereHas('workOrder', fn ($q) => $q->where('number', 'like', $like));
                });
            })
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('invoices.index', [
            'invoices' => $invoices,
            'search' => $search,
            'selectedStatus' => $status?->value,
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless($request->user()?->hasPermission('invoices.manage'), 403);

        $workOrder = null;
        $lines = [];

        if ($request->filled('work_order_id')) {
            $workOrder = WorkOrder::query()->with(['client', 'service'])->findOrFail($request->integer('work_order_id'));
        }

        $workOrders = WorkOrder::query()->with('client')->orderByDesc('id')->limit(50)->get();

        return view('invoices.form', [
            'invoice' => new Invoice([
                'invoice_date' => now()->toDateString(),
                'due_date' => now()->addDays(30)->toDateString(),
                'invoice_type' => InvoiceType::Full,
            ]),
            'workOrder' => $workOrder,
            'prefilledLines' => $lines,
            'workOrders' => $workOrders,
        ]);
    }

    public function store(Request $request, DocumentNumber $numbers, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('invoices.manage'), 403);

        $data = $request->validate([
            'work_order_id' => ['required', 'integer', Rule::exists('work_orders', 'id')],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'invoice_type' => ['required', Rule::enum(InvoiceType::class)],
            'partial_percentage' => ['nullable', 'numeric', 'min:1', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'terms' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.description' => ['required', 'string', 'max:500'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'lines.*.rate' => ['required', 'numeric', 'min:0'],
            'lines.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $workOrder = WorkOrder::query()->findOrFail($data['work_order_id']);

        $invoice = DB::transaction(function () use ($data, $workOrder, $numbers, $audit, $request) {
            $invoiceNumber = $numbers->allocate('invoice', (int) now()->format('Y'));

            $isPartial = $data['invoice_type'] === InvoiceType::Partial->value && ! empty($data['partial_percentage']) && (float) $data['partial_percentage'] < 100;
            $multiplier = $isPartial ? ((float) $data['partial_percentage'] / 100) : 1.0;

            $subtotal = 0;
            $taxAmount = 0;
            $lineRows = [];

            foreach ($data['lines'] as $index => $item) {
                $qty = (float) $item['quantity'];
                $rate = (float) $item['rate'] * $multiplier;
                $tax = ((float) ($item['tax_amount'] ?? 0)) * $multiplier;
                $lineTotal = round(($qty * $rate) + $tax, 2);

                $desc = $item['description'];
                if ($isPartial) {
                    $desc .= ' ('.((float) $data['partial_percentage']).'% payment)';
                }

                $subtotal += round($qty * $rate, 2);
                $taxAmount += $tax;

                $lineRows[] = [
                    'sort_order' => $index + 1,
                    'description' => $desc,
                    'quantity' => $qty,
                    'rate' => round($rate, 2),
                    'tax_amount' => round($tax, 2),
                    'line_total' => $lineTotal,
                ];
            }

            $grandTotal = round($subtotal + $taxAmount, 2);

            $invoice = new Invoice;
            $invoice->invoice_number = $invoiceNumber;
            $invoice->work_order_id = $workOrder->id;
            $invoice->client_id = $workOrder->client_id;
            $invoice->invoice_date = $data['invoice_date'];
            $invoice->due_date = $data['due_date'] ?? null;
            $invoice->status = InvoiceStatus::Issued;
            $invoice->invoice_type = InvoiceType::from($data['invoice_type']);
            $invoice->subtotal = $subtotal;
            $invoice->tax_amount = $taxAmount;
            $invoice->discount_amount = 0;
            $invoice->grand_total = $grandTotal;
            $invoice->paid_amount = 0;
            $invoice->balance_due = $grandTotal;
            $invoice->notes = $data['notes'] ?? null;
            $invoice->terms = $data['terms'] ?? null;
            $invoice->created_by = $request->user()->id;
            $invoice->updated_by = $request->user()->id;
            $invoice->save();

            foreach ($lineRows as $row) {
                $line = new InvoiceLine($row);
                $line->invoice_id = $invoice->id;
                $line->save();
            }

            $audit->log(
                action: 'invoice.created',
                subject: $invoice,
                newValues: [
                    'invoice_number' => $invoice->invoice_number,
                    'grand_total' => $invoice->grand_total,
                    'type' => $invoice->invoice_type->value,
                ],
                actor: $request->user(),
                portal: $request->user()->portal
            );

            return $invoice;
        });

        return redirect()->to($this->portalRoute('invoices.show', $invoice))->with('status', __('ui.invoices.saved', ['default' => 'Invoice created successfully.']));
    }

    public function show(Invoice $invoice): View
    {
        abort_unless(request()->user()?->hasPermission('invoices.view'), 403);
        $invoice->load(['client', 'workOrder.service', 'lines', 'receipts.receiver', 'receipts.creator', 'creator']);

        return view('invoices.show', [
            'invoice' => $invoice,
        ]);
    }

    public function pdf(Invoice $invoice): View
    {
        abort_unless(request()->user()?->hasPermission('invoices.view'), 403);
        $invoice->load(['client', 'workOrder.service', 'lines', 'receipts']);

        return view('invoices.pdf', [
            'invoice' => $invoice,
            'company' => config('company', []),
        ]);
    }

    public function destroy(Invoice $invoice, AuditLogger $audit): RedirectResponse
    {
        abort_unless(request()->user()?->hasPermission('invoices.manage'), 403);

        if ($invoice->receipts()->exists()) {
            return back()->withErrors(['invoice' => __('ui.invoices.cannot_delete_has_receipts', ['default' => 'Cannot delete an invoice that has payments recorded against it. Cancel it instead or remove receipts first.'])]);
        }

        $audit->log(
            action: 'invoice.deleted',
            subject: $invoice,
            oldValues: ['invoice_number' => $invoice->invoice_number],
            actor: request()->user(),
            portal: request()->user()->portal
        );

        $invoice->lines()->delete();
        $invoice->delete();

        return redirect()->to($this->portalRoute('invoices.index'))->with('status', __('ui.invoices.deleted', ['default' => 'Invoice deleted successfully.']));
    }
}
