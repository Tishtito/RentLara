<?php

namespace App\Services\WhatsApp;

use App\Data\ConnectWhatsAppData;
use App\Enums\NotificationChannel;
use App\Events\WhatsAppConnected;
use App\Events\WhatsAppDisconnected;
use App\Models\PlatformWhatsAppConnection;
use App\Models\WhatsAppConnection;
use App\Services\Messaging\Senders;
use App\Support\CurrentAccount;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Connects a WhatsApp Business number after checking the credentials with Meta: a landlord's own, or Rentflow's
 * default (accountId null, super admins). Which one a landlord sends from is decided by Senders.
 */
class WhatsAppConnectionService
{
    public function __construct(
        private CurrentAccount $context,
        private WhatsAppClient $client,
        private Senders $senders,
    ) {}

    /** @throws ValidationException when Meta rejects the credentials */
    public function connect(ConnectWhatsAppData $data): WhatsAppConnection|PlatformWhatsAppConnection
    {
        if ($data->accountId === null) {
            return $this->connectDefault($data);
        }

        $connection = $this->context->actingAs($data->accountId, function () use ($data) {
            $connection = WhatsAppConnection::query()->firstOrNew();
            $connection->fill(['account_id' => $data->accountId, ...$this->fields($data, $connection)]);
            $connection->forceFill($this->verified($connection, $this->check($connection)))->save();

            return $connection;
        });

        WhatsAppConnected::dispatch($connection);

        return $connection;
    }

    /** Rentflow's default number, used by every landlord without their own. */
    private function connectDefault(ConnectWhatsAppData $data): PlatformWhatsAppConnection
    {
        $default = PlatformWhatsAppConnection::query()->firstOrNew();
        $default->fill($this->fields($data, $default));

        $default->forceFill($this->verified($default, $this->check($default->toConnection())))->save();

        return $default;
    }

    /** @param  int|null  $accountId  null = turn Rentflow's default off */
    public function disconnect(?int $accountId): void
    {
        if ($accountId === null) {
            PlatformWhatsAppConnection::query()->first()?->forceFill(['status' => 'disabled'])->save();

            return;
        }

        $connection = $this->context->actingAs($accountId, function () {
            $connection = WhatsAppConnection::query()->first();
            $connection?->forceFill(['status' => 'disabled'])->save();

            return $connection;
        });

        if ($connection) {
            WhatsAppDisconnected::dispatch($connection);
        }
    }

    /** The current account's own connection (active or not), for the admin screen. */
    public function current(): ?WhatsAppConnection
    {
        return WhatsAppConnection::query()->with('account')->first();
    }

    /** Rentflow's default (active or not). */
    public function default(): ?PlatformWhatsAppConnection
    {
        return PlatformWhatsAppConnection::query()->first();
    }

    /**
     * The connection the current landlord sends from (own or Rentflow's default).
     *
     * @throws PermanentWhatsAppApiException when there is none (turned off or not connected: no retry would help)
     */
    public function activeOrFail(): WhatsAppConnection
    {
        return $this->senders->whatsapp()
            ?? throw new PermanentWhatsAppApiException(match ($this->senders->source(NotificationChannel::WhatsApp)) {
                Senders::BLOCKED => 'Rentflow has turned WhatsApp off for this landlord.',
                Senders::OFF => 'WhatsApp is turned off for this landlord.',
                default => 'WhatsApp is not connected for this landlord.',
            });
    }

    /** Can the current landlord send on WhatsApp now (own or Rentflow's number)? */
    public function isActive(): bool
    {
        return $this->senders->isActive(NotificationChannel::WhatsApp);
    }

    /** @return array<string, mixed> the submitted fields, keeping stored secrets / template names when left out */
    private function fields(ConnectWhatsAppData $data, WhatsAppConnection|PlatformWhatsAppConnection $connection): array
    {
        return array_filter([
            'phone_number_id' => $data->phoneNumberId,
            'business_account_id' => $data->businessAccountId,
            'access_token' => $data->accessToken,
            'app_secret' => $data->appSecret,
            'template_name' => $data->templateName ?? $connection->template_name ?? config('whatsapp.bill_template.name'),
            'invitation_template_name' => $data->invitationTemplateName,
            'receipt_template_name' => $data->receiptTemplateName,
            'template_language' => $data->templateLanguage ?? $connection->template_language ?? config('whatsapp.bill_template.language'),
        ], fn ($value) => $value !== null);
    }

    /**
     * @return array{display_phone_number: ?string, verified_name: ?string}
     *
     * @throws ValidationException
     */
    private function check(WhatsAppConnection $connection): array
    {
        try {
            return $this->client->phoneNumber($connection);
        } catch (WhatsAppApiException $e) {
            throw ValidationException::withMessages([
                'access_token' => "Meta did not accept these credentials: {$e->getMessage()}",
            ]);
        }
    }

    /** @param  array{display_phone_number: ?string, verified_name: ?string}  $number  from Meta */
    private function verified(WhatsAppConnection|PlatformWhatsAppConnection $connection, array $number): array
    {
        return [
            'display_phone_number' => $number['display_phone_number'],
            'verified_name' => $number['verified_name'],
            'webhook_verify_token' => $connection->webhook_verify_token ?: Str::random(40),
            'status' => 'active',
            'verified_at' => now(),
        ];
    }
}
