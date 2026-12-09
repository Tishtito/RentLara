<?php

namespace App\Http\Requests\Platform;

use App\Data\SubscriptionData;
use Illuminate\Foundation\Http\FormRequest;

class SaveSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // super admins only (route middleware)
    }

    public function rules(): array
    {
        return [
            /**
             * Price per period in KES; 0 = free. May be left out for a trial.
             *
             * @example 5000
             */
            'price' => ['nullable', 'required_unless:is_trial,true,1', 'decimal:0,2', 'min:0', 'max:9999999999'],
            /** Length of a period in months. */
            'period_months' => ['required', 'integer', 'between:1,36'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            /** Last day covered. */
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            /** Days of full access after the end date. */
            'grace_days' => ['required', 'integer', 'between:0,365'],
            'is_trial' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return ['price.required_unless' => 'Enter a price (0 if it\'s free).', 'ends_on.after_or_equal' => 'The end date must be on or after the start date.'];
    }

    public function toData(int $accountId): SubscriptionData
    {
        return new SubscriptionData(
            accountId: $accountId,
            price: $this->filled('price') ? (string) $this->input('price') : null,
            periodMonths: $this->integer('period_months'),
            startsOn: (string) $this->input('starts_on'),
            endsOn: (string) $this->input('ends_on'),
            graceDays: $this->integer('grace_days'),
            isTrial: $this->boolean('is_trial'),
            note: $this->input('note'),
            createdBy: $this->user()->id,
        );
    }
}
