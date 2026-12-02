<?php

/**
 * SMS delivery for one-time codes. "log" writes the message to the application log
 * (for development); "twilio" sends real messages. In India a registered DLT sender
 * and template are required by most providers.
 */
$smsDriver = env('SMS_DRIVER', 'log');

return [
    'driver' => $smsDriver,

    // Whether texts really reach phones ("log" only writes them to storage/logs/laravel.log). The SMS-code
    // option at sign-up and sign-in appears only when this is true (Indian SMS needs DLT registration first).
    'available' => $smsDriver !== 'log',

    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
    ],
];
