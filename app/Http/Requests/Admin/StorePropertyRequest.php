<?php

namespace App\Http\Requests\Admin;

use App\Data\PropertyData;
use App\Enums\UserRole;
use App\Models\Property;
use App\Models\User;
use App\Support\CurrentAccount;
use App\Support\PaymentInstructions;
use App\Support\Phone;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create (POST) or edit (PUT /properties/{property}) a property. */
class StorePropertyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller checks the policy
    }

    protected function prepareForValidation(): void
    {
        $details = $this->input('payment_details');
        if (! is_array($details)) {
            return;
        }
        // "522 533" → "522533"
        foreach (['paybill', 'till'] as $method) {
            if (is_array($details[$method] ?? null) && is_scalar($details[$method]['number'] ?? null)) {
                $details[$method]['number'] = preg_replace('/\s+/', '', (string) $details[$method]['number']);
            }
        }
        $this->merge(['payment_details' => $details]);
    }

    /** Add a property (POST) or edit one (PUT: fields you leave out keep their value). */
    public function rules(): array
    {
        return [
            /** @example Kikuyu Court */
            'name' => ['required', 'string', 'max:120'],
            /**
             * Short code used in unit labels and M-Pesa account numbers.
             *
             * @example KC
             */
            'code' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            /** @example Kikuyu */
            'town' => ['nullable', 'string', 'max:120'],
            /** @example Kiambu */
            'county' => ['nullable', 'string', 'max:120'],
            /** A staff member of this account who looks after the property (they see it even without "properties.view_all"). */
            'caretaker_id' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail) {
                $ok = User::query()
                    ->whereKey((int) $value)
                    ->where('account_id', app(CurrentAccount::class)->id())
                    ->where('role', UserRole::Staff)
                    ->exists();
                if (! $ok) {
                    $fail('Choose someone from your team.');
                }
            }],
            'status' => ['sometimes', 'in:active,inactive'],
            'notes' => ['nullable', 'string', 'max:2000'],
            /**
             * Day of the month (1–28) this property's units bill on; null = the account's billing day. Units can
             * have their own. Changing it moves running leases to the first new billing day on or after their
             * next bill, and that bill also charges the days in between.
             *
             * @example 20
             */
            'billing_day' => ['nullable', 'integer', 'between:1,28'],
            /**
             * How tenants pay, shown on bills (email + PDF) and in the tenant portal: any of `paybill`, `till`,
             * `phone` and `bank`, plus a `note`. Sent as a whole: a method left out is removed, null clears everything.
             */
            'payment_details' => ['nullable', 'array'],
            'payment_details.paybill' => ['nullable', 'array'],
            /** @example 522533 */
            'payment_details.paybill.number' => ['required_with:payment_details.paybill', 'nullable', 'regex:/^\d{5,7}$/'],
            /** `house` = each tenant's own house number (filled in on their bill); `fixed` = `account_number` for everyone. */
            'payment_details.paybill.account' => ['required_with:payment_details.paybill', 'nullable', Rule::in([PaymentInstructions::ACCOUNT_HOUSE, PaymentInstructions::ACCOUNT_FIXED])],
            'payment_details.paybill.account_number' => ['required_if:payment_details.paybill.account,fixed', 'nullable', 'string', 'max:40'],
            'payment_details.till' => ['nullable', 'array'],
            /** @example 832910 */
            'payment_details.till.number' => ['required_with:payment_details.till', 'nullable', 'regex:/^\d{5,8}$/'],
            /** The name M-Pesa shows, so tenants can check it. */
            'payment_details.till.name' => ['nullable', 'string', 'max:120'],
            'payment_details.phone' => ['nullable', 'array'],
            /** @example 0712 345 678 */
            'payment_details.phone.number' => ['required_with:payment_details.phone', 'nullable', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail) {
                if (! Phone::toE164((string) $value)) {
                    $fail('Enter a Kenyan mobile number, e.g. 0712 345 678.');
                }
            }],
            'payment_details.phone.name' => ['nullable', 'string', 'max:120'],
            'payment_details.bank' => ['nullable', 'array'],
            /** @example KCB */
            'payment_details.bank.bank' => ['required_with:payment_details.bank', 'nullable', 'string', 'max:120'],
            'payment_details.bank.branch' => ['nullable', 'string', 'max:120'],
            'payment_details.bank.account_name' => ['required_with:payment_details.bank', 'nullable', 'string', 'max:120'],
            'payment_details.bank.account_number' => ['required_with:payment_details.bank', 'nullable', 'string', 'max:40'],
            /** Anything else tenants should know, e.g. who to send the M-Pesa message to. */
            'payment_details.note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'billing_day.between' => 'Choose a day from 1 to 28 (it must exist in every month).',
            'payment_details.paybill.number.required_with' => 'Enter the paybill number.',
            'payment_details.paybill.number.regex' => 'A paybill number has 5 to 7 digits.',
            'payment_details.paybill.account.required_with' => 'Choose which account number tenants use.',
            'payment_details.paybill.account_number.required_if' => 'Enter the account number tenants should use.',
            'payment_details.till.number.required_with' => 'Enter the till number.',
            'payment_details.till.number.regex' => 'A till number has 5 to 8 digits.',
            'payment_details.phone.number.required_with' => 'Enter the phone number.',
            'payment_details.bank.bank.required_with' => 'Enter the bank\'s name.',
            'payment_details.bank.account_name.required_with' => 'Enter the account name.',
            'payment_details.bank.account_number.required_with' => 'Enter the account number.',
        ];
    }

    /**
     * On edit (`$property` given), fields the request leaves out keep their current value; send a field as
     * null / empty to clear it.
     */
    public function toData(?Property $property = null): PropertyData
    {
        $keep = fn (string $key, mixed $current) => $property && ! $this->has($key) ? $current : $this->input($key);
        $caretaker = $keep('caretaker_id', $property?->caretaker_id);

        return new PropertyData(
            name: trim((string) $this->input('name')),
            code: $keep('code', $property?->code),
            address: $keep('address', $property?->address),
            town: $keep('town', $property?->town),
            county: $keep('county', $property?->county),
            caretakerId: $caretaker === null || $caretaker === '' ? null : (int) $caretaker,
            status: $keep('status', $property?->status) ?? 'active',
            notes: $keep('notes', $property?->notes),
            propertyId: $property?->id,
            billingDay: ($day = $keep('billing_day', $property?->billing_day)) === null || $day === '' ? null : (int) $day,
            paymentDetails: $property && ! $this->has('payment_details') ? $property->payment_details : $this->paymentDetails(),
        );
    }

    /** Only the known fields, trimmed, without empty ones; null when nothing is set. */
    private function paymentDetails(): ?array
    {
        $fields = fn (string $method, array $keys): array => collect($keys)
            ->mapWithKeys(fn (string $key) => [$key => trim((string) $this->input("payment_details.{$method}.{$key}"))])
            ->reject(fn (string $value) => $value === '')
            ->all();

        $paybill = $fields('paybill', ['number', 'account', 'account_number']);
        if (($paybill['account'] ?? null) === PaymentInstructions::ACCOUNT_HOUSE) {
            unset($paybill['account_number']);
        }
        $phone = $fields('phone', ['number', 'name']);
        if (isset($phone['number'])) {
            $phone['number'] = Phone::toE164($phone['number']);
        }

        return array_filter([
            'paybill' => $paybill,
            'till' => $fields('till', ['number', 'name']),
            'phone' => $phone,
            'bank' => $fields('bank', ['bank', 'branch', 'account_name', 'account_number']),
            'note' => trim((string) $this->input('payment_details.note')),
        ]) ?: null;
    }
}
