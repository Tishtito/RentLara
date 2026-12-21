<?php

/*
|--------------------------------------------------------------------------
| SMS (Africa's Talking)
|--------------------------------------------------------------------------
|
| Each landlord sends from their own Africa's Talking account; their username,
| API key and sender ID live in the sms_connections table. Setup: docs/SMS.md.
|
*/

return [

    'base_url' => env('AFRICASTALKING_BASE_URL', 'https://api.africastalking.com'),

    // Used when the landlord's username is "sandbox" (AT's test environment and simulator).
    'sandbox_url' => env('AFRICASTALKING_SANDBOX_URL', 'https://api.sandbox.africastalking.com'),

    // Seconds to wait for Africa's Talking before giving up (the queue retries).
    'timeout' => (int) env('AFRICASTALKING_TIMEOUT', 20),

];
