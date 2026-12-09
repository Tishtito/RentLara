<?php

namespace App\Services\Messaging;

use App\Models\WhatsAppPrice;
use App\Support\UsageMonth;
use App\Support\UsdMicros;

/** Meta's price per WhatsApp message, kept by super admins. A new price applies from its date; older ones stay. */
class WhatsAppPrices
{
    public const CATEGORIES = ['utility', 'marketing'];

    /** Same category and date again = a correction. */
    public function set(string $category, string $price, string $effectiveFrom): void
    {
        WhatsAppPrice::query()->updateOrCreate(
            ['category' => $category, 'effective_from' => $effectiveFrom],
            ['price_usd' => $price],
        );
    }

    /** @return list<array{category: string, current: string|null, history: list<array{price: string, effective_from: string}>}> */
    public function all(): array
    {
        $today = now(UsageMonth::TIMEZONE)->toDateString();
        $prices = $this->byCategory();

        return array_map(fn (string $category) => [
            'category' => $category,
            'current' => isset($prices[$category]) ? UsdMicros::toString($this->on($prices, $category, $today)) : null,
            'history' => array_reverse(array_map(
                fn (array $p) => ['price' => UsdMicros::toString($p['micros']), 'effective_from' => $p['from']],
                $prices[$category] ?? [],
            )),
        ], self::CATEGORIES);
    }

    /** @return array<string, list<array{from: string, micros: int}>> oldest first */
    public function byCategory(): array
    {
        return WhatsAppPrice::query()->orderBy('effective_from')->get()
            ->groupBy('category')
            ->map(fn ($rows) => $rows->map(fn ($p) => ['from' => substr($p->effective_from, 0, 10), 'micros' => UsdMicros::from($p->price_usd)])->values()->all())
            ->all();
    }

    /**
     * Price of one message on a date. Categories without a price (or not told by Meta) cost the same as utility,
     * which is all Rentflow sends; before the first price, the first price.
     */
    public function on(array $prices, ?string $category, string $date): int
    {
        $list = $prices[$category] ?? $prices['utility'] ?? [];
        $price = $list[0]['micros'] ?? 0;

        foreach ($list as $p) {
            if ($p['from'] <= $date) {
                $price = $p['micros'];
            }
        }

        return $price;
    }
}
