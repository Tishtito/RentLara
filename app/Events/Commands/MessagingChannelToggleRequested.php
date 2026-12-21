<?php

namespace App\Events\Commands;

use App\Enums\NotificationChannel;
use Illuminate\Foundation\Events\Dispatchable;

/** Intent: a landlord turns WhatsApp / SMS on or off for their account. Handled by HandleMessagingChannelToggleRequested. */
class MessagingChannelToggleRequested
{
    use Dispatchable;

    public function __construct(
        public readonly int $accountId,
        public readonly NotificationChannel $channel,
        public readonly bool $enabled,
    ) {}
}
