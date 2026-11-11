<?php

namespace App\Sms;

/** Kenyan mobile numbers in the international form Africa's Talking expects (+2547…, +2541…). */
final class PhoneNumber
{
    public static function kenyan(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        $local = match (true) {
            strlen($digits) === 12 && str_starts_with($digits, '254') => substr($digits, 3),
            strlen($digits) === 10 && str_starts_with($digits, '0') => substr($digits, 1),
            strlen($digits) === 9 => $digits,
            default => null,
        };

        return $local !== null && preg_match('/\A[17]\d{8}\z/', $local) === 1 ? '+254'.$local : null;
    }
}
