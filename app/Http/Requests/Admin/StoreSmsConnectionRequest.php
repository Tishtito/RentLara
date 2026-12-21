<?php

namespace App\Http\Requests\Admin;

use App\Data\ConnectSmsData;
use App\Models\SmsConnection;
use App\Support\CurrentAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreSmsConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return self::fields(SmsConnection::query()->exists());
    }

    /** Shared with Rentflow's default account. The API key can be left out once stored, to keep it. */
    public static function fields(bool $stored): array
    {
        $required = $stored ? 'nullable' : 'required';

        return [
            /**
             * The Africa's Talking app's username (not your login email). Use `sandbox` to test with AT's simulator.
             *
             * @example kimsproperties
             */
            'username' => ['required', 'string', 'max:100'],
            /** The app's API key (Settings → API Key in the Africa's Talking dashboard). */
            'api_key' => [$required, 'string', 'max:255'],
            /**
             * Your approved sender ID or short code, shown to tenants as the sender. Leave empty to use Africa's Talking's default.
             *
             * @example KIMSPROP
             */
            'sender_id' => ['nullable', 'string', 'max:20'],
        ];
    }

    /** A super admin must pick a landlord with X-Account-Id. */
    public function after(): array
    {
        return [function (Validator $validator) {
            if (! app(CurrentAccount::class)->has()) {
                $validator->errors()->add('account', 'Choose an account with the X-Account-Id header.');
            }
        }];
    }

    /** AT's test app is always "sandbox"; people type "Sandbox" as the dashboard shows it. */
    public static function username(string $username): string
    {
        return strcasecmp(trim($username), 'sandbox') === 0 ? 'sandbox' : trim($username);
    }

    public function toData(): ConnectSmsData
    {
        return new ConnectSmsData(
            accountId: app(CurrentAccount::class)->id(),
            username: self::username($this->input('username')),
            apiKey: $this->input('api_key') ?: null,
            senderId: trim((string) $this->input('sender_id')) ?: null,
        );
    }
}
