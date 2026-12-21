<?php

namespace App\Listeners;

use App\Events\Commands\SmsStatusesReceived;
use App\Services\Notifications\NotificationDeliveryService;
use App\Support\CurrentAccount;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Queued: Africa's Talking only needs a quick 200 from the webhook; the report is applied afterwards. */
class HandleSmsStatusesReceived implements ShouldQueue
{
    public function __construct(
        private CurrentAccount $context,
        private NotificationDeliveryService $deliveries,
    ) {}

    public function handle(SmsStatusesReceived $event): void
    {
        // Scoped to the webhook's landlord: a report can only ever match that landlord's deliveries.
        $this->context->actingAs($event->accountId, function () use ($event) {
            foreach ($event->statuses as $status) {
                $this->deliveries->applySmsStatus($status);
            }
        });
    }
}
