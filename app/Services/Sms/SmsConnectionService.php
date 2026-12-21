<?php

namespace App\Services\Sms;

use App\Data\ConnectSmsData;
use App\Enums\NotificationChannel;
use App\Events\SmsConnected;
use App\Events\SmsDisconnected;
use App\Models\Account;
use App\Models\PlatformSmsConnection;
use App\Models\SmsConnection;
use App\Services\Messaging\Senders;
use App\Support\CurrentAccount;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Connects an Africa's Talking account after checking it with AT: a landlord's own, or Rentflow's default
 * (accountId null, super admins). Which one a landlord sends from is decided by Senders.
 */
class SmsConnectionService
{
    public function __construct(
        private CurrentAccount $context,
        private AfricasTalkingClient $client,
        private Senders $senders,
    ) {}

    /** @throws ValidationException when Africa's Talking rejects the credentials */
    public function connect(ConnectSmsData $data): SmsConnection|PlatformSmsConnection
    {
        if ($data->accountId === null) {
            return $this->connectDefault($data);
        }

        $connection = $this->context->actingAs($data->accountId, function () use ($data) {
            $connection = SmsConnection::query()->firstOrNew();
            $connection->fill(['account_id' => $data->accountId, 'username' => $data->username, 'sender_id' => $data->senderId]);

            if ($data->apiKey !== null) {
                $connection->api_key = $data->apiKey;
            }

            $connection->forceFill($this->verified($connection, $this->check($connection)))->save();

            return $connection;
        });

        SmsConnected::dispatch($connection);

        return $connection;
    }

    /** Rentflow's default account, used by every landlord without their own. */
    private function connectDefault(ConnectSmsData $data): PlatformSmsConnection
    {
        $default = PlatformSmsConnection::query()->firstOrNew();
        $default->fill(['username' => $data->username, 'sender_id' => $data->senderId]);

        if ($data->apiKey !== null) {
            $default->api_key = $data->apiKey;
        }

        $default->forceFill($this->verified($default, $this->check($default->toConnection())))->save();

        return $default;
    }

    /** @param  int|null  $accountId  null = turn Rentflow's default off */
    public function disconnect(?int $accountId): void
    {
        if ($accountId === null) {
            PlatformSmsConnection::query()->first()?->forceFill(['status' => 'disabled'])->save();

            return;
        }

        $connection = $this->context->actingAs($accountId, function () {
            $connection = SmsConnection::query()->first();
            $connection?->forceFill(['status' => 'disabled'])->save();

            return $connection;
        });

        if ($connection) {
            SmsDisconnected::dispatch($connection);
        }
    }

    /** The current account's own connection (active or not), for the admin screen. */
    public function current(): ?SmsConnection
    {
        return SmsConnection::query()->with('account')->first();
    }

    /** Rentflow's default (active or not). */
    public function default(): ?PlatformSmsConnection
    {
        return PlatformSmsConnection::query()->first();
    }

    /**
     * The connection the current landlord sends from (own or Rentflow's default).
     *
     * @throws PermanentSmsApiException when there is none (turned off or not connected: no retry would help)
     */
    public function activeOrFail(): SmsConnection
    {
        return $this->senders->sms()
            ?? throw new PermanentSmsApiException(match ($this->senders->source(NotificationChannel::Sms)) {
                Senders::BLOCKED => 'Rentflow has turned SMS off for this landlord.',
                Senders::OFF => 'SMS is turned off for this landlord.',
                default => 'SMS is not connected for this landlord.',
            });
    }

    /** Does the token in a delivery-report URL belong to this landlord's own SMS connection? */
    public function verifyWebhookToken(Account $account, string $token): bool
    {
        $expected = $this->context->actingAs($account->id, fn () => SmsConnection::query()->value('webhook_token'));

        return is_string($expected) && $expected !== '' && hash_equals($expected, $token);
    }

    /** Does the token belong to Rentflow's default SMS account? */
    public function verifyDefaultWebhookToken(string $token): bool
    {
        $expected = PlatformSmsConnection::query()->value('webhook_token');

        return is_string($expected) && $expected !== '' && hash_equals($expected, $token);
    }

    /** Can the current landlord send SMS now (own or Rentflow's account)? */
    public function isActive(): bool
    {
        return $this->senders->isActive(NotificationChannel::Sms);
    }

    /** @throws ValidationException */
    private function check(SmsConnection $connection): ?string
    {
        try {
            return $this->client->balance($connection);
        } catch (SmsApiException $e) {
            throw ValidationException::withMessages([
                'api_key' => "Africa's Talking did not accept these details: {$e->getMessage()}",
            ]);
        }
    }

    private function verified(SmsConnection|PlatformSmsConnection $connection, ?string $balance): array
    {
        return [
            'balance' => $balance,
            'webhook_token' => $connection->webhook_token ?: Str::random(40),
            'status' => 'active',
            'verified_at' => now(),
        ];
    }
}
