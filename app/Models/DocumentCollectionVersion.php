<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentCollectionVersion extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'valid_until' => 'date',
            'size' => 'integer',
            'version_number' => 'integer',
        ];
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(DocumentCollection::class, 'document_collection_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
