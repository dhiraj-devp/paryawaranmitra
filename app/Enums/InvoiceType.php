<?php

namespace App\Enums;

enum InvoiceType: string
{
    case Full = 'full';
    case Partial = 'partial';

    public function label(): string
    {
        return match ($this) {
            self::Full => __('ui.invoices.types.full', ['default' => 'Full Payment']),
            self::Partial => __('ui.invoices.types.partial', ['default' => 'Partial Payment']),
        };
    }
}
