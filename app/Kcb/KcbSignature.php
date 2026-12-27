<?php

namespace App\Kcb;

use OpenSSLAsymmetricKey;

/**
 * Proves a payment notification came from KCB: its Signature header is the base64 of a SHA256withRSA signature over
 * the request body exactly as sent, checked with KCB's public key (KCB_PUBLIC_KEY).
 */
final class KcbSignature
{
    /** KCB's public key, or null when it is not set or is not an RSA public key of a safe size. */
    public static function key(): ?OpenSSLAsymmetricKey
    {
        $text = trim(str_replace(['\r', '\n'], ['', "\n"], (string) config('kcb.public_key')));
        if (str_starts_with($text, '/')) {
            $text = is_readable($text) ? trim((string) file_get_contents($text)) : '';
        }
        if ($text === '') {
            return null;
        }
        if (! str_contains($text, '-----BEGIN')) {
            $text = "-----BEGIN PUBLIC KEY-----\n".chunk_split((string) preg_replace('/\s+/', '', $text), 64, "\n")."-----END PUBLIC KEY-----\n";
        }
        $key = str_contains($text, 'PRIVATE KEY') ? false : openssl_pkey_get_public($text);
        while (openssl_error_string() !== false) {
            // OpenSSL keeps its errors for whoever asks next.
        }
        if ($key === false) {
            return null;
        }
        $details = openssl_pkey_get_details($key);

        return $details !== false && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048 ? $key : null;
    }

    /** What is still missing before KCB's notifications can be taken, in plain words; null when all is set. */
    public static function problem(): ?string
    {
        return match (true) {
            strlen((string) config('kcb.callback_token')) < 32 => 'KCB_CALLBACK_TOKEN is not a secret of at least 32 characters',
            self::key() === null => 'KCB_PUBLIC_KEY is missing or is not a valid RSA public key',
            config('kcb.accounts', []) === [] => 'KCB_ACCOUNTS has no till or account number',
            default => null,
        };
    }

    public static function valid(OpenSSLAsymmetricKey $key, string $body, ?string $signature): bool
    {
        $signature = base64_decode((string) preg_replace('/\s+/', '', (string) $signature), true);

        return $signature !== false && $signature !== '' && openssl_verify($body, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }
}
