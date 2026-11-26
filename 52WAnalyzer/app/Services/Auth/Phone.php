<?php

namespace App\Services\Auth;

/**
 * Mobile numbers are stored as E.164 (+919876543210). A bare 10-digit number is taken as Indian.
 */
final class Phone
{
    public static function normalize(?string $input): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $input) ?? '';
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            $digits = '91'.$digits;
        }

        return preg_match('/^[1-9]\d{9,14}$/', $digits) === 1 ? '+'.$digits : null;
    }

    public static function mask(string $phone): string
    {
        return substr($phone, 0, 3).str_repeat('•', max(0, strlen($phone) - 7)).substr($phone, -4);
    }
}
