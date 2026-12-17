<?php

namespace Tests\Unit;

use App\Models\Unit;
use App\Support\UnitOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UnitOrderTest extends TestCase
{
    public static function orders(): array
    {
        return [
            'numbers after a letter' => [['A10', 'A2', 'A11', 'A1', 'A9'], ['A1', 'A2', 'A9', 'A10', 'A11']],
            'blocks stay together' => [['B10', 'A10', 'B2', 'A1', 'B1'], ['A1', 'A10', 'B1', 'B2', 'B10']],
            'house-style numbers' => [['8-10', '8-2', '7-7', '8-1'], ['7-7', '8-1', '8-2', '8-10']],
            'case is ignored' => [['A10', 'a2', 'A1'], ['A1', 'a2', 'A10']],
        ];
    }

    #[DataProvider('orders')]
    public function test_units_are_in_natural_order(array $given, array $expected): void
    {
        $units = collect($given)->map(fn (string $n) => (new Unit)->forceFill(['unit_number' => $n]));

        $sorted = UnitOrder::sort($units);

        $this->assertSame($expected, $sorted->pluck('unit_number')->all());
        $this->assertSame(array_keys($expected), $sorted->keys()->all());
    }
}
