<?php

namespace App\Events\Commands;

use App\Enums\NotificationChannel;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Intent: a super admin turns WhatsApp / SMS off (or back on) for a landlord; while off, the landlord can't turn it on.
 * Handled by HandleAccountMessagingBlockRequested.
 */
class AccountMessagingBlockRequested
{
    use Dispatchable;

    public function __construct(
        public readonly int $accountId,
        public readonly NotificationChannel $channel,
        public readonly bool $enabled,
        public readonly ?int $userId = null,
    ) {}
}
