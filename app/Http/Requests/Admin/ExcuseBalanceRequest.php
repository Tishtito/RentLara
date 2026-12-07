<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ExcuseBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller checks the policy
    }

    public function rules(): array
    {
        return [
            /**
             * How much to excuse, in KES: at most what the tenant owes.
             *
             * @example 3000
             */
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            /** Why (kept in the history; the tenant never sees it). */
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    public function amount(): string
    {
        return number_format((float) $this->input('amount'), 2, '.', '');
    }
}
