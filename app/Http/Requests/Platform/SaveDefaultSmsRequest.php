<?php

namespace App\Http\Requests\Platform;

use App\Data\ConnectSmsData;
use App\Http\Requests\Admin\StoreSmsConnectionRequest;
use App\Models\PlatformSmsConnection;
use Illuminate\Foundation\Http\FormRequest;

/** Rentflow's default Africa's Talking account: the same fields as a landlord's own. */
class SaveDefaultSmsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return StoreSmsConnectionRequest::fields(PlatformSmsConnection::query()->exists());
    }

    public function toData(): ConnectSmsData
    {
        return new ConnectSmsData(
            accountId: null,
            username: StoreSmsConnectionRequest::username($this->input('username')),
            apiKey: $this->input('api_key') ?: null,
            senderId: trim((string) $this->input('sender_id')) ?: null,
        );
    }
}
