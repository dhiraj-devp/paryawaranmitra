<?php

namespace App\Enums;

enum StageState: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Blocked = 'blocked';
    case Skipped = 'skipped';

    public function label(): string
    {
        return __('filing.stage_states.'.$this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Completed, self::Skipped => 'success',
            self::InProgress => 'warning',
            self::Blocked => 'danger',
            default => 'neutral',
        };
    }
}
