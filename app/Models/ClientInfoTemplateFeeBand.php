<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class ClientInfoTemplateFeeBand extends Model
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
            'min_investment_lakhs' => 'decimal:2',
            'max_investment_lakhs' => 'decimal:2',
            'min_inclusive' => 'boolean',
            'max_inclusive' => 'boolean',
            'amount' => 'decimal:2',
            'display_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('Template fee bands are immutable per revision.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('Template fee bands are not deleted.');
        });
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(ClientInfoTemplateRevision::class, 'client_info_template_revision_id');
    }
}
