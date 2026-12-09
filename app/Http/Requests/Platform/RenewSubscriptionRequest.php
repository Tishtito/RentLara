<?php

namespace App\Http\Requests\Platform;

use App\Data\SubscriptionRenewalData;
use Illuminate\Foundation\Http\FormRequest;

class RenewSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // super admins only (route middleware)
    }

    public function rules(): array
    {
        return [
            /**
             * What the landlord paid for this period, in KES.
             *
             * @example 5000
             */
            'price' => ['required', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            /** Last day covered. */
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            /** The current end date, so the same renewal can't go through twice. */
            'expected_ends_on' => ['required', 'date_format:Y-m-d'],
            /** Payment reference, e.g. an M-Pesa code. */
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return ['ends_on.after_or_equal' => 'The end date must be on or after the start date.'];
    }

    public function toData(int $accountId): SubscriptionRenewalData
    {
        return new SubscriptionRenewalData(
            accountId: $accountId,
            price: (string) $this->input('price'),
            startsOn: (string) $this->input('starts_on'),
            endsOn: (string) $this->input('ends_on'),
            expectedEndsOn: (string) $this->input('expected_ends_on'),
            reference: $this->input('reference'),
            note: $this->input('note'),
            createdBy: $this->user()->id,
        );
    }
}
