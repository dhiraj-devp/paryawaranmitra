<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class ClientInfoTemplateSection extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'content_json' => 'array',
            'is_optional' => 'boolean',
            'is_visible' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('Template sections are immutable per revision.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('Template sections are not deleted.');
        });
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(ClientInfoTemplateRevision::class, 'client_info_template_revision_id');
    }
}
