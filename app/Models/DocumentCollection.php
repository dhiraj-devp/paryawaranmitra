<?php

namespace App\Models;

use App\Enums\DocumentCollectionStatus;
use App\Enums\DocumentReuseScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class DocumentCollection extends Model
{
    protected $fillable = [
        'notes',
        'valid_until',
    ];

    protected function casts(): array
    {
        return [
            'reuse_scope' => DocumentReuseScope::class,
            'status' => DocumentCollectionStatus::class,
            'collected_at' => 'datetime',
            'verified_at' => 'datetime',
            'valid_until' => 'date',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function industryUnit(): BelongsTo
    {
        return $this->belongsTo(IndustryUnit::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(MasterDocument::class, 'master_document_id');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(DocumentCollectionVersion::class)->orderBy('version_number');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentCollectionVersion::class, 'current_version_id');
    }

    public function isReusable(?Carbon $on = null): bool
    {
        if (! $this->status->reusable()) {
            return false;
        }

        $day = ($on ?? today())->toDateString();

        return $this->valid_until === null || $this->valid_until->toDateString() >= $day;
    }

    public static function scopeKey(DocumentReuseScope $scope, int $clientId, int $documentId, ?int $unitId, ?int $workOrderId): string
    {
        return match ($scope) {
            DocumentReuseScope::Client => 'client:'.$clientId.':doc:'.$documentId,
            DocumentReuseScope::IndustryUnit => 'unit:'.($unitId ?? 0).':doc:'.$documentId,
            DocumentReuseScope::WorkOrder => 'wo:'.($workOrderId ?? 0).':doc:'.$documentId,
        };
    }
}
