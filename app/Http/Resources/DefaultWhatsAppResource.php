<?php

namespace App\Http\Resources;

use App\Models\PlatformWhatsAppConnection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Rentflow's default WhatsApp number. Never exposes the access token or app secret.
 *
 * @mixin PlatformWhatsAppConnection
 */
class DefaultWhatsAppResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->status,
            'phone_number_id' => $this->phone_number_id,
            'business_account_id' => $this->business_account_id,
            'display_phone_number' => $this->display_phone_number,
            'verified_name' => $this->verified_name,
            'template_name' => $this->template_name,
            'invitation_template_name' => $this->invitation_template_name ?: config('whatsapp.invitation_template.name'),
            'receipt_template_name' => $this->receipt_template_name ?: config('whatsapp.receipt_template.name'),
            'template_language' => $this->template_language,
            'verified_at' => $this->verified_at,
            /** Paste into the default Meta app: WhatsApp → Configuration → Webhook → Callback URL. */
            'webhook_url' => route('webhooks.platform.whatsapp'),
            'webhook_verify_token' => $this->webhook_verify_token,
        ];
    }
}
