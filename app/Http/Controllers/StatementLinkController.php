<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Queries\BillingDocuments;
use App\Services\AccountService;
use App\Services\StatementLinks;
use App\Services\StatementsPdf;
use App\Sms\CustomerNotifications;
use App\Sms\PhoneNumber;
use App\Support\BusinessDate;
use App\Support\PaymentInstructions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * A customer's own statement, opened from the link in their bill text (/s/<token>, StatementLinks): public, no login.
 * Like /verify it runs outside the web group: no session (a session row for every opening), no cookies, its own rate
 * limit (AppServiceProvider). It reads only the one customer the token belongs to.
 *
 * It shows the first name, never the phone number in full, no other customer and no staff names. A wrong token and
 * one that no longer works get the very same "not found" page, so the page tells a guesser nothing.
 */
class StatementLinkController extends Controller
{
    /** Statement lines shown by default: about a year of bills and payments; "Show all" lists everything. */
    private const RECENT_MONTHS = 12;

    public function __construct(private StatementLinks $links) {}

    public function show(Request $request, string $token, BillingDocuments $documents, AccountService $accounts): Response
    {
        $link = $this->links->find($token);
        if ($link === null) {
            return $this->notFound();
        }
        $this->links->recordView($link, $request->ip(), 'page', $request->userAgent());
        $customer = $link->customer()->firstOrFail();

        $statement = $documents->statement($customer);
        $all = $request->query('all') === '1';
        $since = BusinessDate::today()->subMonths(self::RECENT_MONTHS)->toDateString();
        // Newest first: on a phone the latest bill and payment are what is looked for.
        $entries = $statement['ledger']->reverse()->values();
        $shown = $all ? $entries : $entries->filter(fn (array $entry): bool => $entry['date'] >= $since)->values();

        return $this->secured(response()->view('statement-links.show', [
            'token' => $token,
            'business' => config('billing.business'),
            'firstName' => CustomerNotifications::firstName($customer),
            'customerNumber' => (string) $customer->customer_number,
            'phoneEnding' => self::phoneEnding($customer),
            'balance' => $statement['accountBalance'],
            'paybill' => PaymentInstructions::paybill(),
            'account' => PaymentInstructions::account($customer),
            'bills' => $accounts->paginatedBills($customer, 6)->items(),
            'entries' => $shown,
            'hidden' => $entries->count() - $shown->count(),
            'all' => $all,
            'pdf' => app(StatementsPdf::class)->installed(),
            'asAt' => BusinessDate::today(),
        ]));
    }

    /**
     * The full statement as a PDF (made on the server by Typst), when Typst is installed. The same PDF is kept for
     * 2 minutes (per link and balance, so a new payment or bill shows at once), and at most 60 are made a minute in all.
     */
    public function pdf(Request $request, string $token, StatementsPdf $pdf, AccountService $accounts): Response
    {
        $link = $this->links->find($token);
        if ($link === null || ! $pdf->installed()) {
            return $this->notFound();
        }
        $this->links->recordView($link, $request->ip(), 'pdf', $request->userAgent());
        $customer = $link->customer()->firstOrFail();

        $key = 'statement-link-pdf:'.$link->id.':'.$accounts->accountBalance($customer);
        $bytes = Cache::get($key);
        if (! is_string($bytes) || ($bytes = base64_decode($bytes, true)) === false) {
            // Counted only when Typst runs for a real link: a guesser's wrong tokens never use it up.
            if (RateLimiter::tooManyAttempts('statement-link-pdf-made', self::PDFS_PER_MINUTE)) {
                return $this->secured(response('Many statements are being made right now. Please try again in a minute.', 429,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => '60']));
            }
            RateLimiter::hit('statement-link-pdf-made', 60);
            $path = $pdf->forStatementLink($customer, self::phoneEnding($customer));
            try {
                $bytes = (string) file_get_contents($path);
            } finally {
                @unlink($path);
            }
            // Base64: the cache may be a database text column, which takes no raw bytes.
            Cache::put($key, base64_encode($bytes), now()->addMinutes(2));
        }

        return $this->secured(response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'statement-'.Str::slug((string) $customer->customer_number).'.pdf'),
        ]));
    }

    /** PDFs made from statement links in one minute, all links together: the server's share for Typst. */
    private const PDFS_PER_MINUTE = 60;

    /** The last three digits of the customer's phone, for them to recognise; never the whole number. */
    public static function phoneEnding(Customer $customer): ?string
    {
        $phone = PhoneNumber::kenyan($customer->phone) ?? preg_replace('/\D+/', '', (string) $customer->phone);

        return strlen((string) $phone) >= 7 ? substr((string) $phone, -3) : null;
    }

    private const HEADERS = [
        // One customer's money: never kept by a shared cache or the browser's history cache.
        'Cache-Control' => 'no-store, private',
        // The token is in the address: no other site learns it from a link followed from here.
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'X-Robots-Tag' => 'noindex, nofollow',
        // No script at all, no forms, no framing; only the page's own inline styles.
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
    ];

    /** The same page for a token that never existed and one that was stopped: no way to tell them apart. */
    private function notFound(): Response
    {
        return $this->secured(response()->view('statement-links.not-found', ['business' => config('billing.business')], 404));
    }

    private function secured(Response $response): Response
    {
        $response->headers->add(self::HEADERS);

        return $response;
    }
}
