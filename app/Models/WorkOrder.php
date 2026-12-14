<?php

namespace App\Models;

use App\Enums\WorkOrderStatus;
use Database\Factories\WorkOrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use RuntimeException;

class WorkOrder extends Model
{
    /** @use HasFactory<WorkOrderFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'work_description',
        'start_date',
        'target_completion_date',
        'internal_notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'target_completion_date' => 'date',
            'status' => WorkOrderStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new RuntimeException('Work orders are not deleted. Close the work order with a status instead.');
        });
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderByDesc('invoice_date')->orderByDesc('id');
    }

    public function checklist(): HasMany
    {
        return $this->hasMany(WorkOrderDocument::class)->orderBy('display_order')->orderBy('id');
    }

    public function stages(): HasMany
    {
        return $this->hasMany(WorkOrderStage::class)->orderBy('sequence')->orderBy('id');
    }

    public function stageHistories(): HasMany
    {
        return $this->hasMany(WorkOrderStageHistory::class)->orderBy('id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(WorkOrderTask::class)->orderBy('due_at')->orderBy('id');
    }

    public function followUpRecords(): MorphMany
    {
        return $this->morphMany(FollowUp::class, 'followable')->orderBy('scheduled_at')->orderBy('id');
    }

    public function currentStage(): ?WorkOrderStage
    {
        $stages = $this->relationLoaded('stages') ? $this->stages : $this->stages()->get();
        $active = $stages->first(fn (WorkOrderStage $stage) => $stage->state === \App\Enums\StageState::InProgress);

        return $active ?? $stages->first(fn (WorkOrderStage $stage) => $stage->state === \App\Enums\StageState::Pending);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function industryUnit(): BelongsTo
    {
        return $this->belongsTo(IndustryUnit::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * @return array<string, mixed>
     */
    public function auditSnapshot(): array
    {
        return [
            'number' => $this->number,
            'enquiry_id' => $this->enquiry_id,
            'client_id' => $this->client_id,
            'industry_unit_id' => $this->industry_unit_id,
            'service_id' => $this->service_id,
            'assigned_to' => $this->assigned_to,
            'work_description' => $this->work_description,
            'start_date' => $this->start_date?->toDateString(),
            'target_completion_date' => $this->target_completion_date?->toDateString(),
            'status' => $this->status?->value,
            'internal_notes' => $this->internal_notes,
        ];
    }
}
