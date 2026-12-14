<?php

namespace App\Models;

use App\Enums\EnquiryStatus;
use App\Enums\RecordStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

class Agent extends Model
{
    protected $fillable = [
        'name',
        'contact_name',
        'mobile',
        'alternate_mobile',
        'email',
        'office_address',
        'notes',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (Agent $agent): void {
            if ($agent->isReferenced()) {
                throw new RuntimeException('Referenced agents cannot be deleted. Deactivate the agent instead.');
            }
        });
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', RecordStatus::Active);
    }

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    public function enquiries(): HasMany
    {
        return $this->hasMany(Enquiry::class)->orderByDesc('enquiry_date')->orderByDesc('id');
    }

    public function originalEnquiries(): HasMany
    {
        return $this->hasMany(Enquiry::class, 'original_agent_id')->orderByDesc('enquiry_date')->orderByDesc('id');
    }

    public function assignedHistories(): HasMany
    {
        return $this->hasMany(EnquiryAgentHistory::class, 'new_agent_id');
    }

    public function previousHistories(): HasMany
    {
        return $this->hasMany(EnquiryAgentHistory::class, 'previous_agent_id');
    }

    public function activeEnquiries(): HasMany
    {
        return $this->hasMany(Enquiry::class)->where(function (Builder $query): void {
            $query->whereNotIn('status', [EnquiryStatus::Converted->value, EnquiryStatus::Lost->value])
                ->orWhere(function (Builder $converted): void {
                    $converted->where('status', EnquiryStatus::Converted->value)
                        ->whereHas('workOrder', fn (Builder $wo) => $wo->where('status', \App\Enums\WorkOrderStatus::Active->value));
                });
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isReferenced(): bool
    {
        return $this->clients()->exists()
            || $this->enquiries()->exists()
            || $this->originalEnquiries()->exists()
            || EnquiryAgentHistory::query()
                ->where('previous_agent_id', $this->id)
                ->orWhere('new_agent_id', $this->id)
                ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function auditSnapshot(): array
    {
        return [
            'name' => $this->name,
            'contact_name' => $this->contact_name,
            'mobile' => $this->mobile,
            'alternate_mobile' => $this->alternate_mobile,
            'email' => $this->email,
            'office_address' => $this->office_address,
            'notes' => $this->notes,
            'status' => $this->status?->value,
        ];
    }
}
