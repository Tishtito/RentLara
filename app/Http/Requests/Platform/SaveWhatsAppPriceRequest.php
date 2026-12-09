<?php

namespace App\Http\Requests\Platform;

use App\Services\Messaging\WhatsAppPrices;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveWhatsAppPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // super admins only (route middleware)
    }

    public function rules(): array
    {
        return [
            /** utility or marketing */
            'category' => ['required', Rule::in(WhatsAppPrices::CATEGORIES)],
            /**
             * US dollars per message.
             *
             * @example 0.004
             */
            'price' => ['required', 'decimal:0,6', 'min:0', 'max:10'],
            /** First day (Nairobi) it applies. The same date again replaces that price. */
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:2020-01-01'],
        ];
    }
}
