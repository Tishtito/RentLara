<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/** Messages to tenants. Which properties' messages: FailedMessages (Visibility). Super admins pass via Gate::before. */
class NotificationDeliveryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::InvoicesView->value);
    }

    /** Resend or dismiss. */
    public function manage(User $user): bool
    {
        return $user->can(Permission::InvoicesManage->value);
    }
}
