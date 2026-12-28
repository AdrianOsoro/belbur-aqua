<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\SmsMessage;
use App\Models\StatementLink;
use App\Models\StatementLinkView;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingDocuments;
use App\Services\AccountAdjustmentService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\StatementLinks;
use App\Services\StatementsPdf;
use App\Sms\CustomerNotifications;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Each customer's own statement link (/s/<token>, App\Services\StatementLinks, StatementLinkController): the
 * {statement} placeholder in the bill and receipt texts (off by default, never costing a part), the public page, and
 * staff making a new link or turning it off.
 */

beforeEach(function () {
    config(['queue.default' => 'sync', 'sms.bill_review' => false, 'sms.send.bill_issued' => true, 'sms.send.payment_received' => true,
        'sms.send.leak_alert' => false, 'billing.reread_flagged' => false, 'app.url' => 'https://belbur.example',
        'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670', 'billing.business.phone' => '0711 000 000']);
    RateLimiter::clear('statement-link|127.0.0.1');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Office Wanjiru']);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);

    // A customer with two monthly bills (made by ReadingService, so each texts the customer).
    $this->customer = function (string $n, string $name, array $readings = [12, 25]): Customer {
        $customer = Customer::create(['name' => $name, 'status' => 'ACTIVE', 'phone' => '0712'.str_pad($n, 6, '0', STR_PAD_LEFT)]);
        $connection = Connection::create(['connection_number' => 'SL-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'zone' => 'North']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'SL-M-'.$n, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        foreach ($readings as $i => $value) {
            $month = Carbon::parse('2026-09-01')->addMonths($i);
            $this->travelTo($month->copy()->addDays(5));
            app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), (string) $value, $this->admin, photoPath: 'readings/dial.jpg');
        }

        return $customer;
    };
    $this->billText = fn (Customer $customer) => SmsMessage::query()->where('customer_id', $customer->id)->where('kind', 'bill_issued')->latest('id')->firstOrFail()->body;
    // A shorter bill wording, for tests about the link itself: the real one, with the customer number beside the
    // name, has no room for it once there are arrears (see "measures the real templates").
    $this->shortBill = 'Belbur Aqua: {name}, your {month} water bill: KES {bill}. {balance}. Pay by {due} to M-Pesa {pay}. Statement: {statement} Queries: {phone}';
    $this->tokenIn = function (string $body): ?string {
        return preg_match('#/s/([A-Za-z0-9]+)#', $body, $m) === 1 ? $m[1] : null;
    };
});

it('leaves the link and the words before it out of the bill text while the setting is off (the default)', function () {
    expect(config('sms.statement_links.enabled'))->toBeFalse()
        ->and(config('sms.templates.bill_issued'))->toContain('Statement: {statement} Queries: {phone}');
    $mary = ($this->customer)('1', 'Mary Wanjiku');

    $body = ($this->billText)($mary);
    expect($body)->not->toContain('Statement')->not->toContain('/s/')
        ->toContain('to M-Pesa Paybill 522533, Account 8104670#'.$mary->customer_number.'. Queries: 0711 000 000')
        ->and(StatementLink::query()->count())->toBe(0);
});

it('puts the customer\'s own link in the bill text when on, made once and kept as a hash and an encrypted copy', function () {
    config(['sms.statement_links.enabled' => true]);
    config(['sms.templates.bill_issued' => $this->shortBill]);
    $mary = ($this->customer)('1', 'Mary Wanjiku');

    $body = ($this->billText)($mary);
    $token = ($this->tokenIn)($body);
    expect($token)->toMatch('/\A[A-Za-z0-9]{11}\z/')
        ->and($body)->toContain('Statement: https://belbur.example/s/'.$token.' Queries: 0711 000 000')
        ->and(MessageTemplate::parts(Messenger::plain($body, false)))->toBeLessThanOrEqual(CustomerNotifications::TARGET_PARTS);

    $link = StatementLink::query()->sole();
    $raw = DB::table('statement_links')->where('id', $link->id)->first();
    expect($raw->token_hash)->toBe(hash('sha256', $token))
        ->and($raw->token)->not->toContain($token)
        ->and($link->token)->toBe($token)
        // Both bills' texts carry the same link: one per customer.
        ->and(SmsMessage::query()->where('customer_id', $mary->id)->where('kind', 'bill_issued')->pluck('body')->every(fn ($b) => str_contains($b, $token)))->toBeTrue();
});

it('uses the shorter address when one is set', function () {
    config(['sms.statement_links.enabled' => true, 'sms.statement_links.url' => 'https://bba.ke/']);
    config(['sms.templates.bill_issued' => $this->shortBill]);
    $mary = ($this->customer)('1', 'Mary Wanjiku');

    $token = StatementLink::query()->sole()->token;
    expect(($this->billText)($mary))->toContain('. Statement: https://bba.ke/s/'.$token.' Queries: 0711 000 000');
});

it('never makes a text cost an extra part: a 1-part receipt goes without the link, a 2-part one carries it', function () {
    // (With https://bba.ke this receipt is 156 characters with the link: still 1 part, so it would carry it.)
    config(['sms.statement_links.enabled' => true, 'sms.statement_links.url' => 'https://belburaqua.co.ke',
        'sms.templates.payment_received' => 'Belbur Aqua: {name}, we received your payment of KES {amount} ({ref}, {date}). {balance_text}. Thank you. Statement: {statement}']);
    $mary = ($this->customer)('1', 'Mary Wanjiku');
    app(PaymentService::class)->recordAndAllocate($mary, null, '500.00', 'CASH', now(), $this->admin);
    $receipt = SmsMessage::query()->where('customer_id', $mary->id)->where('kind', 'payment_received')->sole()->body;
    expect($receipt)->toEndWith('Thank you.')->not->toContain('Statement')
        ->and(MessageTemplate::parts($receipt))->toBe(1);

    // A longer receipt wording that is 2 parts anyway: the link fits in the room left.
    config(['sms.templates.payment_received' => 'Belbur Aqua: {name}, we received your payment of KES {amount} ({ref}, {date}). {balance_text}. '
        .'Keep this message as your receipt. Pay your next bill by M-Pesa {pay}. Thank you. Statement: {statement}']);
    $payment = Payment::query()->where('customer_id', $mary->id)->sole();
    $longer = app(CustomerNotifications::class)->receiptBody($payment);
    expect($longer)->toEndWith('Thank you. Statement: https://belburaqua.co.ke/s/'.StatementLink::query()->sole()->token)
        ->and(MessageTemplate::parts($longer))->toBe(2);
});

it('leaves the link out, first, when the text would not fit in 2 parts with it, and makes no link for it', function () {
    // A very long address: the link alone would push the bill text to a third part.
    config(['sms.statement_links.enabled' => true, 'sms.statement_links.url' => 'https://'.str_repeat('a', 120).'.example']);
    $mary = ($this->customer)('1', 'Mary Wanjiku');

    $body = ($this->billText)($mary);
    expect($body)->not->toContain('/s/')->not->toContain('Statement')
        // Nothing else was given up for it: the name and the Queries phone stay.
        ->toStartWith('Belbur Aqua: Mary (customer no. '.$mary->customer_number.'),')->toContain('Queries: 0711 000 000')
        ->and(MessageTemplate::parts(Messenger::plain($body, false)))->toBeLessThanOrEqual(CustomerNotifications::TARGET_PARTS)
        ->and(StatementLink::query()->count())->toBe(0);
});

it('measures the real templates: a bill with arrears keeps the customer number and goes without the link', function () {
    // The customer number beside the name (client, 23 Dec 2026) took the room the link had: the link is what goes,
    // never a third part, the number or the Queries phone.
    config(['sms.statement_links.enabled' => true, 'app.url' => 'https://belburaqua.co.ke']);
    $mary = ($this->customer)('1', 'Mary Wanjiku');
    $withLink = ($this->billText)($mary);
    config(['sms.statement_links.enabled' => false]);
    $without = app(CustomerNotifications::class)->billBody($mary->connections()->first()->bills()->latest('id')->first());

    expect($withLink)->toBe($without)->toContain('Mary (customer no. '.$mary->customer_number.')')->toContain('Queries: 0711 000 000')
        ->and(MessageTemplate::parts($without))->toBe(2);
});

it('gives no link in texts once staff turn it off, and a new one after the phone number changes', function () {
    config(['sms.statement_links.enabled' => true]);
    $mary = ($this->customer)('1', 'Mary Wanjiku', [12]);
    $first = StatementLink::query()->sole();

    // A new way of writing the same number is not a new number.
    $mary->update(['phone' => '+254 712 000 001']);
    expect($first->fresh()->revoked_at)->toBeNull();

    $mary->update(['phone' => '0799 123 456']);
    expect($first->fresh())->revoked_reason->toBe('phone_changed')->revoked_at->not->toBeNull();
    $this->get('/s/'.$first->token)->assertNotFound();
    $bill = $mary->connections()->first()->bills()->first();
    $next = ($this->tokenIn)(app(CustomerNotifications::class)->billBody($bill));
    expect($next)->not->toBeNull()->not->toBe($first->token);

    app(StatementLinks::class)->turnOff($mary, $this->admin);
    expect(app(CustomerNotifications::class)->billBody($bill))->not->toContain('/s/')->not->toContain('Statement')
        ->and(StatementLink::query()->whereNull('revoked_at')->count())->toBe(0);
});

it('stops the link however the phone number changes, even by a mass update with no model event', function () {
    config(['sms.statement_links.enabled' => true]);
    $mary = ($this->customer)('1', 'Mary Wanjiku', [12]);
    $link = StatementLink::query()->sole();
    expect($link->phone)->toBe('+254712000001');
    $bill = $mary->connections()->first()->bills()->first();

    // The same number written another way, as an import might: still the same link, still opens.
    DB::table('customers')->where('id', $mary->id)->update(['phone' => '+254 712 000 001']);
    $this->get('/s/'.$link->token)->assertOk();
    expect(app(CustomerNotifications::class)->billBody($bill))->toContain('/s/'.$link->token);

    // A different number by a query-builder update (an import): no model event, no revoke hook.
    DB::table('customers')->where('id', $mary->id)->update(['phone' => '0799 123 456']);
    expect($link->fresh()->revoked_at)->toBeNull();
    $notFound = $this->get('/s/Zz9Zz9Zz9Zz')->assertNotFound()->getContent();
    expect($this->get('/s/'.$link->token)->assertNotFound()->getContent())->toBe($notFound)
        ->and(StatementLinkView::query()->count())->toBe(1);

    $this->actingAs($this->admin);
    Livewire::test('admin.customers.statement-link', ['customerId' => $mary->id])
        ->assertSee('The phone number changed: make a new link')->assertDontSee('/s/'.$link->token);

    // The next bill text never carries the old link; it gets a new one, made for the new number.
    $body = app(CustomerNotifications::class)->billBody($bill);
    expect($body)->not->toContain('/s/'.$link->token)
        ->and($link->fresh()->revoked_reason)->toBe('phone_changed');
    $new = StatementLink::query()->whereNull('revoked_at')->sole();
    expect($new->phone)->toBe('+254799123456')->and($body)->toContain('/s/'.$new->token);
    $this->get('/s/'.$new->token)->assertOk();
});

it('shows the customer their balance, latest bills, statement and how to pay, and nothing more', function () {
    config(['sms.statement_links.enabled' => true]);
    $mary = ($this->customer)('1', 'Mary Wanjiku Kamau', [12, 25]);
    $other = ($this->customer)('2', 'Peter Otieno', [77]);
    app(PaymentService::class)->recordAndAllocate($mary, null, '345.67', 'MPESA', now(), $this->admin, transactionReference: 'UKS7Q2B9XZ');
    app(PaymentService::class)->recordAndAllocate($other, null, '9876.54', 'CASH', now(), $this->admin);
    $token = StatementLink::query()->where('customer_id', $mary->id)->sole()->token;

    $response = $this->get('/s/'.$token)->assertOk();
    // 12 m³ then 13 m³ at KES 100, less KES 345.67 paid.
    $response->assertSee('Mary, your water account')->assertSee('Customer number '.$mary->customer_number)
        ->assertSee('KES 2,154.33', false)->assertSee('to pay')
        ->assertSee('522533')->assertSee('8104670#'.$mary->customer_number)
        ->assertSee('Oct 2026')->assertSee('Sep 2026')->assertSee('12 to 25')->assertSee('KES 1,300.00', false)
        ->assertSee('UKS7Q2B9XZ')->assertSee('KES 345.67', false)
        ->assertSee('texts go to the phone ending 001');
    // Not the surname, not the phone in full, not who recorded the payment, nothing of another customer.
    $response->assertDontSee('Kamau')->assertDontSee('0712000001')->assertDontSee('712000001')->assertDontSee('Office Wanjiru')
        ->assertDontSee('Peter')->assertDontSee('9,876.54')->assertDontSee('SL-CON-2')->assertDontSee('7,700.00')
        ->assertDontSee('<script', false);
});

it('offers the PDF only when Typst is installed, with the first name and the phone ending only', function () {
    config(['sms.statement_links.enabled' => true, 'billing.typst_binary' => '/nonexistent/typst']);
    $mary = ($this->customer)('1', 'Mary Wanjiku Kamau', [12]);
    $token = StatementLink::query()->sole()->token;
    $this->get('/s/'.$token)->assertOk()->assertDontSee('Download the full statement (PDF)');
    $this->get('/s/'.$token.'/pdf')->assertNotFound()->assertSee('This link does not work');

    $statement = app(StatementsPdf::class)->statementLinkData($mary, '001')['statements'][0];
    expect($statement['customer_name'])->toBe('Mary')->and($statement['phone'])->toBe('Phone ending 001')
        ->and(json_encode($statement))->not->toContain('Kamau')->not->toContain('712000001');

    $typst = getenv('TYPST_BINARY');
    if ($typst === false || ! is_executable($typst)) {
        $this->markTestSkipped('TYPST_BINARY is not set to an installed Typst.');
    }
    config(['billing.typst_binary' => $typst]);
    $this->get('/s/'.$token)->assertOk()->assertSee('Download the full statement (PDF)');
    $response = $this->get('/s/'.$token.'/pdf')->assertOk();
    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('.pdf')
        ->and($response->getContent())->toStartWith('%PDF')
        ->and(StatementLinkView::query()->where('what', 'pdf')->count())->toBe(1);

    // Kept for 2 minutes: asked again (from anywhere), Typst does not run again, until the balance changes.
    $made = RateLimiter::attempts('statement-link-pdf-made');
    expect($this->get('/s/'.$token.'/pdf', ['REMOTE_ADDR' => '197.248.10.21'])->assertOk()->getContent())->toBe($response->getContent())
        ->and(RateLimiter::attempts('statement-link-pdf-made'))->toBe($made);
    app(PaymentService::class)->recordAndAllocate($mary, null, '100.00', 'CASH', now(), $this->admin);
    $this->travel(61)->seconds(); // (3 PDFs a minute per link)
    $made = RateLimiter::attempts('statement-link-pdf-made');
    $this->get('/s/'.$token.'/pdf', ['REMOTE_ADDR' => '197.248.10.22'])->assertOk();
    expect(RateLimiter::attempts('statement-link-pdf-made'))->toBe($made + 1);
});

it('logs each opening with the time and a keyed hash of the address, never the address', function () {
    config(['sms.statement_links.enabled' => true]);
    $mary = ($this->customer)('1', 'Mary Wanjiku', [12]);
    $link = StatementLink::query()->sole();
    $this->travelTo(Carbon::parse('2026-12-04 08:15', 'UTC'));

    $this->get('/s/'.$link->token, ['REMOTE_ADDR' => '197.248.10.20'])->assertOk();
    $this->get('/s/'.$link->token)->assertOk();

    $views = StatementLinkView::query()->orderBy('id')->get();
    expect($views)->toHaveCount(2)
        ->and($views[0]->ip_hash)->toBe(StatementLinks::ipHash('197.248.10.20'))->not->toContain('197.248')
        ->and($views[0]->what)->toBe('page')
        ->and($views[0]->viewed_at->utc()->format('Y-m-d H:i'))->toBe('2026-12-04 08:15')
        ->and($link->fresh()->opens)->toBe(2)
        ->and($link->fresh()->last_opened_at->utc()->format('Y-m-d H:i'))->toBe('2026-12-04 08:15');
});

it('answers a wrong, malformed or stopped link with the very same not-found page, and logs nothing', function () {
    config(['sms.statement_links.enabled' => true]);
    $mary = ($this->customer)('1', 'Mary Wanjiku', [12]);
    $stopped = StatementLink::query()->sole()->token;
    app(StatementLinks::class)->replace($mary, $this->admin);

    $pages = [];
    foreach (['/s/'.$stopped, '/s/'.$stopped.'/pdf', '/s/Ab3xK9pQ2mZ', '/s/'.strtolower($stopped), '/s/short', '/s/'.$stopped.'x', "/s/'%20OR%201=1"] as $path) {
        $response = $this->get($path)->assertNotFound();
        expect($response->headers->getCookies())->toBe([])
            ->and($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
            ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
        $pages[] = $response->getContent();
    }
    expect(array_unique($pages))->toHaveCount(1)
        ->and($pages[0])->toContain('This link does not work')->not->toContain('Mary')
        ->and(StatementLinkView::query()->count())->toBe(0);
});

it('serves the page with no session, no cookies and strict headers', function () {
    config(['sms.statement_links.enabled' => true, 'session.driver' => 'database']);
    ($this->customer)('1', 'Mary Wanjiku', [12]);
    $token = StatementLink::query()->sole()->token;
    DB::table('sessions')->delete();

    $response = $this->get('/s/'.$token)->assertOk();
    expect(DB::table('sessions')->count())->toBe(0)
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->not->toContain('script-src');
});

it('limits how often one address can try links, right or wrong', function () {
    config(['sms.statement_links.enabled' => true]);
    ($this->customer)('1', 'Mary Wanjiku', [12]);
    $token = StatementLink::query()->sole()->token;

    foreach (range(1, 59) as $n) {
        $this->get('/s/Wrong'.str_pad((string) $n, 6, '0', STR_PAD_LEFT))->assertNotFound();
    }
    $this->get('/s/'.$token)->assertOk();
    $this->get('/s/'.$token)->assertTooManyRequests();
    $this->get('/s/Wrong999999')->assertTooManyRequests();
});

it('limits each link on its own address, so customers behind one address do not block each other', function () {
    config(['sms.statement_links.enabled' => true]);
    ($this->customer)('1', 'Mary Wanjiku', [12]);
    ($this->customer)('2', 'Peter Otieno', [7]);
    [$mary, $peter] = StatementLink::query()->orderBy('id')->pluck('token')->all();
    $carrier = ['REMOTE_ADDR' => '105.160.1.1']; // a mobile carrier's NAT: many phones, one address

    foreach (range(1, 20) as $n) {
        $this->get('/s/'.$mary, $carrier)->assertOk();
    }
    $this->get('/s/'.$mary, $carrier)->assertTooManyRequests();
    $this->get('/s/'.$peter, $carrier)->assertOk();
    $this->get('/s/'.$mary, ['REMOTE_ADDR' => '197.248.10.20'])->assertOk();
});

it('limits the PDF to 3 a minute per link, from any address', function () {
    // Without Typst every answer is "not found", but each is counted all the same.
    config(['sms.statement_links.enabled' => true, 'billing.typst_binary' => '/nonexistent/typst']);
    ($this->customer)('1', 'Mary Wanjiku', [12]);
    ($this->customer)('2', 'Peter Otieno', [7]);
    [$mary, $peter] = StatementLink::query()->orderBy('id')->pluck('token')->all();

    foreach (['197.248.10.1', '197.248.10.2', '197.248.10.3'] as $ip) {
        $this->get('/s/'.$mary.'/pdf', ['REMOTE_ADDR' => $ip])->assertNotFound();
    }
    $this->get('/s/'.$mary.'/pdf', ['REMOTE_ADDR' => '197.248.10.4'])->assertTooManyRequests();
    $this->get('/s/'.$peter.'/pdf', ['REMOTE_ADDR' => '197.248.10.4'])->assertNotFound();
    $this->get('/s/'.$mary, ['REMOTE_ADDR' => '197.248.10.4'])->assertOk(); // the page is counted apart
});

it('makes at most 60 statement PDFs a minute in all', function () {
    config(['sms.statement_links.enabled' => true]);
    ($this->customer)('1', 'Mary Wanjiku', [12]);
    $token = StatementLink::query()->sole()->token;
    $typst = getenv('TYPST_BINARY');
    if ($typst === false || ! is_executable($typst)) {
        $this->markTestSkipped('TYPST_BINARY is not set to an installed Typst.');
    }
    config(['billing.typst_binary' => $typst]);
    foreach (range(1, 60) as $n) {
        RateLimiter::hit('statement-link-pdf-made', 60);
    }

    $this->get('/s/'.$token.'/pdf')->assertTooManyRequests()->assertSee('Many statements are being made right now. Please try again in a minute.')
        ->assertHeader('Retry-After', '60');
});

it('does not count link previews and robots as openings, and keeps openings for 12 months', function () {
    config(['sms.statement_links.enabled' => true]);
    ($this->customer)('1', 'Mary Wanjiku', [12]);
    $link = StatementLink::query()->sole();

    foreach (['WhatsApp/2.23.20.0 A', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'Twitterbot/1.0',
        'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)', 'TelegramBot (like TwitterBot)',
        'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; bingbot/2.0)',
        'SomeCrawler/1.0', 'Link Preview Fetcher'] as $robot) {
        $this->get('/s/'.$link->token, ['HTTP_USER_AGENT' => $robot])->assertOk();
    }
    expect(StatementLinkView::query()->count())->toBe(0)->and($link->fresh()->opens)->toBe(0);

    // A customer's phone, including one whose make ends in "bot".
    $this->get('/s/'.$link->token, ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 10; CUBOT X30) AppleWebKit/537.36 Chrome/119.0 Mobile Safari/537.36'])->assertOk();
    expect(StatementLinkView::query()->count())->toBe(1)->and($link->fresh()->opens)->toBe(1);

    // The nightly housekeeping deletes openings older than 12 months, and only those.
    StatementLinkView::query()->create(['statement_link_id' => $link->id, 'viewed_at' => now()->subMonths(13), 'ip_hash' => 'x', 'what' => 'page']);
    StatementLinkView::query()->create(['statement_link_id' => $link->id, 'viewed_at' => now()->subMonths(11), 'ip_hash' => 'x', 'what' => 'page']);
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'prune-statement-link-views');
    expect($event)->not->toBeNull();
    $event->run(app());
    expect(StatementLinkView::query()->count())->toBe(2)
        ->and(StatementLinkView::query()->where('viewed_at', '<', now()->subMonths(12))->exists())->toBeFalse();
});

it('makes tokens of 11 letters and digits that do not repeat', function () {
    // (40, not hundreds: customer numbers come from a database sequence no test rolls back, and the suite's other
    // tests expect it to stay within five digits.)
    $customers = Customer::factory()->count(40)->create();
    $tokens = $customers->map(fn (Customer $c) => app(StatementLinks::class)->replace($c, null)[1]);

    expect($tokens->unique())->toHaveCount(40)
        ->and($tokens->every(fn (string $t) => preg_match('/\A[A-Za-z0-9]{11}\z/', $t) === 1))->toBeTrue()
        // Mixed case and digits are all used (62 symbols, about 65 bits a token).
        ->and(count(count_chars($tokens->join(''), 1)))->toBeGreaterThan(55);
});

it('lets staff copy the link, make a new one (the old one stops) and turn it off, and shows when it was opened', function () {
    config(['sms.statement_links.enabled' => true]);
    $mary = ($this->customer)('1', 'Mary Wanjiku', [12]);
    $old = StatementLink::query()->sole()->token;
    $this->get('/s/'.$old)->assertOk();
    $this->actingAs($this->admin);

    Livewire::test('admin.customers.statement-link', ['customerId' => $mary->id])
        ->assertSee('https://belbur.example/s/'.$old)->assertSee('Opened 1 time')->assertSee('In bill texts')
        ->call('askReplace')->call('replace');

    $new = StatementLink::query()->whereNull('revoked_at')->sole();
    expect($new->token)->not->toBe($old)->and($new->created_by)->toBe($this->admin->id);
    $this->get('/s/'.$old)->assertNotFound();
    $this->get('/s/'.$new->token)->assertOk();

    Livewire::test('admin.customers.statement-link', ['customerId' => $mary->id])
        ->assertSee('https://belbur.example/s/'.$new->token)->assertDontSee($old)
        ->call('askTurnOff')->call('turnOff')
        ->assertSee('No working link: turned off')->assertSee('Make a link');
    $this->get('/s/'.$new->token)->assertNotFound();
});

it('keeps the staff controls to administrators', function () {
    $mary = Customer::factory()->create();
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]));

    Livewire::test('admin.customers.statement-link', ['customerId' => $mary->id])->assertForbidden();
});

it('accepts {statement} in the bill and receipt texts only', function () {
    Settings::save(['sms.templates.bill_issued' => 'Belbur Aqua: {name}, bill KES {bill}. Statement: {statement}'], $this->admin);
    expect(config('sms.templates.bill_issued'))->toContain('{statement}');

    expect(fn () => Settings::save(['sms.templates.overdue_reminder' => 'Belbur Aqua: {name}, pay. {statement}'], $this->admin))
        ->toThrow(ValidationException::class);
});

it('shows adjustments by a fixed name only, never what staff typed, on the page and the PDF', function () {
    config(['sms.statement_links.enabled' => true]);
    $mary = ($this->customer)('1', 'Mary Wanjiku', [12]);
    $adjustments = app(AccountAdjustmentService::class);
    $adjustments->record($mary, 'DEBIT_ADJUSTMENT', '50.00', now(), $this->admin, 'Meter tampering fine per Otieno', reference: 'Fine - neighbour complained');
    $adjustments->record($mary, 'CREDIT_ADJUSTMENT', '20.00', now(), $this->admin, 'Goodwill', reference: 'Per Office Wanjiru', category: 'WRITE_OFF');
    $token = StatementLink::query()->sole()->token;

    $this->get('/s/'.$token)->assertOk()->assertSee('Debit adjustment')->assertSee('Debt written off')
        ->assertDontSee('neighbour')->assertDontSee('Office Wanjiru')->assertDontSee('Otieno')->assertDontSee('tampering');
    $pdf = json_encode(app(StatementsPdf::class)->statementLinkData($mary, '001'));
    expect($pdf)->toContain('Debit adjustment')->toContain('Debt written off')->not->toContain('neighbour')->not->toContain('Office Wanjiru');

    // A kind of adjustment with no customer name yet is "Account adjustment", never its code.
    expect(BillingDocuments::publicLabel('SOMETHING_NEW'))->toBe('Account adjustment')
        ->and(BillingDocuments::publicReference('SOMETHING_NEW', 'typed by staff'))->toBeNull()
        ->and(BillingDocuments::publicReference('PAYMENT', 'UKS7Q2B9XZ'))->toBe('UKS7Q2B9XZ');

    // The staff statement still shows the reference.
    $staff = json_encode(app(StatementsPdf::class)->data([$mary->id], 'Statement'));
    expect($staff)->toContain('Fine - neighbour complained');
});

it('shows both ways to pay on the statement link when a second Paybill is offered', function () {
    config(['sms.statement_links.enabled' => true]);
    config(['sms.templates.bill_issued' => $this->shortBill]);
    $mary = ($this->customer)('1', 'Mary Wanjiku');
    $url = '/s/'.($this->tokenIn)(($this->billText)($mary));
    $this->get($url)->assertOk()->assertSee('522533')->assertDontSee('Use either of these');
    config(['billing.business.mpesa_own_paybill' => '600123', 'billing.business.mpesa_own_first' => true]);
    $this->get($url)->assertOk()->assertSee('Use either of these')->assertSeeInOrder(['Recommended', '600123', (string) $mary->customer_number, 'Or', '522533', '8104670#'.$mary->customer_number]);
});

it('says when to pay, and that a credit covers a bill not paid on its own', function () {
    config(['sms.statement_links.enabled' => true]);
    $mary = ($this->customer)('1', 'Mary Wanjiku Kamau', [12, 25]);
    $page = '/s/'.StatementLink::query()->where('customer_id', $mary->id)->sole()->token;
    $firstDue = Bill::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $mary->id))->min('due_date');

    $this->travelTo(Carbon::parse($firstDue)->subDays(2)->setTime(9, 0));
    $this->get($page)->assertSee('Please pay by '.Carbon::parse($firstDue)->format('j M Y').'.');
    $this->travelTo(Carbon::parse($firstDue)->addDays(2)->setTime(9, 0));
    $this->get($page)->assertSee('Please pay now. Some of it was due on '.Carbon::parse($firstDue)->format('j M Y').'.');

    AccountAdjustment::create(['customer_id' => $mary->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '2500.00', 'adjustment_date' => now(), 'reason' => 'Test', 'created_by' => $this->admin->id]);
    $this->get($page)->assertSee('Fully paid')->assertSee('Covered by credit')->assertDontSee('Not yet')->assertDontSee('Please pay');
});
