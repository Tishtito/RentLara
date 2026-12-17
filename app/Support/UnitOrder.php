<?php

namespace App\Support;

use App\Models\Unit;
use Illuminate\Support\Collection;

/**
 * Units in the order people read their names: A1, A2 … A9, A10 (not A1, A10, A2), blocks kept together
 * (A1, A10, B1, B2), case ignored. One order for the units list and the meter setup page.
 */
final class UnitOrder
{
    /**
     * @template T of Collection<int, Unit>
     *
     * @param  T  $units
     * @return T
     */
    public static function sort(Collection $units): Collection
    {
        return $units->sortBy('unit_number', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }
}
