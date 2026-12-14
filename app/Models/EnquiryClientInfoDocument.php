<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EnquiryClientInfoDocument extends Model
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
            'payload_json' => 'array',
            'template_revision_number' => 'integer',
            'fee_schedule_government_fee' => 'decimal:2',
            'fee_schedule_consultancy_fee' => 'decimal:2',
            'capital_investment_lakhs' => 'decimal:2',
            'has_manual_edits' => 'boolean',
            'pending_template_review' => 'boolean',
            'last_edited_at' => 'datetime',
            'last_generated_at' => 'datetime',
        ];
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ClientInfoTemplate::class, 'client_info_template_id');
    }

    public function templateRevision(): BelongsTo
    {
        return $this->belongsTo(ClientInfoTemplateRevision::class, 'client_info_template_revision_id');
    }

    public function feeSchedule(): BelongsTo
    {
        return $this->belongsTo(FeeSchedule::class, 'fee_schedule_id_snapshot');
    }

    public function lastEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_edited_by');
    }

    public function lastGenerator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_generated_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(EnquiryClientInfoPdfVersion::class, 'enquiry_client_info_document_id')
            ->orderByDesc('version_number');
    }
}
