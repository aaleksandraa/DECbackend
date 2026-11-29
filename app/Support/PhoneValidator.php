<?php

namespace App\Support;

class PhoneValidator
{
    public const PHONE_PATTERN = '/^[0-9+\-\(\)\s]{8,20}$/';

    public static function isValid(?string $phone): bool
    {
        if ($phone === null) {
            return false;
        }

        $phone = trim($phone);

        return $phone !== '' && (bool) preg_match(self::PHONE_PATTERN, $phone);
    }

    public static function normalize(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D/', '', trim($phone));

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '387')) {
            $digits = substr($digits, 3);
        }

        if (!str_starts_with($digits, '0') && strlen($digits) === 8) {
            $digits = '0' . $digits;
        }

        return $digits;
    }
}
