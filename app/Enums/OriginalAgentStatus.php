<?php

namespace App\Enums;

enum OriginalAgentStatus: string
{
    case Confirmed = 'confirmed';
    case MigratedUnverified = 'migrated_unverified';
    case Unknown = 'unknown';
    case Direct = 'direct';

    public function label(): string
    {
        return __('ui.enquiries.original_agent_statuses.'.$this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Confirmed => 'success',
            self::MigratedUnverified => 'warning',
            self::Unknown, self::Direct => 'neutral',
        };
    }
}
