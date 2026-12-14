<?php

namespace App\Enums;

enum PaymentMode: string
{
    case BankTransfer = 'bank_transfer';
    case Cheque = 'cheque';
    case UPI = 'upi';
    case Cash = 'cash';
    case NEFT_RTGS = 'neft_rtgs';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::BankTransfer => __('ui.payments.modes.bank_transfer', ['default' => 'Bank Transfer']),
            self::Cheque => __('ui.payments.modes.cheque', ['default' => 'Cheque / DD']),
            self::UPI => __('ui.payments.modes.upi', ['default' => 'UPI / QR']),
            self::Cash => __('ui.payments.modes.cash', ['default' => 'Cash']),
            self::NEFT_RTGS => __('ui.payments.modes.neft_rtgs', ['default' => 'NEFT / RTGS']),
            self::Other => __('ui.payments.modes.other', ['default' => 'Other']),
        };
    }
}
