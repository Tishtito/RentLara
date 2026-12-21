<?php

namespace App\Services\Messaging;

use App\Enums\NotificationChannel;
use App\Models\Account;
use App\Models\PlatformSmsConnection;
use App\Models\PlatformWhatsAppConnection;
use App\Models\SmsConnection;
use App\Models\WhatsAppConnection;
use App\Support\CurrentAccount;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Which WhatsApp number / SMS account a landlord's messages go out from: the only place with the rule.
 *
 *   turned off by Rentflow (super admin) → none ("blocked", only a super admin can turn it back on)
 *   turned off by the landlord           → none ("off")
 *   the landlord's own, active           → theirs ("own")
 *   Rentflow's default, active           → Rentflow's ("default"; Rentflow pays)
 *   otherwise                            → none (null: email only)
 */
class Senders
{
    public const BLOCKED = 'blocked';

    public const OFF = 'off';

    public const OWN = 'own';

    public const DEFAULT = 'default';

    public function __construct(private CurrentAccount $context) {}

    /** The rule itself, for one landlord (also used for lists of landlords). */
    public static function resolve(bool $blocked, bool $enabled, bool $ownActive, bool $defaultActive): ?string
    {
        return match (true) {
            $blocked => self::BLOCKED,
            ! $enabled => self::OFF,
            $ownActive => self::OWN,
            $defaultActive => self::DEFAULT,
            default => null,
        };
    }

    /** Where the current landlord's messages on this channel go out from (see the class comment). */
    public function source(NotificationChannel $channel): ?string
    {
        $this->assertPhoneChannel($channel);
        $account = $this->account();

        return self::resolve(
            $account !== null && $account->{$channel->value.'_blocked_at'} !== null,
            $account === null || (bool) $account->{$channel->value.'_enabled'},
            $this->own($channel)?->isActive() ?? false,
            $this->default($channel)?->isActive() ?? false,
        );
    }

    /** Can messages go out on this channel now (own or Rentflow's)? */
    public function isActive(NotificationChannel $channel): bool
    {
        return in_array($this->source($channel), [self::OWN, self::DEFAULT], true);
    }

    public function usesDefault(NotificationChannel $channel): bool
    {
        return $channel !== NotificationChannel::Email && $this->source($channel) === self::DEFAULT;
    }

    /** The connection to send with, or null. Rentflow's default comes as an unsaved landlord-shaped connection. */
    public function whatsapp(): ?WhatsAppConnection
    {
        return match ($this->source(NotificationChannel::WhatsApp)) {
            self::OWN => $this->own(NotificationChannel::WhatsApp),
            self::DEFAULT => $this->default(NotificationChannel::WhatsApp)->toConnection(),
            default => null,
        };
    }

    public function sms(): ?SmsConnection
    {
        return match ($this->source(NotificationChannel::Sms)) {
            self::OWN => $this->own(NotificationChannel::Sms),
            self::DEFAULT => $this->default(NotificationChannel::Sms)->toConnection(),
            default => null,
        };
    }

    /** The current landlord's own connection (active or not). */
    public function own(NotificationChannel $channel): WhatsAppConnection|SmsConnection|null
    {
        return match ($channel) {
            NotificationChannel::WhatsApp => WhatsAppConnection::query()->first(),
            NotificationChannel::Sms => SmsConnection::query()->first(),
            default => null,
        };
    }

    /** Rentflow's default (active or not). */
    public function default(NotificationChannel $channel): PlatformWhatsAppConnection|PlatformSmsConnection|null
    {
        return match ($channel) {
            NotificationChannel::WhatsApp => PlatformWhatsAppConnection::query()->first(),
            NotificationChannel::Sms => PlatformSmsConnection::query()->first(),
            default => null,
        };
    }

    /**
     * The current landlord's setup on one channel, for their settings page (never a secret of Rentflow's default).
     *
     * @return array{using: ?string, enabled: bool, blocked: bool, default: ?array<string, ?string>}
     */
    public function status(NotificationChannel $channel): array
    {
        $account = $this->account();
        $default = $this->default($channel);

        return [
            /** own | default | off | blocked | null (nothing to send with) */
            'using' => $this->source($channel),
            'enabled' => $account === null || (bool) $account->{$channel->value.'_enabled'},
            'blocked' => $account !== null && $account->{$channel->value.'_blocked_at'} !== null,
            'default' => $default?->isActive() ? ($default instanceof PlatformWhatsAppConnection
                ? ['display_phone_number' => $default->display_phone_number, 'verified_name' => $default->verified_name]
                : ['sender_id' => $default->sender_id]) : null,
        ];
    }

    /** Why a phone channel can't be used now, for messages to the landlord. Null when it can. */
    public function unavailableReason(NotificationChannel $channel): ?string
    {
        $label = $channel === NotificationChannel::Sms ? 'SMS' : 'WhatsApp';

        return match ($this->source($channel)) {
            self::OWN, self::DEFAULT => null,
            self::BLOCKED => "Rentflow has turned {$label} off for your account. Contact Rentflow support.",
            self::OFF => "{$label} is turned off (Settings → {$label}).",
            default => "{$label} isn't connected (Settings → {$label}).",
        };
    }

    /**
     * The landlord's own switch.
     *
     * @throws ValidationException turning on a channel Rentflow has turned off
     */
    public function setEnabled(int $accountId, NotificationChannel $channel, bool $enabled): void
    {
        $this->assertPhoneChannel($channel);
        $account = Account::query()->findOrFail($accountId);

        if ($enabled && $account->{$channel->value.'_blocked_at'} !== null) {
            $label = $channel === NotificationChannel::Sms ? 'SMS' : 'WhatsApp';
            throw ValidationException::withMessages(['enabled' => "Rentflow has turned {$label} off for your account. Contact Rentflow support."]);
        }

        $account->forceFill([$channel->value.'_enabled' => $enabled])->save();
    }

    /** A super admin's lock: blocked channels send nothing and the landlord can't turn them back on. */
    public function setBlocked(int $accountId, NotificationChannel $channel, bool $blocked, ?int $byUserId = null): void
    {
        $this->assertPhoneChannel($channel);
        $account = Account::query()->findOrFail($accountId);

        $account->forceFill([
            $channel->value.'_blocked_at' => $blocked ? ($account->{$channel->value.'_blocked_at'} ?? now()) : null,
            $channel->value.'_blocked_by' => $blocked ? ($account->{$channel->value.'_blocked_by'} ?? $byUserId) : null,
        ])->save();
    }

    private function account(): ?Account
    {
        return $this->context->has() ? Account::query()->find($this->context->id()) : null;
    }

    private function assertPhoneChannel(NotificationChannel $channel): void
    {
        if ($channel === NotificationChannel::Email) {
            throw new InvalidArgumentException('Email has no sender account.');
        }
    }
}
