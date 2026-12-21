<?php

namespace App\Listeners;

use App\Events\Commands\MessagingChannelToggleRequested;
use App\Services\Messaging\Senders;

/** Sync, so turning on a channel Rentflow has turned off comes back as a 422. */
class HandleMessagingChannelToggleRequested
{
    public function __construct(private Senders $senders) {}

    public function handle(MessagingChannelToggleRequested $event): void
    {
        $this->senders->setEnabled($event->accountId, $event->channel, $event->enabled);
    }
}
