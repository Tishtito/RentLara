<?php

return [
    /** Free trial for a new landlord account, in days. */
    'trial_days' => 30,

    /** Full access kept after the end date, in days (editable per landlord). */
    'grace_days' => 7,

    /** "Your subscription ends soon" emails, in days before the end date. The longest is also when the banner starts. */
    'reminder_days' => [14, 7, 1],
];
