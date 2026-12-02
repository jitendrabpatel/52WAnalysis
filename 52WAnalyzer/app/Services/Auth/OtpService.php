<?php

namespace App\Services\Auth;

use App\Mail\OtpCodeMail;
use App\Models\LoginCode;
use App\Services\Sms\SmsGateway;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Issues and checks one-time codes sent by email or SMS.
 *
 * Only a keyed hash of each code is stored, a code works once, expires quickly and is burned
 * after a few wrong guesses. Requests are paced per destination so the channel cannot be spammed.
 */
class OtpService
{
    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_SMS = 'sms';

    private const PURPOSE_LABELS = [
        'login' => 'sign in',
        'register' => 'confirm your new account',
        'verify_email' => 'confirm your email address',
        'verify_phone' => 'verify your mobile number',
    ];

    public function __construct(private readonly SmsGateway $sms) {}

    /**
     * Create and send a fresh code. Returns the seconds the caller must wait before asking again,
     * or null when the code went out.
     *
     * @throws RuntimeException when the message could not be delivered
     */
    public function issue(string $channel, string $destination, string $purpose): ?int
    {
        $destination = $this->canonical($channel, $destination);

        $latest = LoginCode::query()->where(['channel' => $channel, 'destination' => $destination, 'purpose' => $purpose])->latest('id')->first();
        $cooldown = (int) config('otp.resend_cooldown_seconds', 45);
        if ($latest !== null && $latest->created_at->addSeconds($cooldown)->isFuture()) {
            return (int) now()->diffInSeconds($latest->created_at->addSeconds($cooldown), true) + 1;
        }

        $lastHour = LoginCode::query()->where(['channel' => $channel, 'destination' => $destination])->where('created_at', '>=', now()->subHour())->count();
        if ($lastHour >= (int) config('otp.max_per_hour', 6)) {
            return 3600;
        }

        $length = (int) config('otp.length', 6);
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
        $minutes = (int) config('otp.expires_minutes', 10);

        // Older unused codes for the same purpose stop working as soon as a new one is sent.
        LoginCode::query()->where(['channel' => $channel, 'destination' => $destination, 'purpose' => $purpose])->whereNull('consumed_at')->update(['consumed_at' => now()]);
        LoginCode::query()->create([
            'channel' => $channel,
            'destination' => $destination,
            'purpose' => $purpose,
            'code_hash' => $this->hash($code),
            'expires_at' => now()->addMinutes($minutes),
        ]);

        $label = self::PURPOSE_LABELS[$purpose] ?? 'continue';
        if ($channel === self::CHANNEL_EMAIL) {
            Mail::to($destination)->send(new OtpCodeMail($code, $minutes, $label));
        } else {
            $this->sms->send($destination, "{$code} is your ".config('app.name')." code to {$label}. Valid {$minutes} min. Do not share it.");
        }

        return null;
    }

    /**
     * Check a code the user typed. A correct code is consumed so it cannot be replayed.
     */
    public function verify(string $channel, string $destination, string $purpose, string $code): bool
    {
        $destination = $this->canonical($channel, $destination);
        $code = preg_replace('/\D+/', '', $code) ?? '';

        $record = LoginCode::query()
            ->where(['channel' => $channel, 'destination' => $destination, 'purpose' => $purpose])
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        if ($record === null || $record->expires_at->isPast() || $record->attempts >= (int) config('otp.max_attempts', 5)) {
            return false;
        }

        if (! hash_equals($record->code_hash, $this->hash($code))) {
            $record->increment('attempts');

            return false;
        }

        $record->forceFill(['consumed_at' => now()])->save();

        return true;
    }

    private function canonical(string $channel, string $destination): string
    {
        return $channel === self::CHANNEL_EMAIL ? strtolower(trim($destination)) : (Phone::normalize($destination) ?? trim($destination));
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
