<?php

use App\Health\DataHealth;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Queries\FuzzyMatchExport;
use App\Services\DataHealthService;
use App\Services\FuzzyMatchService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Likely customers for unmatched M-Pesa payments, and customer records that are probably one person, with
 * fuzzy-match (belbur-aqua-rust). With FUZZY_MATCH_BINARY set to a built fuzzy-match, the whole run is tested on
 * customers, bills and payments the app made.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['billing.business.mpesa_account' => '8104670', 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Fuzzy', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    // A customer with one connection and October's bill for 5 m³ (KES 500.00).
    $this->customer = function (string $number, string $name, ?string $phone, ?string $address = null, array $extra = []): Customer {
        $customer = Customer::create(['customer_number' => $number, 'name' => $name, 'status' => 'ACTIVE', 'phone' => $phone, ...$extra]);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE',
            'connected_at' => '2026-01-01', 'address' => $address]);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '5', $this->admin);

        return $customer;
    };
    // A payment from Safaricom whose account matched nobody.
    $this->unmatched = function (string $receipt, string $account, string $amount, string $first, string $last, string $msisdn): MpesaTransaction {
        $payment = app(MpesaPayments::class)->receiveNotification(['TransID' => $receipt, 'TransAmount' => $amount, 'TransTime' => '20261119100000',
            'BillRefNumber' => $account, 'FirstName' => $first, 'LastName' => $last, 'MSISDN' => $msisdn]);
        expect($payment->status)->toBe(MpesaTransaction::NEEDS_REVIEW);

        return $payment;
    };
    $this->binary = function (): string {
        $binary = getenv('FUZZY_MATCH_BINARY');
        if ($binary === false || ! is_executable($binary)) {
            $this->markTestSkipped('FUZZY_MATCH_BINARY is not set to a built fuzzy-match.');
        }
        config(['mpesa.fuzzy_match_binary' => $binary]);

        return $binary;
    };
});

it('exports the unmatched payments and active customers with only what the comparison needs', function () {
    $jane = ($this->customer)('12345', 'Jane Wanjiru Mwangi', '+254 712 345 678', 'Plot 12 Kiambu Road',
        ['alt_phone' => '0722 000 111', 'id_number' => '23456789', 'email' => 'jane@example.com', 'kra_pin' => 'A123456789Z', 'landlord_name' => 'Landlord Person']);
    $jane->forceFill(['previous_customer_number' => 'CUS-0042'])->save();
    ($this->customer)('99999', 'Gone Customer', '0799999999')->update(['status' => 'INACTIVE']);
    app(PaymentService::class)->recordAndAllocate($jane, null, '200.00', 'CASH', now()->subDays(3), $this->admin);
    // (Her own phone would have matched her already: this is a number the app does not know.)
    $payment = ($this->unmatched)('SKA1B2C3D4', '12354', '300.00', 'JANE', 'MWANGI', '254711000333');
    // Already dealt with: not sent.
    ($this->unmatched)('SKA1B2C3D5', '77777', '100.00', 'SOMEONE', 'ELSE', '254700000000')->update(['status' => MpesaTransaction::IGNORED]);

    $export = app(FuzzyMatchExport::class)->build();

    expect($export['format'])->toBe(1)
        ->and($export['customers'])->toBe([[
            'id' => $jane->id, 'numbers' => ['12345', 'CUS0042', 'CON12345'], 'name' => 'Jane Wanjiru Mwangi',
            'phones' => ['712345678', '722000111'], 'addresses' => ['Plot 12 Kiambu Road'],
            'recent_payments' => ['200.00'], 'open_bills' => ['300.00'], 'owed' => '300.00',
        ]])
        ->and($export['payments'])->toBe([[
            'id' => $payment->id, 'account' => '12354', 'payer_name' => 'JANE MWANGI', 'payer_phone' => '711000333', 'amount' => '300.00',
        ]]);
    $json = json_encode($export, JSON_THROW_ON_ERROR);
    foreach (['23456789', 'jane@example.com', 'A123456789Z', 'Landlord Person', 'Gone Customer'] as $private) {
        expect($json)->not->toContain($private);
    }
});

it('reads the payer phone and name from statement and Safaricom payer details', function (?string $payer, ?string $phone, ?string $name) {
    expect(FuzzyMatchExport::payerPhone($payer))->toBe($phone)
        ->and(FuzzyMatchExport::payerName($payer))->toBe($name);
})->with([
    'KCB statement, hidden middle' => ['MPS 2547****678 UGC11BX7C2 JANE W MWANGI 8104670', '7*678', 'JANE W MWANGI'],
    'M-Pesa portal' => ['2547****678 - ALICE W', '7*678', 'ALICE W'],
    'Safaricom notification' => ['JANE MWANGI (254712345678)', '712345678', 'JANE MWANGI'],
    'spaces in the number' => ['0712 345 678 Jane', '712345678', 'JANE'],
    'hashed number (newer notifications)' => ['JANE (8f14e45fceea167a5a36dedd4bea2543)', null, 'JANE'],
    'nothing' => [null, null, null],
]);

it('keeps the suggestions and duplicates, replacing the last run and skipping what has changed since', function () {
    $jane = ($this->customer)('12345', 'Jane Mwangi', '0712345678');
    $peter = ($this->customer)('67890', 'Peter Otieno', '0722000111');
    $gone = ($this->customer)('55555', 'Gone Customer', '0733000222');
    $payment = ($this->unmatched)('SKA1B2C3D4', '12354', '500.00', 'JANE', 'MWANGI', '254799999999');
    $dealtWith = ($this->unmatched)('SKA1B2C3D5', '67809', '500.00', 'PETER', 'OTIENO', '254788888888');
    $dealtWith->update(['status' => MpesaTransaction::IGNORED]);
    $gone->update(['status' => 'INACTIVE']);
    $candidate = fn (int $id, string $confidence = 'likely') => ['customer_id' => $id, 'confidence' => $confidence, 'score' => 0.6, 'reasons' => ['Because.']];
    $service = app(FuzzyMatchService::class);

    $kept = $service->keep(['format' => 1, 'suggestions' => [
        ['transaction_id' => $payment->id, 'candidates' => [$candidate($gone->id, 'very likely'), $candidate($jane->id), $candidate($peter->id, 'possible')]],
        ['transaction_id' => $dealtWith->id, 'candidates' => [$candidate($peter->id)]],
    ], 'duplicates' => [
        ['customer_ids' => [$jane->id, $peter->id], 'confidence' => 'possible', 'reasons' => ['They have the same phone number.']],
        ['customer_ids' => [$jane->id, $gone->id], 'confidence' => 'likely', 'reasons' => ['x']],
    ]]);

    expect($kept)->toBe(['suggestions' => 1, 'many_fit' => 0, 'duplicates' => 1])
        ->and(DB::table('payment_suggestions')->orderBy('rank')->get(['mpesa_transaction_id', 'customer_id', 'rank', 'confidence'])->map(fn ($r) => (array) $r)->all())
        ->toBe([
            ['mpesa_transaction_id' => $payment->id, 'customer_id' => $jane->id, 'rank' => 1, 'confidence' => 'likely'],
            ['mpesa_transaction_id' => $payment->id, 'customer_id' => $peter->id, 'rank' => 2, 'confidence' => 'possible'],
        ]);

    // The next run replaces it: what is no longer found is no longer shown.
    expect($service->keep(['format' => 1, 'suggestions' => [], 'duplicates' => []]))->toBe(['suggestions' => 0, 'many_fit' => 0, 'duplicates' => 0])
        ->and(DB::table('payment_suggestions')->count())->toBe(0)
        ->and(DB::table('likely_duplicate_customers')->count())->toBe(0);
});

it('refuses a report it cannot read, and keeps the last one', function (array $report) {
    $jane = ($this->customer)('12345', 'Jane Mwangi', '0712345678');
    $payment = ($this->unmatched)('SKA1B2C3D4', '12354', '500.00', 'JANE', 'MWANGI', '254799999999');
    $service = app(FuzzyMatchService::class);
    $service->keep(['format' => 1, 'suggestions' => [['transaction_id' => $payment->id, 'candidates' => [
        ['customer_id' => $jane->id, 'confidence' => 'likely', 'score' => 0.6, 'reasons' => ['Because.']],
    ]]], 'duplicates' => []]);

    expect(fn () => $service->keep($report))->toThrow(RuntimeException::class)
        ->and(DB::table('payment_suggestions')->count())->toBe(1);
})->with([
    'another format' => [['format' => 2, 'suggestions' => [], 'duplicates' => []]],
    'no suggestions list' => [['format' => 1, 'duplicates' => []]],
    'a confidence of its own' => [['format' => 1, 'suggestions' => [['transaction_id' => 1, 'candidates' => [['customer_id' => 1, 'confidence' => 'certain', 'score' => 0.9, 'reasons' => ['x']]]]], 'duplicates' => []]],
    'a score above 1' => [['format' => 1, 'suggestions' => [['transaction_id' => 1, 'candidates' => [['customer_id' => 1, 'confidence' => 'likely', 'score' => 7, 'reasons' => ['x']]]]], 'duplicates' => []]],
    'no reasons' => [['format' => 1, 'suggestions' => [['transaction_id' => 1, 'candidates' => [['customer_id' => 1, 'confidence' => 'likely', 'score' => 0.5, 'reasons' => []]]]], 'duplicates' => []]],
    'more than three customers' => [['format' => 1, 'suggestions' => [['transaction_id' => 1, 'candidates' => array_map(fn ($i) => ['customer_id' => $i, 'confidence' => 'likely', 'score' => 0.5, 'reasons' => ['x']], [1, 2, 3, 4])]], 'duplicates' => []]],
    'the same customer twice' => [['format' => 1, 'suggestions' => [['transaction_id' => 1, 'candidates' => array_map(fn ($i) => ['customer_id' => $i, 'confidence' => 'likely', 'score' => 0.5, 'reasons' => ['x']], [1, 1])]], 'duplicates' => []]],
    'a pair out of order' => [['format' => 1, 'suggestions' => [], 'duplicates' => [['customer_ids' => [9, 3], 'confidence' => 'likely', 'reasons' => ['x']]]]],
    'a pair of one' => [['format' => 1, 'suggestions' => [], 'duplicates' => [['customer_ids' => [3], 'confidence' => 'likely', 'reasons' => ['x']]]]],
    'a pair twice' => [['format' => 1, 'suggestions' => [], 'duplicates' => array_fill(0, 2, ['customer_ids' => [3, 9], 'confidence' => 'likely', 'reasons' => ['x']])]],
    // (The later one silently replaced the earlier.)
    'the same payment twice' => [['format' => 1, 'suggestions' => [
        ['transaction_id' => 1, 'candidates' => [['customer_id' => 1, 'confidence' => 'likely', 'score' => 0.6, 'reasons' => ['x']]]],
        ['transaction_id' => 1, 'candidates' => [['customer_id' => 2, 'confidence' => 'likely', 'score' => 0.6, 'reasons' => ['x']]]],
    ], 'duplicates' => []]],
    'very likely after the first' => [['format' => 1, 'suggestions' => [['transaction_id' => 1, 'candidates' => [
        ['customer_id' => 1, 'confidence' => 'likely', 'score' => 0.9, 'reasons' => ['x']], ['customer_id' => 2, 'confidence' => 'very likely', 'score' => 0.8, 'reasons' => ['x']],
    ]]], 'duplicates' => []]],
    'many fit, and customers too' => [['format' => 1, 'suggestions' => [['transaction_id' => 1, 'many_fit' => 20, 'candidates' => [
        ['customer_id' => 1, 'confidence' => 'possible', 'score' => 0.3, 'reasons' => ['x']],
    ]]], 'duplicates' => []]],
    'many fit, but three' => [['format' => 1, 'suggestions' => [['transaction_id' => 1, 'many_fit' => 3, 'candidates' => []]], 'duplicates' => []]],
]);

it('says how many customers fit, and offers none, when too many fit about as well', function () {
    $this->travelBack();
    ($this->customer)('12345', 'John Kamau', '0712345678');
    $payment = ($this->unmatched)('SKA1B2C3D4', '99999', '500.00', 'JOHN', 'KAMAU', '254799999999');
    expect(app(FuzzyMatchService::class)->keep(['format' => 1, 'suggestions' => [['transaction_id' => $payment->id, 'many_fit' => 20, 'candidates' => []]], 'duplicates' => []]))
        ->toBe(['suggestions' => 0, 'many_fit' => 1, 'duplicates' => 0]);

    Livewire::actingAs($this->admin)->test('admin.payments.mpesa')
        ->assertSee('20 customers fit this payment about as well, so none is suggested. Search for the customer with Assign.')
        // Not even the page's own name suggestion: three of twenty by name would hide the rest.
        ->assertDontSee('Assign to John Kamau');
});

it('lists likely duplicate customers on the data health page, most likely first, with the reasons', function () {
    $a = ($this->customer)('11111', 'Jane Mwangi', '0712345678');
    $b = ($this->customer)('22222', 'JANE MWANGI', '0712345678');
    $c = ($this->customer)('33333', 'Peter Otieno', '0722000111');
    $d = ($this->customer)('44444', 'Mary Atieno', '0722000111');
    app(FuzzyMatchService::class)->keep(['format' => 1, 'suggestions' => [], 'duplicates' => [
        ['customer_ids' => [$c->id, $d->id], 'confidence' => 'possible', 'reasons' => ['They have the same phone number.', 'They each have a connection at the same address.']],
        ['customer_ids' => [$a->id, $b->id], 'confidence' => 'very likely', 'reasons' => ['Their names are the same.', 'They have the same phone number.']],
    ]]);

    $check = app(DataHealth::class)->get('likely_duplicate_customers');
    $rows = $check->order(DB::query()->fromSub($check->query(), 'findings'))->get();

    expect($rows->pluck('record_id')->all())->toBe([$a->id.':'.$b->id, $c->id.':'.$d->id])
        ->and($rows[0]->reference)->toBe('11111 and 22222')
        ->and($rows[0]->customer_name)->toBe('Jane Mwangi')
        ->and($rows[0]->expected)->toBe('Very likely the same person as JANE MWANGI (22222)')
        ->and($rows[0]->actual)->toBe('Their names are the same. They have the same phone number.')
        ->and($rows[1]->expected)->toBe('Possible the same person as Mary Atieno (44444)')
        ->and(app(DataHealthService::class)->count('likely_duplicate_customers'))->toBe(2);

    // A record deactivated since (merged by hand) is no longer listed.
    $b->update(['status' => 'INACTIVE']);
    expect($check->query()->count())->toBe(1);
});

it('shows a suggestion with its confidence and reasons, and assigns it only when confirmed', function () {
    $this->travelBack(); // Livewire's own clock
    $jane = ($this->customer)('12345', 'Jane Mwangi', '0712345678');
    $payment = ($this->unmatched)('SKA1B2C3D4', '12354', '500.00', 'JANE', 'MWANGI', '254799999999');
    app(FuzzyMatchService::class)->keep(['format' => 1, 'suggestions' => [['transaction_id' => $payment->id, 'candidates' => [
        ['customer_id' => $jane->id, 'confidence' => 'very likely', 'score' => 0.91,
            'reasons' => ["The account typed, 12354, is this customer's number 12345 with two neighbouring digits swapped.", 'KES 500 is exactly what this customer owes in all.']],
    ]]], 'duplicates' => []]);

    $page = Livewire::actingAs($this->admin)->test('admin.payments.mpesa')
        ->assertSee('Assign to Jane Mwangi · 12345')
        ->assertSee('Very likely')
        ->assertSee('As of ')
        ->assertSee("The account typed, 12354, is this customer's number 12345 with two neighbouring digits swapped.")
        ->assertDontSee('0.91');
    // Shown once, though the app's own suggestions (the name) would offer her too.
    expect(substr_count($page->html(), 'Assign to Jane Mwangi'))->toBe(1);

    $page->call('askAssignTo', $payment->id, $jane->id)->assertDispatched('modal-show', name: 'confirm-mpesa-action');
    expect($payment->fresh()->status)->toBe(MpesaTransaction::NEEDS_REVIEW);

    $page->call('confirmPending')->assertHasNoErrors();
    expect($payment->fresh())->status->toBe(MpesaTransaction::RECORDED)->customer_id->toBe($jane->id)
        ->and(Payment::query()->where('transaction_reference', 'SKA1B2C3D4')->sole()->customer_id)->toBe($jane->id);
});

it('refuses a suggestion whose customer was closed after the page was loaded, and records nothing', function () {
    $this->travelBack();
    $jane = ($this->customer)('12345', 'Jane Mwangi', '0712345678');
    $payment = ($this->unmatched)('SKA1B2C3D4', '12354', '500.00', 'SOMEONE', 'ELSE', '254799999999');
    app(FuzzyMatchService::class)->keep(['format' => 1, 'suggestions' => [['transaction_id' => $payment->id, 'candidates' => [
        ['customer_id' => $jane->id, 'confidence' => 'likely', 'score' => 0.6, 'reasons' => ['Because of the number.']],
    ]]], 'duplicates' => []]);
    $page = Livewire::actingAs($this->admin)->test('admin.payments.mpesa')->assertSee('Assign to Jane Mwangi · 12345')
        ->call('askAssignTo', $payment->id, $jane->id);

    // Meanwhile another administrator closes her account (merged into another record).
    $jane->update(['status' => 'INACTIVE']);
    $page->call('confirmPending')
        ->assertHasErrors('customer')
        ->assertSee('Jane Mwangi (12345) was closed after this page was loaded, so nothing was recorded. Choose who this payment is for.');

    expect($payment->fresh()->status)->toBe(MpesaTransaction::NEEDS_REVIEW)
        ->and(Payment::query()->where('transaction_reference', 'SKA1B2C3D4')->exists())->toBeFalse();
});

it('runs hourly in office hours and once before the nightly data health scan', function () {
    // The schedule as the scheduler builds it at that moment (Laravel reads the clock for between() when the
    // schedule is defined, as `schedule:run` does every minute).
    $events = function (string $time) {
        $this->travelTo(Carbon::parse('2026-11-20 '.$time, 'Africa/Nairobi'));
        ScheduleFacade::swap($schedule = new Schedule('UTC'));
        require base_path('routes/console.php');

        return collect($schedule->events())->filter(fn (Event $event) => str_contains((string) $event->command, 'mpesa:find-likely-matches'))->values();
    };

    $found = $events('07:00');
    expect($found)->toHaveCount(2)
        ->and($found->pluck('expression')->sort()->values()->all())->toBe(['0 * * * *', '40 1 * * *'])
        ->and($found->every(fn (Event $event) => $event->withoutOverlapping && $event->timezone === 'Africa/Nairobi'))->toBeTrue();
    foreach (['06:00' => false, '07:00' => true, '13:00' => true, '19:00' => true, '20:00' => false] as $time => $runs) {
        expect($events($time)->firstWhere('expression', '0 * * * *')->filtersPass($this->app))->toBe($runs, $time);
    }
});

it('shows no suggestion once the payment is dealt with', function () {
    $this->travelBack();
    $jane = ($this->customer)('12345', 'Jane Mwangi', '0712345678');
    $payment = ($this->unmatched)('SKA1B2C3D4', '12354', '500.00', 'SOMEONE', 'ELSE', '254799999999');
    app(FuzzyMatchService::class)->keep(['format' => 1, 'suggestions' => [['transaction_id' => $payment->id, 'candidates' => [
        ['customer_id' => $jane->id, 'confidence' => 'likely', 'score' => 0.6, 'reasons' => ['Because of the number.']],
    ]]], 'duplicates' => []]);
    app(MpesaPayments::class)->assign($payment, $jane, $this->admin);

    Livewire::actingAs($this->admin)->test('admin.payments.mpesa')->assertDontSee('Because of the number.');
});

it('does nothing, and says so, while fuzzy-match is not installed', function () {
    config(['mpesa.fuzzy_match_binary' => '/nonexistent/fuzzy-match']);

    $this->artisan('mpesa:find-likely-matches')->expectsOutputToContain('fuzzy-match is not installed')->assertSuccessful();
    expect(app(FuzzyMatchService::class)->run())->toBeNull();
});

it('suggests the owner of a mistyped payment and finds a customer entered twice (with the real fuzzy-match)', function () {
    ($this->binary)();
    // Paying from her second phone, which the app's own phone match does not look at.
    $jane = ($this->customer)('12345', 'Jane Wanjiru Mwangi', '0712345678', 'Plot 12 Kiambu Road', ['alt_phone' => '0711000222']);
    ($this->customer)('67890', 'Peter Otieno', '0722000111', 'Plot 7 Thika Road');
    $twin = ($this->customer)('67812', 'PETER OTIENO', '+254 722 000 111');
    ($this->customer)('24680', 'Mary Atieno', '0733000222');
    // Jane typed her number with two digits swapped and paid exactly her October bill.
    $mistyped = ($this->unmatched)('SKA1B2C3D4', '12354', '500.00', 'JANE', 'MWANGI', '254711000222');
    // Nobody like this payer.
    $stranger = ($this->unmatched)('SKA1B2C3D5', '98765', '50.00', 'ZEDEKIAH', 'KARANJA', '254701010101');
    // Contested (the reviewer's neighbour case): the number typed is one swap from Mary's, who owes the amount;
    // the phone (her second one) and the name are Grace's. Both fit well: neither may be "very likely".
    $grace = ($this->customer)('13579', 'Grace Wanjiku Njeri', '0700111222', null, ['alt_phone' => '0700333444']);
    $contested = ($this->unmatched)('SKA1B2C3D6', '24608', '500.00', 'GRACE WANJIKU', 'NJERI', '254700333444');

    $this->artisan('mpesa:find-likely-matches')
        ->expectsOutputToContain('Likely matches: suggestions for 2 unmatched payments, 1 likely duplicate customer pair.')->assertSuccessful();

    expect(DB::table('payment_suggestions')->where('mpesa_transaction_id', $contested->id)->orderBy('rank')->get(['customer_id', 'confidence'])->map(fn ($r) => [$r->customer_id, $r->confidence])->all())
        ->toBe([[$grace->id, 'likely'], [Customer::query()->where('customer_number', '24680')->value('id'), 'likely']]);
    // On the page: never more than one "Very likely" for a payment.
    $html = Livewire::actingAs($this->admin)->test('admin.payments.mpesa')->html();
    foreach ([$mistyped->id => 1, $contested->id => 0] as $id => $veryLikely) {
        $row = Str::before(Str::after($html, 'wire:key="queue-'.$id.'"'), '</tr>');
        expect(substr_count($row, 'Very likely'))->toBe($veryLikely);
    }

    $suggested = DB::table('payment_suggestions')->where('mpesa_transaction_id', '!=', $contested->id)->get();
    expect($suggested)->toHaveCount(1)
        ->and($suggested[0])->mpesa_transaction_id->toBe($mistyped->id)->customer_id->toBe($jane->id)->confidence->toBe('very likely')
        ->and(json_decode($suggested[0]->reasons, true))->toBe([
            "The account typed, 12354, is this customer's number 12345 with two neighbouring digits swapped.",
            "The payer's phone number is this customer's phone number.",
            "The payer's name has 2 of this customer's 3 names in it.",
            'KES 500 is exactly what this customer owes in all.',
        ])
        ->and(DB::table('payment_suggestions')->where('mpesa_transaction_id', $stranger->id)->exists())->toBeFalse();
    $pair = DB::table('likely_duplicate_customers')->sole();
    expect([$pair->other_customer_id, $pair->confidence])->toBe([$twin->id, 'very likely'])
        ->and(json_decode($pair->reasons, true))->toBe(['Their names are the same.', 'They have the same phone number.'])
        // It assigned nothing.
        ->and($mistyped->fresh()->status)->toBe(MpesaTransaction::NEEDS_REVIEW);
});
