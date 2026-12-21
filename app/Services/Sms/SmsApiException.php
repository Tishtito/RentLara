<?php

namespace App\Services\Sms;

use RuntimeException;

/**
 * An SMS that didn't go out. $statusCode is Africa's Talking's per-recipient code (or the HTTP status when the
 * request itself failed); $httpStatus 0 = refused by Rentflow before calling AT (not connected, link expired).
 *
 * @see https://developers.africastalking.com/docs/sms/sending/bulk
 */
class SmsApiException extends RuntimeException
{
    /**
     * Recipient codes retrying won't fix: 401 RiskHold, 402 InvalidSenderId, 403 InvalidPhoneNumber,
     * 404 UnsupportedNumberType, 405 InsufficientBalance, 406 UserInBlacklist. 407 CouldNotRoute / 5xx are retried.
     */
    public const PERMANENT_CODES = [401, 402, 403, 404, 405, 406];

    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        public readonly int $httpStatus = 0,
    ) {
        parent::__construct($message);
    }

    /** A permanent one when retrying won't help, else retryable. */
    public static function make(string $message, ?int $statusCode, int $httpStatus): self
    {
        $permanent = in_array($statusCode, self::PERMANENT_CODES, true)
            || ($httpStatus >= 400 && $httpStatus < 500 && $httpStatus !== 429);

        return $permanent
            ? new PermanentSmsApiException($message, $statusCode, $httpStatus)
            : new self($message, $statusCode, $httpStatus);
    }
}
