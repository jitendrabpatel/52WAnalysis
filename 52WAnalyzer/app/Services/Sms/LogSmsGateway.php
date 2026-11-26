<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Development gateway: nothing leaves the machine, the message is written to the log.
 */
class LogSmsGateway implements SmsGateway
{
    public function send(string $phone, string $message): void
    {
        Log::info("SMS to {$phone}: {$message}");
    }
}
