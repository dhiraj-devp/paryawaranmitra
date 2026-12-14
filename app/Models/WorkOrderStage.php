<?php

namespace App\Models;

use App\Enums\StageState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkOrderStage extends Model
{
    protected $fillable = [
        'notes',
        'skip_reason',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'is_optional' => 'boolean',
            'is_terminal' => 'boolean',
            'state' => StageState::class,
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function templateStage(): BelongsTo
    {
        return $this->belongsTo(WorkflowStage::class, 'workflow_stage_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function history(): HasMany
    {
        return $this->hasMany(WorkOrderStageHistory::class)->orderBy('id');
    }
}
