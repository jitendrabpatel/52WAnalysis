<?php

namespace App\Services\Brokers;

use InvalidArgumentException;

/**
 * Time-based one-time passwords (RFC 6238), as produced by authenticator apps.
 * Used to sign in to a broker account the administrator owns, from the
 * TOTP secret the broker showed when two-factor login was enabled.
 */
final class Totp
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function now(string $base32Secret, ?int $timestamp = null, int $digits = 6, int $period = 30): string
    {
        $counter = intdiv($timestamp ?? time(), $period);
        $hash = hash_hmac('sha1', pack('J', $counter), self::decode($base32Secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    private static function decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[\s=-]+/', '', $secret) ?? '');
        if ($secret === '' || strspn($secret, self::BASE32) !== strlen($secret)) {
            throw new InvalidArgumentException('The TOTP secret is not valid base32.');
        }

        $bits = '';
        foreach (str_split($secret) as $character) {
            $bits .= str_pad(decbin((int) strpos(self::BASE32, $character)), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr(bindec($byte));
            }
        }

        return $bytes;
    }
}
