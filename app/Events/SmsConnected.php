<?php

namespace App\Events;

use App\Models\SmsConnection;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** A landlord's Africa's Talking account was connected (SMS). */
class SmsConnected implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly SmsConnection $connection,
    ) {}
}
