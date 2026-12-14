<?php

namespace App\Actions\Enquiries;

use App\Enums\RecordStatus;
use App\Models\Agent;
use App\Models\Enquiry;
use App\Models\EnquiryAgentHistory;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChangeEnquiryAgent
{
    public function __construct(private AuditLogger $audit) {}

    public function execute(
        Enquiry $enquiry,
        bool $agentInvolved,
        ?int $agentId,
        ?string $reason,
        User $actor,
    ): Enquiry {
        $cleanReason = filled($reason) ? trim($reason) : null;

        return DB::transaction(function () use ($enquiry, $agentInvolved, $agentId, $cleanReason, $actor) {
            $enquiry = Enquiry::query()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();

            $previousInvolved = (bool) $enquiry->agent_involved;
            $previousAgentId = $enquiry->agent_id;

            $newAgent = null;
            if ($agentInvolved) {
                if ($agentId === null) {
                    throw ValidationException::withMessages([
                        'agent_id' => __('ui.enquiries.agent_required'),
                    ]);
                }

                $newAgent = Agent::query()->find($agentId);
                if (! $newAgent) {
                    throw ValidationException::withMessages([
                        'agent_id' => __('ui.enquiries.agent_missing'),
                    ]);
                }

                if ($newAgent->status !== RecordStatus::Active && (int) $newAgent->id !== (int) $previousAgentId) {
                    throw ValidationException::withMessages([
                        'agent_id' => __('filing.agent_inactive'),
                    ]);
                }
            }

            $newAgentId = $newAgent?->id;

            if ($previousInvolved === $agentInvolved && (int) $previousAgentId === (int) $newAgentId && $cleanReason === null) {
                return $enquiry;
            }

            $now = now();

            // Close current open agent assignment history if any.
            EnquiryAgentHistory::query()
                ->where('enquiry_id', $enquiry->id)
                ->where('is_current', true)
                ->update([
                    'is_current' => false,
                    'ended_at' => $now,
                    'updated_at' => $now,
                ]);

            if (! $agentInvolved) {
                if ($previousAgentId !== null) {
                    EnquiryAgentHistory::query()->create([
                        'enquiry_id' => $enquiry->id,
                        'action' => 'removed',
                        'previous_agent_id' => $previousAgentId,
                        'new_agent_id' => null,
                        'changed_by' => $actor->id,
                        'reason' => $cleanReason,
                        'assigned_at' => $now,
                        'ended_at' => null,
                        'is_current' => false,
                    ]);
                }

                $enquiry->agent_involved = false;
                $enquiry->agent_id = null;
                $enquiry->follow_up_agent = false;

                if (! $enquiry->follow_up_official_person && ! $enquiry->follow_up_client) {
                    $enquiry->follow_up_client = true;
                }

                $enquiry->updated_by = $actor->id;
                $enquiry->save();

                $this->audit->log(
                    action: 'enquiry.agent_removed',
                    subject: $enquiry,
                    oldValues: [
                        'agent_involved' => $previousInvolved,
                        'agent_id' => $previousAgentId,
                    ],
                    newValues: array_filter([
                        'agent_involved' => false,
                        'agent_id' => null,
                        'follow_up_agent' => false,
                        'follow_up_client' => $enquiry->follow_up_client,
                        'reason' => $cleanReason,
                    ], fn ($v) => $v !== null),
                    actor: $actor,
                    portal: $actor->portal,
                );

                return $enquiry;
            }

            $actionType = $previousAgentId !== null ? 'reassigned' : 'assigned';

            EnquiryAgentHistory::query()->create([
                'enquiry_id' => $enquiry->id,
                'action' => $actionType,
                'previous_agent_id' => $previousAgentId,
                'new_agent_id' => $newAgentId,
                'changed_by' => $actor->id,
                'reason' => $cleanReason,
                'assigned_at' => $now,
                'ended_at' => null,
                'is_current' => true,
            ]);

            $enquiry->agent_involved = true;
            $enquiry->agent_id = $newAgentId;
            $enquiry->updated_by = $actor->id;
            $enquiry->save();

            $this->audit->log(
                action: 'enquiry.agent_changed',
                subject: $enquiry,
                oldValues: [
                    'agent_involved' => $previousInvolved,
                    'agent_id' => $previousAgentId,
                ],
                newValues: array_filter([
                    'agent_involved' => true,
                    'agent_id' => $newAgentId,
                    'reason' => $cleanReason,
                ], fn ($v) => $v !== null),
                actor: $actor,
                portal: $actor->portal,
            );

            return $enquiry;
        });
    }
}
