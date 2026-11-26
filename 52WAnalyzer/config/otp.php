<?php

/**
 * One-time passcodes used for sign-in and for verifying email and mobile numbers.
 */
return [
    'length' => 6,

    'expires_minutes' => 10,

    /* Wrong guesses allowed before a code is burned. */
    'max_attempts' => 5,

    /* Seconds a user must wait before asking for another code for the same destination. */
    'resend_cooldown_seconds' => 45,

    /* Codes one destination may request per hour. */
    'max_per_hour' => 6,
];
