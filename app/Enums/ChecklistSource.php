<?php

namespace App\Enums;

enum ChecklistSource: string
{
    case Service = 'service';
    case Additional = 'additional';

    public function label(): string
    {
        return __('filing.sources.'.$this->value);
    }
}
