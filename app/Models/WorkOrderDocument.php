<?php

namespace App\Models;

use App\Enums\ChecklistSource;
use App\Enums\DocumentReuseScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkOrderDocument extends Model
{
    protected $with = ['masterDocument'];

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'reuse_scope' => DocumentReuseScope::class,
            'source' => ChecklistSource::class,
            'is_required' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function masterDocument(): BelongsTo
    {
        return $this->belongsTo(MasterDocument::class);
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(DocumentCollection::class, 'document_collection_id');
    }

    public function isCollected(): bool
    {
        $collection = $this->relationLoaded('collection') ? $this->collection : $this->collection()->first();

        return $collection?->isReusable() ?? false;
    }
}
