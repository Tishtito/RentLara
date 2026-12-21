<?php

namespace App\Http\Resources;

use App\Models\PlatformSmsConnection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Rentflow's default Africa's Talking account. Never exposes the API key.
 *
 * @mixin PlatformSmsConnection
 */
class DefaultSmsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->status,
            'username' => $this->username,
            'sender_id' => $this->sender_id,
            'sandbox' => $this->isSandbox(),
            'balance' => $this->balance,
            'verified_at' => $this->verified_at,
            /** Paste into Africa's Talking: SMS → SMS Callback URLs → Delivery Reports. */
            'delivery_report_url' => route('webhooks.platform.sms', $this->webhook_token),
        ];
    }
}
