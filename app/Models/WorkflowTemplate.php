<?php

namespace App\Models;

use App\Enums\RecordStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowTemplate extends Model
{
    protected $fillable = [
        'name',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
            'is_starter' => 'boolean',
        ];
    }

    public function stages(): HasMany
    {
        return $this->hasMany(WorkflowStage::class)->orderBy('sequence')->orderBy('id');
    }

    public function activeStages(): HasMany
    {
        return $this->stages()->where('status', 'active');
    }

    public function services(): HasMany
    {
        return $this->hasMany(ServiceWorkflow::class);
    }
}
