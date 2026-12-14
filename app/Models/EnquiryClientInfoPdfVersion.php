<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class EnquiryClientInfoPdfVersion extends Model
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
            'content_snapshot_json' => 'array',
            'version_number' => 'integer',
            'template_revision_number' => 'integer',
            'size' => 'integer',
            'generated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('Generated client information PDF versions are immutable.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('Generated client information PDF versions cannot be deleted.');
        });
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(EnquiryClientInfoDocument::class, 'enquiry_client_info_document_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ClientInfoTemplate::class, 'client_info_template_id');
    }

    public function templateRevision(): BelongsTo
    {
        return $this->belongsTo(ClientInfoTemplateRevision::class, 'client_info_template_revision_id');
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
