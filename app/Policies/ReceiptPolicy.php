<?php

namespace App\Policies;

use App\Models\Receipt;
use App\Models\User;

class ReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('invoices.view') || $user->hasPermission('payments.view');
    }

    public function view(User $user, Receipt $receipt): bool
    {
        return $user->hasPermission('invoices.view') || $user->hasPermission('payments.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('invoices.manage') || $user->hasPermission('payments.manage');
    }

    public function delete(User $user, Receipt $receipt): bool
    {
        // Financial receipts must not be hard-deleted; structured reversal is deferred to Phase 3.5.
        return false;
    }
}
