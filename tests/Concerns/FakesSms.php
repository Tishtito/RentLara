<?php

namespace Tests\Concerns;

use App\Models\Account;
use App\Models\SmsConnection;
use App\Support\CurrentAccount;
use Illuminate\Support\Facades\Http;

/** Africa's Talking is always faked in tests. */
trait FakesSms
{
    protected function connectSms(Account $account, array $attributes = []): SmsConnection
    {
        return app(CurrentAccount::class)->actingAs($account, fn () => SmsConnection::query()->forceCreate([
            'account_id' => $account->id,
            'username' => 'kimsproperties',
            'api_key' => 'atsk_test_key_123',
            'sender_id' => 'KIMSPROP',
            'webhook_token' => 'sms-report-token',
            'status' => 'active',
            'verified_at' => now(),
            ...$attributes,
        ]));
    }

    /** @param  mixed  $messaging  the /messaging answer: Http::response() or Http::sequence() (default: accepted) */
    protected function fakeSms(mixed $messaging = null): void
    {
        Http::fake([
            '*africastalking.com/version1/messaging' => $messaging ?? $this->smsAccepted(),
            '*africastalking.com/version1/user*' => Http::response(['UserData' => ['balance' => 'KES 1234.5000']]),
        ]);
    }

    protected function smsAccepted(string $id = 'ATXid_abc123', string $cost = 'KES 0.8000', int $code = 101, string $status = 'Success')
    {
        return Http::response(['SMSMessageData' => [
            'Message' => 'Sent to 1/1 Total Cost: '.$cost,
            'Recipients' => [[
                'statusCode' => $code, 'number' => '+254712345678', 'status' => $status, 'cost' => $cost, 'messageId' => $id,
            ]],
        ]], 201);
    }
}
