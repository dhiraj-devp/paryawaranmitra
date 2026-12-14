<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowStage extends Model
{
    protected $fillable = [
        'name',
        'description',
        'sequence',
        'is_optional',
        'color',
        'is_terminal',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'is_optional' => 'boolean',
            'is_terminal' => 'boolean',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(WorkflowTemplate::class, 'workflow_template_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(WorkOrderStage::class);
    }

    public function isUsed(): bool
    {
        return $this->snapshots()->exists();
    }
}
