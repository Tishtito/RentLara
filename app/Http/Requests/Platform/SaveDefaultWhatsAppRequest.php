<?php

namespace App\Http\Requests\Platform;

use App\Data\ConnectWhatsAppData;
use App\Http\Requests\Admin\StoreWhatsAppConnectionRequest;
use App\Models\PlatformWhatsAppConnection;
use Illuminate\Foundation\Http\FormRequest;

/** Rentflow's default WhatsApp number: the same fields as a landlord's own. */
class SaveDefaultWhatsAppRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return StoreWhatsAppConnectionRequest::fields(PlatformWhatsAppConnection::query()->exists());
    }

    public function toData(): ConnectWhatsAppData
    {
        return new ConnectWhatsAppData(
            accountId: null,
            phoneNumberId: $this->input('phone_number_id'),
            businessAccountId: $this->input('business_account_id'),
            accessToken: $this->input('access_token') ?: null,
            appSecret: $this->input('app_secret') ?: null,
            templateName: $this->input('template_name') ?: null,
            templateLanguage: $this->input('template_language') ?: null,
            invitationTemplateName: $this->input('invitation_template_name') ?: null,
            receiptTemplateName: $this->input('receipt_template_name') ?: null,
        );
    }
}
