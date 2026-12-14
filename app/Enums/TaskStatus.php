<?php

namespace App\Enums;

enum TaskStatus: string
{
    case Todo = 'todo';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __('filing.task_statuses.'.$this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::InProgress => 'warning',
            self::Cancelled => 'neutral',
            default => 'neutral',
        };
    }
}
