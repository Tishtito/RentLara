<?php

namespace App\Services\Sms;

use App\Models\SmsConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Thin wrapper over the Africa's Talking SMS API for one landlord's account. */
class AfricasTalkingClient
{
    /**
     * Check the credentials; returns the account balance as AT words it ("KES 1234.5000").
     *
     * @throws SmsApiException when AT refuses them
     */
    public function balance(SmsConnection $connection): ?string
    {
        $response = $this->call(fn () => $this->request($connection)->get($this->url($connection, 'version1/user'), [
            'username' => $connection->username,
        ]));

        $this->throwIfFailed($response);

        return $response->json('UserData.balance');
    }

    /**
     * Send one SMS.
     *
     * @param  string  $to  E.164, e.g. +254712345678
     * @return array{id: string, cost: ?string, currency: ?string} cost as a decimal string ("0.8000")
     *
     * @throws SmsApiException
     */
    public function send(SmsConnection $connection, string $to, string $message): array
    {
        $response = $this->call(fn () => $this->request($connection)->asForm()->post($this->url($connection, 'version1/messaging'), array_filter([
            'username' => $connection->username,
            'to' => $to,
            'message' => $message,
            'from' => $connection->sender_id,
        ], fn ($v) => $v !== null && $v !== '')));

        $this->throwIfFailed($response);

        $recipient = $response->json('SMSMessageData.Recipients.0');

        if (! is_array($recipient)) {
            // No recipient = AT refused the whole request; its reason is in Message.
            $reason = (string) ($response->json('SMSMessageData.Message') ?: 'No recipient in the answer');
            throw new PermanentSmsApiException("Africa's Talking error: {$reason}", null, $response->status());
        }

        $code = (int) ($recipient['statusCode'] ?? 0);

        if (! in_array($code, [100, 101, 102], true)) {
            throw SmsApiException::make("Africa's Talking error {$code}: ".($recipient['status'] ?? 'Not sent'), $code, $response->status());
        }

        [$currency, $cost] = self::parseCost($recipient['cost'] ?? null);

        return ['id' => (string) $recipient['messageId'], 'cost' => $cost, 'currency' => $currency];
    }

    /** "KES 0.8000" → ['KES', '0.8000']; anything else → [null, null]. */
    public static function parseCost(?string $cost): array
    {
        return is_string($cost) && preg_match('/^([A-Z]{3})\s+([\d.]+)$/', trim($cost), $m) ? [$m[1], $m[2]] : [null, null];
    }

    private function request(SmsConnection $connection): PendingRequest
    {
        return Http::withHeaders(['apiKey' => $connection->api_key])
            ->acceptJson()
            ->timeout(config('sms.timeout'));
    }

    private function url(SmsConnection $connection, string $path): string
    {
        return rtrim(config($connection->isSandbox() ? 'sms.sandbox_url' : 'sms.base_url'), '/').'/'.$path;
    }

    /** No answer at all (timeout, DNS): retry later. Never shows the URL. */
    private function call(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new SmsApiException("Africa's Talking didn't answer. It will be tried again.", null, 503);
        }
    }

    private function throwIfFailed(Response $response): void
    {
        if ($response->failed()) {
            $body = trim((string) $response->body());
            $message = $response->status() === 401 ? 'The username or API key was not accepted.' : ($body !== '' ? $body : 'HTTP '.$response->status());

            throw SmsApiException::make("Africa's Talking error {$response->status()}: ".mb_substr($message, 0, 300), null, $response->status());
        }
    }
}
