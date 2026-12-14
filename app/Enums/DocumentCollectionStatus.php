<?php

namespace App\Enums;

enum DocumentCollectionStatus: string
{
    case Collected = 'collected';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Invalid = 'invalid';

    public function label(): string
    {
        return __('filing.collection_statuses.'.$this->value);
    }

    public function reusable(): bool
    {
        return $this === self::Collected || $this === self::Verified;
    }

    public function tone(): string
    {
        return match ($this) {
            self::Verified => 'success',
            self::Collected => 'warning',
            self::Rejected, self::Invalid => 'danger',
        };
    }
}
