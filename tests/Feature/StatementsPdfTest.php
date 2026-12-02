<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingDocuments;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\StatementsPdf;
use Carbon\Carbon;

// Account statements as PDF (StatementsPdf, Typst), with the same words as the browser printout (StatementPrintout).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-28 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.bill_issued' => false, 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2025-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 95]);
    $this->customers = [];
    foreach ([['Wanjiku Kamau', 'Zone A'], ['Otieno Odhiambo', 'Zone B'], ['Akinyi Achieng', 'Zone A']] as $n => [$name, $zone]) {
        $customer = Customer::create(['customer_number' => 'ST-'.$n, 'name' => $name, 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => 'ST-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'zone' => $zone]);
        $meter = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'ST-M-'.$n, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-11-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        app(ReadingService::class)->record($meter, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-27'), '2', $this->admin);
        $this->customers[] = $customer;
    }
    // Wanjiku pays part of her KES 390.00 bill.
    app(PaymentService::class)->recordAndAllocate($this->customers[0], null, '150.00', 'CASH', Carbon::parse('2026-11-28 09:00:00', 'Africa/Nairobi'), $this->admin, 'RCPT-ST-1');
});

it('gives the PDF the same statement as the browser printout', function () {
    $data = app(StatementsPdf::class)->data([$this->customers[0]->id], 'Statement');
    $statement = $data['statements'][0];

    expect($statement)->toMatchArray(['customer_name' => 'Wanjiku Kamau', 'customer_number' => 'ST-0', 'balance' => 'KES 240.00', 'balance_word' => 'owed'])
        ->and(array_column($statement['entries'], 'entry'))->toBe(['Water bill', 'Payment'])
        ->and($statement['entries'][1])->toMatchArray(['reference' => 'RCPT-ST-1', 'paid' => 'KES 150.00', 'charged' => null, 'balance' => 'KES 240.00']);

    $page = $this->actingAs($this->admin)->get(route('admin.customers.statement.print', $this->customers[0]))->assertOk();
    foreach ($statement['entries'] as $entry) {
        $page->assertSee($entry['date'])->assertSee($entry['entry'])->assertSee($entry['balance']);
    }
    $page->assertSee('KES 240.00');
});

it('puts a month’s billed customers in the order their bills are delivered, each once, or one zone', function () {
    $documents = app(BillingDocuments::class);
    $ids = fn (?string $zone) => $documents->customersForMonth(Carbon::parse('2026-11-01'), $zone);

    // Zone A (Akinyi, Wanjiku by name on the walk), then Zone B.
    expect($ids(null))->toBe([$this->customers[2]->id, $this->customers[0]->id, $this->customers[1]->id])
        ->and($ids('Zone B'))->toBe([$this->customers[1]->id]);
});

it('offers and makes the PDFs only when Typst is installed', function () {
    config(['billing.typst_binary' => '/nonexistent/typst']);
    $this->actingAs($this->admin)->get(route('admin.customers.statement.pdf', $this->customers[0]))->assertNotFound();
    $this->actingAs($this->admin)->get(route('admin.billing.run.statements.pdf', ['month' => '2026-11']))->assertNotFound();
});

it('downloads one customer’s statement and a zone’s statements as PDF, made by Typst', function () {
    $typst = getenv('TYPST_BINARY');
    if ($typst === false || ! is_executable($typst)) {
        $this->markTestSkipped('TYPST_BINARY is not set to an installed Typst.');
    }
    config(['billing.typst_binary' => $typst]);

    $one = $this->actingAs($this->admin)->get(route('admin.customers.statement.pdf', $this->customers[0]))->assertOk();
    expect($one->headers->get('content-disposition'))->toContain('statement-st-0.pdf')
        ->and(file_get_contents($one->getFile()->getPathname()))->toStartWith('%PDF');

    $zone = $this->actingAs($this->admin)->get(route('admin.billing.run.statements.pdf', ['month' => '2026-11', 'zone' => 'Zone A']))->assertOk();
    expect($zone->headers->get('content-type'))->toBe('application/pdf')
        ->and($zone->headers->get('content-disposition'))->toContain('statements-2026-11-zone-a.pdf')
        ->and(file_get_contents($zone->getFile()->getPathname()))->toStartWith('%PDF');
});

it('is for administrators only', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.customers.statement.pdf', $this->customers[0]))->assertForbidden();
    $this->actingAs($agent)->get(route('admin.billing.run.statements.pdf', ['month' => '2026-11']))->assertForbidden();
});
