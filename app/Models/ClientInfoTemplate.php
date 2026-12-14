<?php

namespace App\Models;

use App\Enums\RecordStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

class ClientInfoTemplate extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'service_id',
        'application_type',
        'project_activity',
        'industry_category',
        'location_type',
        'status',
        'is_default',
        'current_revision_id',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
            'is_default' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new RuntimeException('Client information templates are not deleted. Deactivate the template instead.');
        });
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function currentRevision(): BelongsTo
    {
        return $this->belongsTo(ClientInfoTemplateRevision::class, 'current_revision_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(ClientInfoTemplateRevision::class)->orderByDesc('revision_number');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function applicabilityLabel(): string
    {
        $parts = collect([
            $this->service?->code ? $this->service->code.' — '.$this->service->name : null,
            $this->application_type,
            $this->project_activity,
            $this->industry_category,
            $this->location_type,
        ])->filter(fn ($value) => filled($value));

        return $parts->isEmpty() ? '—' : $parts->implode(' · ');
    }

    /**
     * @return array<string, mixed>
     */
    public function auditSnapshot(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'service_id' => $this->service_id,
            'application_type' => $this->application_type,
            'project_activity' => $this->project_activity,
            'industry_category' => $this->industry_category,
            'location_type' => $this->location_type,
            'status' => $this->status?->value,
            'is_default' => (bool) $this->is_default,
            'current_revision_id' => $this->current_revision_id,
        ];
    }
}
