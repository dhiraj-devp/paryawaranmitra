<?php

namespace App\Enums;

enum DocumentReuseScope: string
{
    case Client = 'client';
    case IndustryUnit = 'industry_unit';
    case WorkOrder = 'work_order';

    public function label(): string
    {
        return __('filing.scopes.'.$this->value);
    }
}
