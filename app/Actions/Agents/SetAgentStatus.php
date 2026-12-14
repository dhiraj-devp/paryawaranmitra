<?php

namespace App\Actions\Agents;

use App\Enums\RecordStatus;
use App\Models\Agent;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

class SetAgentStatus
{
    public function __construct(private AuditLogger $audit) {}

    public function execute(Agent $agent, RecordStatus $status, User $actor): Agent
    {
        if ($agent->status === $status) {
            return $agent;
        }

        return DB::transaction(function () use ($agent, $status, $actor) {
            $previous = $agent->status?->value;
            $agent->status = $status;
            $agent->updated_by = $actor->id;
            $agent->save();

            $this->audit->log(
                action: 'agent.status_changed',
                subject: $agent,
                oldValues: ['status' => $previous],
                newValues: ['status' => $status->value],
                actor: $actor,
                portal: $actor->portal,
            );

            return $agent;
        });
    }
}
