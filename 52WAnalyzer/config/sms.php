<?php

/**
 * SMS delivery for one-time codes. "log" writes the message to the application log
 * (for development); "twilio" sends real messages. In India a registered DLT sender
 * and template are required by most providers.
 */
return [
    'driver' => env('SMS_DRIVER', 'log'),

    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
    ],
];
