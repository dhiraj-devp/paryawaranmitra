<?php

namespace App\Enums;

enum TaskPriority: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Urgent = 'urgent';

    public function label(): string
    {
        return __('filing.priorities.'.$this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Urgent, self::High => 'danger',
            self::Medium => 'warning',
            default => 'neutral',
        };
    }
}
