<?php

namespace Tests\Unit;

use App\Support\PaymentInstructions;
use PHPUnit\Framework\TestCase;

class PaymentInstructionsTest extends TestCase
{
    public function test_nothing_set_is_null(): void
    {
        $this->assertNull(PaymentInstructions::for(null, '7-7'));
        $this->assertNull(PaymentInstructions::for([], '7-7'));
    }

    public function test_paybill_account_is_the_house_number_or_a_fixed_one(): void
    {
        $house = PaymentInstructions::for(['paybill' => ['number' => '522533', 'account' => 'house']], '7-7');
        $this->assertSame(['Paybill number' => '522533', 'Account number' => '7-7'], $this->lines($house, 'paybill'));

        $fixed = PaymentInstructions::for(['paybill' => ['number' => '522533', 'account' => 'fixed', 'account_number' => '7788990']], '7-7');
        $this->assertSame(['Paybill number' => '522533', 'Account number' => '7788990'], $this->lines($fixed, 'paybill'));
    }

    public function test_every_method_in_order_without_empty_lines(): void
    {
        $pay = PaymentInstructions::for([
            'bank' => ['bank' => 'KCB', 'account_name' => 'Kims', 'account_number' => '1100'],
            'phone' => ['number' => '+254712345678'],
            'till' => ['number' => '832910', 'name' => 'KIMS PROPERTIES'],
            'paybill' => ['number' => '522533', 'account' => 'house'],
            'note' => 'Thank you',
        ], 'A1');

        $this->assertSame(['paybill', 'till', 'phone', 'bank'], array_column($pay['methods'], 'key'));
        $this->assertSame(['Till number' => '832910', 'Name' => 'KIMS PROPERTIES'], $this->lines($pay, 'till'));
        $this->assertSame(['Phone number' => '0712345678'], $this->lines($pay, 'phone'));
        $this->assertSame(['Bank' => 'KCB', 'Account name' => 'Kims', 'Account number' => '1100'], $this->lines($pay, 'bank'));
        $this->assertSame('Thank you', $pay['note']);
    }

    public function test_a_note_alone_is_shown(): void
    {
        $this->assertSame(['methods' => [], 'note' => 'Pay the caretaker'], PaymentInstructions::for(['note' => 'Pay the caretaker'], '7-7'));
    }

    /** @return array<string, string> label → value */
    private function lines(array $instructions, string $key): array
    {
        $method = array_values(array_filter($instructions['methods'], fn ($m) => $m['key'] === $key))[0];

        return array_column($method['lines'], 'value', 'label');
    }
}
