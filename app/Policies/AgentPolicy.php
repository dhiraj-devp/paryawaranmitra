<?php

namespace App\Policies;

use App\Models\Agent;
use App\Models\User;

class AgentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('agents.view') || $user->hasPermission('clients.view');
    }

    public function view(User $user, Agent $agent): bool
    {
        return $user->hasPermission('agents.view') || $user->hasPermission('clients.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('agents.manage');
    }

    public function update(User $user, Agent $agent): bool
    {
        return $user->hasPermission('agents.manage');
    }

    public function delete(User $user, Agent $agent): bool
    {
        return $user->hasPermission('agents.manage');
    }
}
