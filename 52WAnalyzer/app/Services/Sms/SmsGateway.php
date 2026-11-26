<?php

namespace App\Services\Sms;

interface SmsGateway
{
    /**
     * Send a text message to an E.164 number (for example +919876543210).
     *
     * @throws \RuntimeException when the provider refuses or cannot be reached
     */
    public function send(string $phone, string $message): void;
}
