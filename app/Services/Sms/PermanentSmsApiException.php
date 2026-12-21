<?php

namespace App\Services\Sms;

use App\Services\Notifications\PermanentDeliveryFailure;

/** An SMS error that retrying won't fix (bad number, blacklisted, no balance, sender ID not approved…). */
class PermanentSmsApiException extends SmsApiException implements PermanentDeliveryFailure {}
