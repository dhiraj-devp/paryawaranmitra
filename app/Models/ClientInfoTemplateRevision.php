<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

class ClientInfoTemplateRevision extends Model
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
            'revision_number' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('Client information template revisions are immutable. Create a new revision instead.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('Client information template revisions are not deleted.');
        });
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ClientInfoTemplate::class, 'client_info_template_id');
    }

    public function feeSchedule(): BelongsTo
    {
        return $this->belongsTo(FeeSchedule::class);
    }

    public function feeBands(): HasMany
    {
        return $this->hasMany(ClientInfoTemplateFeeBand::class)->orderBy('display_order')->orderBy('id');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(ClientInfoTemplateSection::class)->orderBy('display_order')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function label(): string
    {
        return 'R'.$this->revision_number;
    }
}
