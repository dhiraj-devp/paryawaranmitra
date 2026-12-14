<?php

namespace App\Actions\Enquiries;

use App\Models\Enquiry;
use App\Models\EnquiryStaffHistory;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssignEnquiry
{
    public function __construct(private AuditLogger $audit) {}

    public function execute(Enquiry $enquiry, ?int $assigneeId, User $actor, ?string $reason = null): Enquiry
    {
        $cleanReason = filled($reason) ? trim($reason) : null;

        if ($assigneeId !== null) {
            $assignee = User::query()->find($assigneeId);

            if (! $assignee || ! $assignee->is_active) {
                throw ValidationException::withMessages([
                    'assigned_to' => __('ui.enquiries.assignee_inactive'),
                ]);
            }
        }

        if ($enquiry->assigned_to === $assigneeId && $cleanReason === null) {
            return $enquiry;
        }

        return DB::transaction(function () use ($enquiry, $assigneeId, $actor, $cleanReason) {
            $previous = $enquiry->assigned_to;
            $now = now();

            EnquiryStaffHistory::query()
                ->where('enquiry_id', $enquiry->id)
                ->where('is_current', true)
                ->update([
                    'is_current' => false,
                    'ended_at' => $now,
                    'updated_at' => $now,
                ]);

            EnquiryStaffHistory::query()->create([
                'enquiry_id' => $enquiry->id,
                'previous_user_id' => $previous,
                'new_user_id' => $assigneeId,
                'assigned_by' => $actor->id,
                'reason' => $cleanReason,
                'assigned_at' => $now,
                'ended_at' => null,
                'is_current' => $assigneeId !== null,
            ]);

            $enquiry->assigned_to = $assigneeId;
            $enquiry->updated_by = $actor->id;
            $enquiry->save();

            $this->audit->log(
                action: 'enquiry.assignment_changed',
                subject: $enquiry,
                oldValues: ['assigned_to' => $previous],
                newValues: array_filter([
                    'assigned_to' => $assigneeId,
                    'reason' => $cleanReason,
                ], fn ($v) => $v !== null),
                actor: $actor,
                portal: $actor->portal,
            );

            return $enquiry;
        });
    }
}
