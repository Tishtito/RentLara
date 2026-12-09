<?php

namespace App\Support;

/** WhatsApp prices are fractions of a cent: add them up as whole millionths of a dollar. */
final class UsdMicros
{
    public static function from(string|int|float|null $amount): int
    {
        return (int) round((float) $amount * 1_000_000);
    }

    /** 380000 → "0.380000" */
    public static function toString(int $micros): string
    {
        return ($micros < 0 ? '-' : '').intdiv(abs($micros), 1_000_000).'.'.str_pad((string) (abs($micros) % 1_000_000), 6, '0', STR_PAD_LEFT);
    }
}
