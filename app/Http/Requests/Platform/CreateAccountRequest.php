<?php

namespace App\Http\Requests\Platform;

use App\Data\CreateAccountData;
use App\Support\Phone;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class CreateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // super admins only (route middleware)
    }

    public function rules(): array
    {
        $phone = function (string $attribute, mixed $value, Closure $fail) {
            if ($value && ! Phone::toE164((string) $value)) {
                $fail('Enter a Kenyan mobile number, e.g. 0712 345 678.');
            }
        };

        return [
            /** @example Ochieng Rentals */
            'business_name' => ['required', 'string', 'max:120'],
            /** The account's contact email (defaults to the owner's). */
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20', $phone],
            /** @example Tom Ochieng */
            'owner_name' => ['required', 'string', 'max:120'],
            /**
             * The owner's login; the "set up your login" email goes here.
             *
             * @example tom@example.com
             */
            'owner_email' => ['required', 'email', 'max:255'],
            'owner_phone' => ['nullable', 'string', 'max:20', $phone],
            /** Subscription price in KES, paid from today. Leave out (with the months) for a free trial. */
            'subscription_price' => ['nullable', 'required_with:subscription_months', 'decimal:0,2', 'min:0', 'max:9999999999'],
            /** How many months that covers. */
            'subscription_months' => ['nullable', 'required_with:subscription_price', 'integer', 'between:1,36'],
        ];
    }

    public function toData(): CreateAccountData
    {
        return new CreateAccountData(
            businessName: (string) $this->input('business_name'),
            email: $this->input('email'),
            phone: $this->filled('phone') ? Phone::toE164((string) $this->input('phone')) : null,
            ownerName: (string) $this->input('owner_name'),
            ownerEmail: (string) $this->input('owner_email'),
            ownerPhone: $this->filled('owner_phone') ? Phone::toE164((string) $this->input('owner_phone')) : null,
            subscriptionPrice: $this->filled('subscription_price') ? (string) $this->input('subscription_price') : null,
            subscriptionMonths: $this->filled('subscription_months') ? $this->integer('subscription_months') : null,
            createdBy: $this->user()->id,
        );
    }
}
