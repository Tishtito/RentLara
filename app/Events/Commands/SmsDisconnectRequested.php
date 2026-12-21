<?php

namespace App\Events\Commands;

use Illuminate\Foundation\Events\Dispatchable;

/** Intent: stop sending SMS for a landlord. Handled by HandleSmsDisconnectRequested. */
class SmsDisconnectRequested
{
    use Dispatchable;

    /** @param  int|null  $accountId  null = Rentflow's default account */
    public function __construct(public readonly ?int $accountId) {}
}
