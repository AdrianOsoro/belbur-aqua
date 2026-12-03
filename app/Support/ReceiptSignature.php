<?php

namespace App\Support;

use App\Models\Payment;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Log;

/**
 * Receipts anyone can check. Each receipt carries a QR code: a link to the public /verify page with the receipt's
 * facts and an Ed25519 signature (libsodium) after the "#". The page checks the signature in the browser
 * (receipt-verify from belbur-aqua-rust, as WebAssembly), so nothing is sent to the server, and a receipt whose
 * amount, date or number was changed shows as NOT genuine.
 *
 * The payload is one line of text, and exactly that text is signed (after DOMAIN):
 *
 *     1~<key id>~<receipt number>~<amount>~<date paid>~<customer number>~<method>
 *
 * Its rules (the field patterns, the 8-character key id) are receipt-verify's (crates/receipt-verify/src/lib.rs);
 * change one side only with the other, under a new version. No names or phone numbers: the code may be
 * photographed and passed around.
 *
 * Without a key (config billing.receipt_signing.key, RECEIPT_SIGNING_KEY), or with one that is not valid,
 * receipts print as before, with no QR code: a receipt must never fail to print over this.
 */
final class ReceiptSignature
{
    public const VERSION = '1';

    /** Signed before the payload, so this key's signature can never be taken for one over anything else. */
    public const DOMAIN = 'belbur-receipt:';

    /** Characters of the public key (base64url) that name it in each code: see receipt-verify's KEY_ID_LENGTH. */
    public const KEY_ID_LENGTH = 8;

    /** Receipt and customer numbers as receipt-verify reads them: never the "~" separator, never a space. */
    private const NUMBER = '/\A[A-Za-z0-9._\/-]{1,40}\z/';

    /** Whether receipts get a QR code: a valid signing key is set. */
    public static function enabled(): bool
    {
        return self::seed() !== null;
    }

    /** For System health: why a key that is set cannot be used, or null. */
    public static function problem(): ?string
    {
        if (blank(config('billing.receipt_signing.key'))) {
            return null;
        }
        if (! function_exists('sodium_crypto_sign_detached')) {
            return 'PHP\'s sodium extension is missing, so receipts print without a QR code.';
        }

        return self::seed() === null
            ? 'RECEIPT_SIGNING_KEY is not a key made by php artisan receipts:make-key, so receipts print without a QR code.'
            : null;
    }

    /** The current public key (base64url, 43 characters), shown on the verify page and in System health. */
    public static function publicKey(): ?string
    {
        $seed = self::seed();

        return $seed === null ? null : self::encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
    }

    public static function keyId(string $publicKey): string
    {
        return substr($publicKey, 0, self::KEY_ID_LENGTH);
    }

    /**
     * Every public key the verify page accepts: the current one, then the retired ones still listed (so a
     * receipt printed before the key was changed still checks). Anything that is not a public key is left out.
     *
     * @return list<string>
     */
    public static function acceptedPublicKeys(): array
    {
        $retired = array_map('trim', explode(',', (string) config('billing.receipt_signing.retired_public_keys')));
        $keys = array_filter([self::publicKey(), ...$retired], fn (?string $key) => $key !== null && self::isPublicKey($key));

        return array_values(array_unique($keys));
    }

    /** The payload for a payment, or null when it cannot carry one (no key, or a number the code cannot hold). */
    public static function payload(Payment $payment): ?string
    {
        $publicKey = self::publicKey();
        if ($publicKey === null) {
            return null;
        }

        return self::payloadFor(
            (string) $payment->payment_number,
            (string) $payment->amount,
            $payment->paid_at->timezone(BusinessDate::timezone())->format('Y-m-d'),
            (string) $payment->customer?->customer_number,
            (string) $payment->method,
            self::keyId($publicKey),
        );
    }

    /** The payload for these facts, or null when one of them does not fit receipt-verify's strict form. */
    public static function payloadFor(string $receipt, string $amount, string $paidOn, string $customer, string $method, string $keyId): ?string
    {
        $fits = preg_match(self::NUMBER, $receipt) === 1 && preg_match(self::NUMBER, $customer) === 1
            && preg_match('/\A(0|[1-9]\d{0,11})\.\d{2}\z/', $amount) === 1
            && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $paidOn) === 1
            && preg_match('/\A[A-Z]{1,12}\z/', $method) === 1
            && preg_match('/\A[A-Za-z0-9_-]{'.self::KEY_ID_LENGTH.'}\z/', $keyId) === 1;

        return $fits ? implode('~', [self::VERSION, $keyId, $receipt, $amount, $paidOn, $customer, $method]) : null;
    }

    /**
     * The signature over a payload (base64url), with the 32-byte seed of a key.
     *
     * @param  non-empty-string  $seed
     */
    public static function sign(string $payload, string $seed): string
    {
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));

        return self::encode(sodium_crypto_sign_detached(self::DOMAIN.$payload, $secret));
    }

    /** The link in the QR code: the verify page, with the payload and its signature after the "#". */
    public static function link(Payment $payment): ?string
    {
        $seed = self::seed();
        $payload = self::payload($payment);
        if ($seed === null || $payload === null) {
            return null;
        }

        return self::verifyUrl().'#'.$payload.'~'.self::sign($payload, $seed);
    }

    /** The verify page's address, from APP_URL: printed receipts must point at the public address, whichever one staff use. */
    public static function verifyUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/verify';
    }

    /**
     * The QR code for a receipt, as inline SVG, or null for none: no key, a reversed payment (its reprint says it
     * is no longer valid; a code saying "genuine" beside that would mislead), or anything going wrong.
     */
    public static function qrSvg(Payment $payment, int $size = 150): ?string
    {
        if ($payment->reversed_at !== null) {
            return null;
        }
        try {
            $link = self::link($payment);
            if ($link === null) {
                return null;
            }
            // Level M: still reads with some of a crumpled thermal receipt missing; byte mode keeps the link as typed.
            $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd)))
                ->writeString($link, 'ISO-8859-1', ErrorCorrectionLevel::M());

            // Inline in the page: without the XML declaration, sized by its box, named for screen readers.
            $svg = trim(substr($svg, (int) strpos($svg, "\n") + 1));

            return (string) preg_replace('/\A<svg /', '<svg style="width:100%;height:auto;display:block" role="img" aria-label="QR code to check this receipt" ', $svg);
        } catch (\Throwable $failed) {
            Log::warning('Could not make a receipt QR code; the receipt prints without one.', ['payment' => $payment->id, 'exception' => $failed->getMessage()]);

            return null;
        }
    }

    /**
     * A new key: the secret for .env (base64 of a 32-byte seed) and its public key (base64url).
     *
     * @return array{secret: string, public: string}
     */
    public static function makeKey(): array
    {
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);

        return ['secret' => base64_encode($seed), 'public' => self::encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)))];
    }

    /** @return non-empty-string|null the 32-byte seed */
    private static function seed(): ?string
    {
        $secret = trim((string) config('billing.receipt_signing.key'));
        if ($secret === '' || ! function_exists('sodium_crypto_sign_seed_keypair')) {
            return null;
        }
        $seed = base64_decode(str_starts_with($secret, 'base64:') ? substr($secret, 7) : $secret, true);

        return is_string($seed) && $seed !== '' && strlen($seed) === SODIUM_CRYPTO_SIGN_SEEDBYTES ? $seed : null;
    }

    private static function isPublicKey(string $key): bool
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $key) !== 1) {
            return false;
        }

        $bytes = (string) base64_decode(strtr($key, '-_', '+/'), true);
        if (strlen($bytes) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        // A point on the curve, as receipt-verify insists: one mistyped retired key must not stop the verify page
        // checking anything (it refuses a key list with a bad key in it).
        try {
            sodium_crypto_sign_ed25519_pk_to_curve25519($bytes);

            return true;
        } catch (\SodiumException) {
            return false;
        }
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
