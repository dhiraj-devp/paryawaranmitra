<?php

namespace App\Actions\Filing;

use App\Enums\StageState;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderStage;
use App\Models\WorkOrderStageHistory;
use App\Models\WorkflowStage;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SetWorkOrderStage
{
    public function __construct(private AuditLogger $audit) {}

    public function execute(
        WorkOrderStage $stage,
        StageState $state,
        User $actor,
        ?string $notes = null,
        ?string $skipReason = null,
        ?int $assigneeId = null,
        bool $syncAssignee = false,
        bool $syncNotes = false,
    ): WorkOrderStage {
        $trimmedSkipReason = $skipReason !== null ? trim($skipReason) : null;

        if ($state === StageState::Skipped && (! $stage->is_optional || ! filled($trimmedSkipReason))) {
            throw ValidationException::withMessages([
                'skip_reason' => __('filing.skip_reason'),
            ]);
        }

        $trimmedNotes = $notes !== null ? trim($notes) : null;
        $effectiveNotes = $syncNotes
            ? ($trimmedNotes !== '' && $trimmedNotes !== null ? $trimmedNotes : null)
            : ($trimmedNotes !== '' && $trimmedNotes !== null ? $trimmedNotes : $stage->notes);

        if ($state === StageState::Blocked && ! filled($effectiveNotes)) {
            throw ValidationException::withMessages([
                'notes' => __('filing.block_reason'),
            ]);
        }

        return DB::transaction(function () use ($stage, $state, $actor, $trimmedNotes, $effectiveNotes, $trimmedSkipReason, $assigneeId, $syncAssignee) {
            $previous = $stage->state;
            $previousAssignee = $stage->assigned_to;
            $newAssignee = $syncAssignee ? $assigneeId : ($assigneeId ?? $stage->assigned_to);

            $stage->state = $state;
            $stage->notes = $effectiveNotes;
            $stage->skip_reason = $state === StageState::Skipped
                ? $trimmedSkipReason
                : ($previous === StageState::Skipped ? null : $stage->skip_reason);
            $stage->assigned_to = $newAssignee;
            $stage->updated_by = $actor->id;

            if ($state === StageState::InProgress && $stage->started_at === null) {
                $stage->started_at = now();
            }

            if (in_array($state, [StageState::Completed, StageState::Skipped], true)) {
                $stage->completed_at = $stage->completed_at ?? now();
            } elseif (in_array($state, [StageState::InProgress, StageState::Pending, StageState::Blocked], true)) {
                $stage->completed_at = null;
            }

            $stage->save();

            $historyNotes = $trimmedNotes !== '' && $trimmedNotes !== null ? $trimmedNotes : null;

            if ($state === StageState::Skipped) {
                $historyNotes = $historyNotes !== null
                    ? $historyNotes.' (Skip reason: '.$trimmedSkipReason.')'
                    : 'Skipped: '.$trimmedSkipReason;
            } elseif ($historyNotes === null && $previousAssignee !== $newAssignee) {
                $assigneeName = $newAssignee ? User::query()->whereKey($newAssignee)->value('name') : null;
                $historyNotes = $assigneeName ? 'Assigned to '.$assigneeName : 'Staff assignment cleared';
            }

            $history = new WorkOrderStageHistory;
            $history->work_order_id = $stage->work_order_id;
            $history->work_order_stage_id = $stage->id;
            $history->from_state = $previous;
            $history->to_state = $state;
            $history->notes = $historyNotes;
            $history->actor_id = $actor->id;
            $history->save();

            $this->audit->log(
                action: 'work_order.stage_changed',
                subject: $stage->workOrder,
                oldValues: [
                    'state' => $previous?->value,
                    'stage' => $stage->name,
                    'assigned_to' => $previousAssignee,
                ],
                newValues: [
                    'state' => $state->value,
                    'stage' => $stage->name,
                    'assigned_to' => $newAssignee,
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $stage;
        });
    }

    public function advance(WorkOrderStage $stage, User $actor): WorkOrderStage
    {
        return DB::transaction(function () use ($stage, $actor) {
            $this->execute($stage, StageState::Completed, $actor);
            $next = WorkOrderStage::query()
                ->where('work_order_id', $stage->work_order_id)
                ->where('sequence', '>', $stage->sequence)
                ->where('state', StageState::Pending)
                ->orderBy('sequence')
                ->first();

            if ($next) {
                $this->execute($next, StageState::InProgress, $actor);
            }

            return $stage->fresh();
        });
    }

    public function repeat(WorkOrderStage $stage, User $actor, ?string $reason = null): WorkOrderStage
    {
        return DB::transaction(function () use ($stage, $actor, $reason) {
            $stage->load('workOrder');
            $order = $stage->workOrder;
            $current = $order->currentStage();

            // Insert immediately after the stage being repeated
            $targetSequence = $stage->sequence + 1;

            // Shift subsequent stages up to avoid collision on unique (work_order_id, sequence)
            $subsequent = WorkOrderStage::query()
                ->where('work_order_id', $order->id)
                ->where('sequence', '>=', $targetSequence)
                ->orderByDesc('sequence')
                ->get();

            foreach ($subsequent as $sub) {
                $sub->sequence = $sub->sequence + 1;
                // If a subsequent stage was prematurely in progress, return it to pending
                $wasInProgress = $sub->state === StageState::InProgress;
                if ($wasInProgress) {
                    $sub->state = StageState::Pending;
                }
                $sub->save();

                if ($wasInProgress) {
                    $revertedHistory = new WorkOrderStageHistory;
                    $revertedHistory->work_order_id = $order->id;
                    $revertedHistory->work_order_stage_id = $sub->id;
                    $revertedHistory->from_state = StageState::InProgress;
                    $revertedHistory->to_state = StageState::Pending;
                    $revertedHistory->notes = 'Returned to pending when repeating stage: '.$stage->name;
                    $revertedHistory->actor_id = $actor->id;
                    $revertedHistory->save();
                }
            }

            // Create new stage occurrence
            $newStage = new WorkOrderStage;
            $newStage->work_order_id = $order->id;
            $newStage->workflow_stage_id = $stage->workflow_stage_id;
            $newStage->name = $stage->name;
            $newStage->description = $stage->description;
            $newStage->sequence = $targetSequence;
            $newStage->is_optional = $stage->is_optional;
            $newStage->color = $stage->color ?: 'forest';
            $newStage->is_terminal = false;
            $newStage->state = StageState::InProgress;
            $newStage->started_at = now();
            $newStage->notes = $reason;
            $newStage->updated_by = $actor->id;
            $newStage->save();

            // If another stage was InProgress (and not one of the shifted ones already set to Pending), complete it
            if ($current && $current->id !== $newStage->id && $current->sequence < $targetSequence && $current->state === StageState::InProgress) {
                $current->state = StageState::Completed;
                $current->completed_at = now();
                $current->save();

                $hist = new WorkOrderStageHistory;
                $hist->work_order_id = $order->id;
                $hist->work_order_stage_id = $current->id;
                $hist->from_state = StageState::InProgress;
                $hist->to_state = StageState::Completed;
                $hist->notes = 'Completed when repeating stage: '.$stage->name;
                $hist->actor_id = $actor->id;
                $hist->save();
            }

            $history = new WorkOrderStageHistory;
            $history->work_order_id = $order->id;
            $history->work_order_stage_id = $newStage->id;
            $history->from_state = null;
            $history->to_state = StageState::InProgress;
            $history->notes = filled($reason) ? 'Stage repeated: '.$reason : 'Stage repeated';
            $history->actor_id = $actor->id;
            $history->save();

            $this->audit->log(
                action: 'work_order.stage_repeated',
                subject: $order,
                newValues: [
                    'stage' => $newStage->name,
                    'sequence' => $targetSequence,
                    'notes' => $reason,
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $newStage;
        });
    }

    public function addStage(WorkOrder $order, string $name, User $actor, ?string $description = null, ?WorkflowStage $templateStage = null, bool $activateNow = true, ?string $notes = null): WorkOrderStage
    {
        return DB::transaction(function () use ($order, $name, $actor, $description, $templateStage, $activateNow, $notes) {
            $current = $order->currentStage();
            $maxSequence = (int) $order->stages()->max('sequence');

            if ($activateNow) {
                $insertAfter = $current?->sequence ?? $maxSequence;
                $targetSeq = $insertAfter + 1;

                $subsequent = WorkOrderStage::query()
                    ->where('work_order_id', $order->id)
                    ->where('sequence', '>=', $targetSeq)
                    ->orderByDesc('sequence')
                    ->get();

                foreach ($subsequent as $sub) {
                    $sub->sequence = $sub->sequence + 1;
                    $sub->save();
                }

                if ($current && $current->state === StageState::InProgress) {
                    $current->state = StageState::Completed;
                    $current->completed_at = now();
                    $current->save();

                    $completedHistory = new WorkOrderStageHistory;
                    $completedHistory->work_order_id = $order->id;
                    $completedHistory->work_order_stage_id = $current->id;
                    $completedHistory->from_state = StageState::InProgress;
                    $completedHistory->to_state = StageState::Completed;
                    $completedHistory->notes = 'Completed when adding stage: '.$name;
                    $completedHistory->actor_id = $actor->id;
                    $completedHistory->save();
                }

                $state = StageState::InProgress;
                $startedAt = now();
            } else {
                $targetSeq = $maxSequence + 1;
                $state = StageState::Pending;
                $startedAt = null;
            }

            $stage = new WorkOrderStage;
            $stage->work_order_id = $order->id;
            $stage->workflow_stage_id = $templateStage?->id;
            $stage->name = $name;
            $stage->description = $description ?? $templateStage?->description;
            $stage->sequence = $targetSeq;
            $stage->is_optional = $templateStage?->is_optional ?? false;
            $stage->color = $templateStage?->color ?? 'forest';
            $stage->is_terminal = false;
            $stage->state = $state;
            $stage->started_at = $startedAt;
            $stage->notes = $notes;
            $stage->updated_by = $actor->id;
            $stage->save();

            $history = new WorkOrderStageHistory;
            $history->work_order_id = $order->id;
            $history->work_order_stage_id = $stage->id;
            $history->from_state = null;
            $history->to_state = $state;
            $history->notes = $notes ?? 'Stage added to work order';
            $history->actor_id = $actor->id;
            $history->save();

            $this->audit->log(
                action: 'work_order.stage_added',
                subject: $order,
                newValues: ['stage' => $stage->name, 'sequence' => $targetSeq],
                actor: $actor,
                portal: $actor->portal,
            );

            return $stage;
        });
    }

    public function deleteStage(WorkOrderStage $stage, User $actor): void
    {
        DB::transaction(function () use ($stage, $actor) {
            $stage->load('workOrder');
            $order = $stage->workOrder;
            $deletedSequence = $stage->sequence;
            $stageName = $stage->name;

            $stage->history()->delete();
            $stage->delete();

            // Re-sequence subsequent stages down by 1
            $subsequent = WorkOrderStage::query()
                ->where('work_order_id', $order->id)
                ->where('sequence', '>', $deletedSequence)
                ->orderBy('sequence')
                ->get();

            foreach ($subsequent as $sub) {
                $sub->sequence = $sub->sequence - 1;
                $sub->save();
            }

            // If there are no in-progress stages, make the first pending one in-progress
            if (! $order->stages()->where('state', StageState::InProgress)->exists()) {
                $firstPending = $order->stages()->where('state', StageState::Pending)->orderBy('sequence')->first();
                if ($firstPending) {
                    $firstPending->state = StageState::InProgress;
                    $firstPending->started_at = $firstPending->started_at ?? now();
                    $firstPending->save();

                    $promotedHistory = new WorkOrderStageHistory;
                    $promotedHistory->work_order_id = $order->id;
                    $promotedHistory->work_order_stage_id = $firstPending->id;
                    $promotedHistory->from_state = StageState::Pending;
                    $promotedHistory->to_state = StageState::InProgress;
                    $promotedHistory->notes = 'Activated automatically after deleting stage: '.$stageName;
                    $promotedHistory->actor_id = $actor->id;
                    $promotedHistory->save();
                }
            }

            $this->audit->log(
                action: 'work_order.stage_deleted',
                subject: $order,
                oldValues: ['stage' => $stageName, 'sequence' => $deletedSequence],
                actor: $actor,
                portal: $actor->portal,
            );
        });
    }
}
