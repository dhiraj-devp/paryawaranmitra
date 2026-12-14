<?php

namespace App\Models;

use App\Enums\RecordStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentCategory extends Model
{
    protected $fillable = [
        'name',
        'description',
        'display_order',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
            'display_order' => 'integer',
        ];
    }

    public function documents(): HasMany
    {
        return $this->hasMany(MasterDocument::class);
    }
}
