<?php

namespace App\Services\Payments;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Razorpay keys, set by the admin in Admin > Payments (the secrets are stored encrypted with the app
 * key) with the .env values as a fallback. The key secret and webhook secret are only ever used on the
 * server; only the public key id reaches the browser.
 */
class RazorpaySettings
{
    public const SETTING = 'payments.razorpay';

    public function keyId(): ?string
    {
        return $this->stored()['key_id'] ?? null ?: config('billing.razorpay.key_id');
    }

    public function keySecret(): ?string
    {
        return $this->decrypt($this->stored()['key_secret'] ?? null) ?: config('billing.razorpay.key_secret');
    }

    public function webhookSecret(): ?string
    {
        return $this->decrypt($this->stored()['webhook_secret'] ?? null) ?: config('billing.razorpay.webhook_secret');
    }

    public function isConfigured(): bool
    {
        return filled($this->keyId()) && filled($this->keySecret());
    }

    /**
     * Configured and switched on by the admin (payments can be paused without removing the keys).
     */
    public function isEnabled(): bool
    {
        return $this->isConfigured() && (bool) ($this->stored()['enabled'] ?? true);
    }

    public function isLiveMode(): bool
    {
        return str_starts_with((string) $this->keyId(), 'rzp_live_');
    }

    /**
     * Save the admin form. A blank secret keeps the one already stored.
     *
     * @param  array{key_id: string, key_secret?: ?string, webhook_secret?: ?string, enabled?: bool}  $input
     */
    public function save(array $input): void
    {
        $stored = $this->stored();
        $stored['key_id'] = trim($input['key_id']);
        foreach (['key_secret', 'webhook_secret'] as $secret) {
            if (filled($input[$secret] ?? null)) {
                $stored[$secret] = Crypt::encryptString(trim((string) $input[$secret]));
            }
        }
        $stored['enabled'] = (bool) ($input['enabled'] ?? false);

        AppSetting::set(self::SETTING, $stored, 'Razorpay keys (secrets encrypted)');
    }

    /**
     * What the admin page shows: never the secrets themselves.
     *
     * @return array{key_id: ?string, secret_set: bool, secret_hint: ?string, webhook_set: bool, enabled: bool, live: bool, from_env: bool}
     */
    public function summary(): array
    {
        $stored = $this->stored();
        $secret = $this->keySecret();

        return [
            'key_id' => $this->keyId(),
            'secret_set' => filled($secret),
            'secret_hint' => filled($secret) ? '••••'.substr((string) $secret, -4) : null,
            'webhook_set' => filled($this->webhookSecret()),
            'enabled' => (bool) ($stored['enabled'] ?? true),
            'live' => $this->isLiveMode(),
            'from_env' => ! filled($stored['key_id'] ?? null) && filled(config('billing.razorpay.key_id')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        $value = AppSetting::get(self::SETTING, []);

        return is_array($value) ? $value : [];
    }

    private function decrypt(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            // Stored with a different APP_KEY: treat as not set rather than fail every payment.
            return null;
        }
    }
}
