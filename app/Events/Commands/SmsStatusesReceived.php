<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: apply a delivery report Africa's Talking sent to a landlord's webhook. Handled by HandleSmsStatusesReceived. */
class SmsStatusesReceived
{
    use Dispatchable;

    /** @param  list<array<string, mixed>>  $statuses  AT delivery reports: id, status, failureReason… */
    public function __construct(
        public readonly int $accountId,
        public readonly array $statuses,
    ) {}
}
