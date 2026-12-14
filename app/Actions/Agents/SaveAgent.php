<?php

namespace App\Actions\Agents;

use App\Enums\RecordStatus;
use App\Models\Agent;
use App\Models\User;
use App\Services\Audit\AuditDiff;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

class SaveAgent
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(array $attributes, User $actor, ?Agent $agent = null, ?RecordStatus $status = null): Agent
    {
        $agent ??= new Agent;

        return DB::transaction(function () use ($attributes, $actor, $agent, $status) {
            $before = $agent->exists ? $agent->auditSnapshot() : null;
            $creating = ! $agent->exists;

            $agent->fill($attributes);

            if ($creating) {
                $agent->created_by = $actor->id;
                $agent->status = $status ?? RecordStatus::Active;
            } elseif ($status !== null) {
                $agent->status = $status;
            }

            if (! $creating && ! $agent->isDirty()) {
                return $agent;
            }

            $agent->updated_by = $actor->id;
            $agent->save();

            $after = $agent->fresh()->auditSnapshot();
            [$oldValues, $newValues] = $before === null ? [[], $after] : AuditDiff::changed($before, $after);

            if ($oldValues !== [] || $newValues !== []) {
                $this->audit->log(
                    action: $creating ? 'agent.created' : 'agent.updated',
                    subject: $agent,
                    oldValues: $oldValues,
                    newValues: $newValues,
                    actor: $actor,
                    portal: $actor->portal,
                );
            }

            return $agent;
        });
    }
}
