<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannel;
use App\Services\Sms\SmsApiException;
use App\Services\WhatsApp\WhatsAppApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * Why a message wasn't sent: who refused it (WhatsApp, Africa's Talking, the mail server or Rentflow itself), in their words. Landlords
 * see it, so it never holds our mail login or server (shared by every landlord) or an access token; unexpected
 * Rentflow errors become a general message, with the real one in $internal (super admins).
 */
final class DeliveryError
{
    public const UNEXPECTED = 'Something went wrong in Rentflow. Try again; if it keeps failing, contact Rentflow support.';

    /** Meta's error fields worth keeping (dot path → name). */
    private const META_FIELDS = [
        'type' => 'type', 'title' => 'title', 'error_subcode' => 'subcode', 'error_data.details' => 'details',
        'error_user_title' => 'user_title', 'error_user_msg' => 'user_message', 'fbtrace_id' => 'trace_id',
    ];

    /** @param  array<string, string>  $details */
    private function __construct(
        public readonly string $source,
        public readonly string $message,
        public readonly ?string $code = null,
        public readonly ?int $httpStatus = null,
        public readonly array $details = [],
        public readonly ?string $internal = null,
    ) {}

    public static function from(Throwable $e): self
    {
        return match (true) {
            // No answer from Meta behind it: our own check (not connected, invitation link expired).
            $e instanceof WhatsAppApiException && $e->httpStatus === 0 => new self('rentflow', $e->getMessage()),
            $e instanceof WhatsAppApiException => new self('whatsapp', self::redact($e->getMessage()), self::code($e->metaCode), $e->httpStatus, self::metaDetails($e->error)),
            $e instanceof SmsApiException && $e->httpStatus === 0 => new self('rentflow', $e->getMessage()),
            $e instanceof SmsApiException => new self('sms', self::redact($e->getMessage()), self::code($e->statusCode), $e->httpStatus),
            $e instanceof ConnectionException => new self('whatsapp', self::redact(preg_replace('~ for https?://\S+~', '', $e->getMessage()))),
            $e instanceof TransportExceptionInterface => new self('email', self::redact($e->getMessage()), self::smtpCode($e->getMessage())),
            $e instanceof RfcComplianceException => new self('rentflow', self::redact($e->getMessage())),
            default => new self('rentflow', self::UNEXPECTED, internal: $e::class.': '.$e->getMessage()),
        };
    }

    /** A failed delivery status from Meta's webhook (accepted at first, refused later). */
    public static function fromWebhook(array $error): self
    {
        $detail = $error['error_data']['details'] ?? $error['message'] ?? $error['title'] ?? 'Delivery failed';

        return new self('whatsapp', self::redact('WhatsApp error '.($error['code'] ?? '?').": {$detail}"), self::code($error['code'] ?? null), details: self::metaDetails($error));
    }

    /** A failed delivery report from Africa's Talking (accepted at first, refused by the network later). */
    public static function fromSmsReport(string $status, ?string $failureReason): self
    {
        $reason = $failureReason ? preg_replace('/(?<!^)([A-Z])/', ' $1', $failureReason) : $status;

        return new self('sms', self::redact("Africa's Talking: SMS {$status} ({$reason})"), $failureReason ?: null);
    }

    /** From the one line kept on deliveries that failed before attempts were recorded. */
    public static function fromStored(string $error, NotificationChannel $channel): self
    {
        $message = self::redact($error);

        return match (true) {
            preg_match('/^WhatsApp error (\d+)/', $error, $m) === 1 => new self('whatsapp', $message, $m[1]),
            preg_match('/^Africa\'s Talking error (\d+)?/', $error, $m) === 1 => new self('sms', $message, $m[1] ?? null),
            $channel === NotificationChannel::Email && preg_match('/SMTP|response code|host "|server/i', $error) === 1 => new self('email', $message, self::smtpCode($error)),
            default => new self('rentflow', $message),
        };
    }

    /** Remove our mail login and server, and anything that looks like a token. */
    public static function redact(string $text): string
    {
        $secrets = collect(config('mail.mailers', []))
            ->flatMap(fn ($mailer) => is_array($mailer) ? [$mailer['username'] ?? null, $mailer['password'] ?? null, $mailer['host'] ?? null, $mailer['url'] ?? null] : [])
            ->filter(fn ($v) => is_string($v) && strlen($v) > 3)
            ->unique()->sortByDesc(fn (string $v) => strlen($v))->values()->all();

        $text = str_ireplace($secrets, '[hidden]', $text);
        $text = preg_replace('/username "[^"]*"/i', 'username "[hidden]"', $text);
        $text = preg_replace('/host "[^"]*"/i', 'host "[hidden]"', $text);
        $text = preg_replace('/\bEAA[\w-]{8,}|Bearer\s+\S+/i', '[hidden]', $text);

        return Str::limit($text, 2000);
    }

    private static function code(int|string|null $code): ?string
    {
        return $code === null ? null : (string) $code;
    }

    /** 'Expected response code "250" but got code "550", with message "550 5.1.1 …"' → 550 */
    private static function smtpCode(string $message): ?string
    {
        return preg_match('/got code "(\d{3})"/', $message, $m) || preg_match('/\b([45]\d{2})[ -][45]\.\d+\.\d+/', $message, $m) ? $m[1] : null;
    }

    /** @return array<string, string> */
    private static function metaDetails(array $error): array
    {
        $details = [];
        foreach (self::META_FIELDS as $path => $name) {
            $value = data_get($error, $path);
            if (is_scalar($value) && (string) $value !== '') {
                $details[$name] = self::redact((string) $value);
            }
        }

        return $details;
    }
}
