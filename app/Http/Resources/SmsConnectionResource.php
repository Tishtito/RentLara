<?php

namespace App\Http\Resources;

use App\Models\SmsConnection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never exposes the API key.
 *
 * @mixin SmsConnection
 */
class SmsConnectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->status,
            'username' => $this->username,
            /** Null = Africa's Talking's default sender. */
            'sender_id' => $this->sender_id,
            /** True for the "sandbox" username (messages only reach AT's simulator). */
            'sandbox' => $this->isSandbox(),
            /**
             * Your Africa's Talking balance at the last check (connecting or saving again).
             *
             * @example KES 1234.5000
             */
            'balance' => $this->balance,
            'verified_at' => $this->verified_at,
            /** Paste into Africa's Talking: SMS → SMS Callback URLs → Delivery Reports. */
            'delivery_report_url' => route('webhooks.sms', [$this->account->slug, $this->webhook_token]),
        ];
    }
}
