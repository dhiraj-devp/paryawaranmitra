<?php

namespace App\Models;

use App\Enums\DocumentReuseScope;
use App\Enums\RecordStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasterDocument extends Model
{
    protected $fillable = [
        'document_category_id',
        'code',
        'name',
        'description',
        'reuse_scope',
        'tracks_expiry',
        'display_order',
        'status',
        'created_by',
        'updated_by',
    ];

    protected static function booted(): void
    {
        static::creating(function (MasterDocument $document): void {
            if (blank($document->code)) {
                $document->code = static::generateNextCode();
            }
        });
    }

    public static function generateNextCode(): string
    {
        $lastCode = static::query()
            ->where('code', 'like', 'DOC-%')
            ->orderByRaw('LENGTH(code) DESC, code DESC')
            ->value('code');

        $nextNum = 1;
        if ($lastCode && preg_match('/DOC-(\d+)/', $lastCode, $matches)) {
            $nextNum = ((int) $matches[1]) + 1;
        } else {
            $maxId = (int) static::query()->max('id');
            $nextNum = max(1, $maxId + 1);
        }

        do {
            $candidate = sprintf('DOC-%04d', $nextNum);
            $exists = static::query()->where('code', $candidate)->exists();
            if ($exists) {
                $nextNum++;
            }
        } while ($exists);

        return $candidate;
    }

    protected function casts(): array
    {
        return [
            'reuse_scope' => DocumentReuseScope::class,
            'status' => RecordStatus::class,
            'tracks_expiry' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(DocumentCategory::class, 'document_category_id');
    }

    public function industries(): HasMany
    {
        return $this->hasMany(MasterDocumentIndustry::class);
    }

    public function serviceDocuments(): HasMany
    {
        return $this->hasMany(ServiceDocument::class);
    }

    public function collections(): HasMany
    {
        return $this->hasMany(DocumentCollection::class);
    }

    public function workOrderDocuments(): HasMany
    {
        return $this->hasMany(WorkOrderDocument::class);
    }

    public function isReferenced(): bool
    {
        return $this->serviceDocuments()->exists()
            || $this->collections()->exists()
            || $this->workOrderDocuments()->exists();
    }

    public function appliesTo(?string $industryCategory): bool
    {
        if ($industryCategory === null || $this->industries()->doesntExist()) {
            return true;
        }

        return $this->industries()->where('industry_category', $industryCategory)->exists();
    }
}
