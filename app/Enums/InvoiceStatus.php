<?php

namespace App\Enums;

enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('ui.invoices.statuses.draft', ['default' => 'Draft']),
            self::Issued => __('ui.invoices.statuses.issued', ['default' => 'Issued']),
            self::PartiallyPaid => __('ui.invoices.statuses.partially_paid', ['default' => 'Partially Paid']),
            self::Paid => __('ui.invoices.statuses.paid', ['default' => 'Paid']),
            self::Cancelled => __('ui.invoices.statuses.cancelled', ['default' => 'Cancelled']),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Paid => 'success',
            self::PartiallyPaid => 'warning',
            self::Issued => 'neutral',
            self::Cancelled => 'danger',
            default => 'neutral',
        };
    }
}
