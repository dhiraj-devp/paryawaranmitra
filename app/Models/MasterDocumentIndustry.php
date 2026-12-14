<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MasterDocumentIndustry extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'industry_category',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(MasterDocument::class, 'master_document_id');
    }
}
