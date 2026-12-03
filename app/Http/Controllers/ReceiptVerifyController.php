<?php

namespace App\Http\Controllers;

use App\Support\ReceiptSignature;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Response;

/**
 * The public page a receipt's QR code opens: anyone can check the receipt is genuine, with no login. The facts
 * and the signature are after the "#" in the link, which browsers never send, so the check runs in the browser
 * (resources/js/receipt-verify.js, receipt-verify as WebAssembly) and the server learns nothing about which
 * receipt was checked. This reads no data: only the public keys from config.
 */
class ReceiptVerifyController extends Controller
{
    public function __invoke(Vite $vite): Response
    {
        $keys = ReceiptSignature::acceptedPublicKeys();
        $response = response()->view('receipts.verify', [
            'keys' => $keys,
            'business' => config('billing.business'),
        ]);

        $response->headers->add([
            // The same page for everyone, so a phone can keep it a while; short, so a new key shows within minutes.
            'Cache-Control' => 'public, max-age=300',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
        // Only this site's own script and the checker ('wasm-unsafe-eval' lets it compile the WebAssembly); no
        // forms posted anywhere, no framing. Not while Vite's dev server serves the scripts from another origin.
        if (! $vite->isRunningHot()) {
            $response->headers->set('Content-Security-Policy', "default-src 'none'; script-src 'self' 'wasm-unsafe-eval'; "
                ."connect-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
        }

        return $response;
    }
}
