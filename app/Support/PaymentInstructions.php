<?php

namespace App\Support;

/**
 * A property's payment details (properties.payment_details) as the tenant of one unit reads them: the only place
 * that words them and fills in the house number, so the bill email, PDF, portal and admin bill always agree.
 * Read live, never frozen on a bill: an old bill must not send money to a closed paybill.
 *
 * Stored shape (methods not used are left out):
 *   paybill: {number, account: "house"|"fixed", account_number?}   till: {number, name?}
 *   phone: {number (E.164), name?}   bank: {bank, branch?, account_name, account_number}   note
 */
final class PaymentInstructions
{
    /** Paybill account number = the tenant's house number, or one number for everyone. */
    public const ACCOUNT_HOUSE = 'house';

    public const ACCOUNT_FIXED = 'fixed';

    /**
     * @param  array<string, mixed>|null  $details
     * @return array{methods: list<array{key: string, title: string, lines: list<array{label: string, value: string, copy: bool}>}>, note: string|null}|null null when nothing is set
     */
    public static function for(?array $details, ?string $unitNumber): ?array
    {
        $methods = [];

        if ($paybill = $details['paybill'] ?? null) {
            $account = $paybill['account'] === self::ACCOUNT_HOUSE ? $unitNumber : ($paybill['account_number'] ?? null);
            $methods[] = self::method('paybill', 'M-Pesa Paybill', [
                ['Paybill number', $paybill['number'], true],
                ['Account number', $account, true],
            ]);
        }

        if ($till = $details['till'] ?? null) {
            $methods[] = self::method('till', 'M-Pesa Till (Buy Goods)', [
                ['Till number', $till['number'], true],
                ['Name', $till['name'] ?? null, false],
            ]);
        }

        if ($phone = $details['phone'] ?? null) {
            $methods[] = self::method('phone', 'M-Pesa Send Money', [
                // +254712345678 → 0712345678, as typed into M-Pesa.
                ['Phone number', preg_replace('/^\+254/', '0', $phone['number']), true],
                ['Name', $phone['name'] ?? null, false],
            ]);
        }

        if ($bank = $details['bank'] ?? null) {
            $methods[] = self::method('bank', 'Bank transfer', [
                ['Bank', $bank['bank'], false],
                ['Branch', $bank['branch'] ?? null, false],
                ['Account name', $bank['account_name'], false],
                ['Account number', $bank['account_number'], true],
            ]);
        }

        $note = $details['note'] ?? null;

        return $methods === [] && $note === null ? null : ['methods' => $methods, 'note' => $note];
    }

    /**
     * The first way to pay on one line, for an SMS: "Pay by M-Pesa Paybill 123456, account 7-7". Null when nothing is set.
     *
     * @param  array<string, mixed>|null  $details
     */
    public static function short(?array $details, ?string $unitNumber): ?string
    {
        $method = self::for($details, $unitNumber)['methods'][0] ?? null;

        if (! $method) {
            return null;
        }

        $text = 'Pay by '.$method['title'];

        foreach ($method['lines'] as $line) {
            $text .= match ($line['label']) {
                'Account number' => ", account {$line['value']}",
                'Name', 'Account name' => " ({$line['value']})",
                'Bank', 'Branch' => ", {$line['value']}",
                default => " {$line['value']}",
            };
        }

        return $text;
    }

    /**
     * @param  list<array{0: string, 1: string|null, 2: bool}>  $lines  label, value, can be copied; empty values are left out
     * @return array{key: string, title: string, lines: list<array{label: string, value: string, copy: bool}>}
     */
    private static function method(string $key, string $title, array $lines): array
    {
        return ['key' => $key, 'title' => $title, 'lines' => array_values(array_map(
            fn (array $line) => ['label' => $line[0], 'value' => (string) $line[1], 'copy' => $line[2]],
            array_filter($lines, fn (array $line) => $line[1] !== null && $line[1] !== ''),
        ))];
    }
}
