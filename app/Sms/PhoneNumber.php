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

    /**
     * A phone as it is kept and shown: a Kenyan mobile as 0712345678 however it was typed ("+254 712 345 678",
     * "712-345-678"), so every customer's number looks the same; anything else trimmed, as typed.
     */
    public static function forStorage(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }
        $kenyan = self::kenyan($phone);

        return $kenyan !== null ? '0'.substr($kenyan, 4) : $phone;
    }

    /**
     * Every Kenyan mobile in a typed list, as +2547…: separated by commas, semicolons, slashes or new lines, or by
     * spaces between whole numbers ("0712 345 678" is one number written with spaces).
     *
     * @return list<string>
     */
    public static function list(string $typed): array
    {
        $phones = [];
        foreach (preg_split('~[,;/\r\n]+~', $typed) ?: [] as $chunk) {
            $whole = self::kenyan(trim($chunk));
            foreach ($whole !== null ? [$whole] : array_map(self::kenyan(...), preg_split('/\s+/', trim($chunk)) ?: []) as $phone) {
                if ($phone !== null) {
                    $phones[] = $phone;
                }
            }
        }

        return array_values(array_unique($phones));
    }

    /**
     * The digits to look for when a search looks like a phone number, without the 0 or +254 in front:
     * "+254712345678", "0712 345 678" and "712-345" all find a phone saved as 0712345678. Null when
     * the search is not phone-like (letters, or fewer than 4 digits).
     */
    public static function searchDigits(string $search): ?string
    {
        if (preg_match('/\A[\d\s+().-]+\z/', trim($search)) !== 1) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $search) ?? '';
        $digits = (string) preg_replace('/\A(?:254|0)/', '', $digits);

        return strlen($digits) >= 4 ? $digits : null;
    }
}
