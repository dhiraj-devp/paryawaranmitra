<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnquiryAgentHistory extends Model
{
    protected $fillable = [
        'enquiry_id',
        'action',
        'previous_agent_id',
        'new_agent_id',
        'changed_by',
        'reason',
        'assigned_at',
        'ended_at',
        'is_current',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_current' => 'boolean',
        ];
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    public function previousAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'previous_agent_id');
    }

    public function newAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'new_agent_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
