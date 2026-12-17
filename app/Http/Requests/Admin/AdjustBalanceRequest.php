<?php

namespace App\Http\Requests\Admin;

use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;

class AdjustBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller checks the policy
    }

    public function rules(): array
    {
        return [
            /**
             * KES to add to what the tenant owes (positive) or take off it (negative, at most what they owe). Not 0.
             *
             * @example 2500
             */
            'amount' => ['required', 'decimal:0,2', 'min:-9999999999', 'max:9999999999'],
            /** Why (kept in the history; the tenant never sees it). */
            'reason' => ['required', 'string', 'max:500'],
            /**
             * Optional note the tenant sees on their next bill, under the arrears (additions only; ignored when taking off).
             *
             * @example Water arrears for Aug 2026
             */
            'bill_note' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function amount(): string
    {
        return Money::fromCents(Money::toCents((string) $this->input('amount')));
    }
}
