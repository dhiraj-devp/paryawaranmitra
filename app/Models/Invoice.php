<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'invoice_number',
        'work_order_id',
        'client_id',
        'invoice_date',
        'due_date',
        'status',
        'invoice_type',
        'subtotal',
        'tax_amount',
        'discount_amount',
        'grand_total',
        'paid_amount',
        'balance_due',
        'notes',
        'terms',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_date' => 'date',
            'status' => InvoiceStatus::class,
            'invoice_type' => InvoiceType::class,
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance_due' => 'decimal:2',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('sort_order')->orderBy('id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class)->orderByDesc('receipt_date')->orderByDesc('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function recalculatePayments(): void
    {
        $paid = Decimal::normalize((string) ($this->receipts()->sum('amount') ?? '0'));
        $grandTotal = Decimal::normalize((string) $this->grand_total);
        $balanceDue = Decimal::comp($grandTotal, $paid) === 1
            ? Decimal::sub($grandTotal, $paid)
            : '0.00';

        $this->paid_amount = $paid;
        $this->balance_due = $balanceDue;

        if ($this->status !== InvoiceStatus::Cancelled) {
            if (Decimal::comp($balanceDue, '0.00') === 0 && Decimal::comp($paid, '0.00') === 1) {
                $this->status = InvoiceStatus::Paid;
            } elseif (Decimal::comp($paid, '0.00') === 1) {
                $this->status = InvoiceStatus::PartiallyPaid;
            } else {
                $this->status = InvoiceStatus::Issued;
            }
        }

        $this->save();
    }
}
