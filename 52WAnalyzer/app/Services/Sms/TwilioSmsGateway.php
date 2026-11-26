<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TwilioSmsGateway implements SmsGateway
{
    public function __construct(
        private readonly string $sid,
        private readonly string $token,
        private readonly string $from,
    ) {}

    public function send(string $phone, string $message): void
    {
        try {
            $response = Http::asForm()->withBasicAuth($this->sid, $this->token)->timeout(15)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$this->sid}/Messages.json", [
                    'To' => $phone,
                    'From' => $this->from,
                    'Body' => $message,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('The SMS service could not be reached.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('The SMS service refused the message.');
        }
    }
}
