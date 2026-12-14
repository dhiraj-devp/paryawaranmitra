<?php

namespace App\Actions\Filing;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderTask;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

class SaveWorkOrderTask
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(WorkOrder $workOrder, array $attributes, User $actor, ?WorkOrderTask $task = null): WorkOrderTask
    {
        return DB::transaction(function () use ($workOrder, $attributes, $actor, $task) {
            $creating = $task === null;
            $task ??= new WorkOrderTask;
            $task->work_order_id = $workOrder->id;
            $task->work_order_stage_id = $attributes['work_order_stage_id'] ?? $task->work_order_stage_id;
            $task->title = $attributes['title'] ?? $task->title;
            $task->description = $attributes['description'] ?? $task->description;
            $task->assigned_to = array_key_exists('assigned_to', $attributes) ? $attributes['assigned_to'] : $task->assigned_to;
            $task->due_at = array_key_exists('due_at', $attributes) ? (filled($attributes['due_at']) ? $attributes['due_at'] : null) : $task->due_at;
            $task->priority = isset($attributes['priority']) ? ($attributes['priority'] instanceof TaskPriority ? $attributes['priority'] : TaskPriority::from($attributes['priority'])) : ($task->priority ?? TaskPriority::Medium);
            $task->notes = $attributes['notes'] ?? $task->notes;

            $status = isset($attributes['status']) ? ($attributes['status'] instanceof TaskStatus ? $attributes['status'] : TaskStatus::from($attributes['status'])) : ($task->status ?? TaskStatus::Todo);
            $task->status = $status;

            if ($creating) {
                $task->created_by = $actor->id;
            }

            if ($status === TaskStatus::Completed) {
                $task->completed_at = $task->completed_at ?? now();
                $task->completed_by = $task->completed_by ?? $actor->id;
            } else {
                $task->completed_at = null;
                $task->completed_by = null;
            }

            $task->save();

            $this->audit->log(
                action: $creating ? 'work_order.task_created' : 'work_order.task_updated',
                subject: $workOrder,
                newValues: [
                    'task_id' => $task->id,
                    'title' => $task->title,
                    'status' => $task->status->value,
                    'assigned_to' => $task->assigned_to,
                ],
                actor: $actor,
                portal: $actor->portal,
            );

            return $task;
        });
    }

    public function delete(WorkOrderTask $task, User $actor): void
    {
        DB::transaction(function () use ($task, $actor) {
            $this->audit->log(
                action: 'work_order.task_deleted',
                subject: $task->workOrder,
                oldValues: ['task_id' => $task->id, 'title' => $task->title],
                actor: $actor,
                portal: $actor->portal,
            );
            $task->delete();
        });
    }
}
