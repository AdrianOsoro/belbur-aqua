<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillsPdf;
use App\Services\ReadingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

// A month's bills as one PDF (BillsPdf, Typst), with the same words as the browser printout (BillPrintout).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-28 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.bill_issued' => false, 'billing.business.mpesa_paybill' => '522533']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2025-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 95]);
    foreach (['Wanjiku Kamau', 'Otieno Odhiambo', 'Akinyi Achieng'] as $n => $name) {
        $customer = Customer::create(['customer_number' => 'PDF-'.$n, 'name' => $name, 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => 'PDF-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'zone' => 'Zone A']);
        $meter = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'PDF-M-'.$n, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-11-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        app(ReadingService::class)->record($meter, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-27'), (string) (2 + $n), $this->admin);
    }
});

it('gives the PDF every bill of the month with the same words as the browser printout', function () {
    $data = app(BillsPdf::class)->data(CarbonImmutable::parse('2026-11-01'), null);

    // In delivery order (the walk, then name): Akinyi, Otieno, Wanjiku.
    expect(array_column($data['bills'], 'customer_name'))->toBe(['Akinyi Achieng', 'Otieno Odhiambo', 'Wanjiku Kamau'])
        ->and($data['month'])->toBe('November 2026')
        ->and($data['bills'][2])->toMatchArray(['customer_name' => 'Wanjiku Kamau', 'water_line' => 'Water: 2 m³ × KES 95.00/m³', 'bill_total' => 'KES 390.00', 'previous_shown' => '0', 'current_shown' => '2']);

    // The browser printout prints the same lines (it is worked out by the same BillPrintout).
    $page = $this->actingAs($this->admin)->get(route('admin.billing.run.bills.print', ['month' => '2026-11']))->assertOk();
    foreach (['total_to_pay', 'water_line', 'standing_line', 'bill_total', 'amount_due', 'balance'] as $field) {
        $page->assertSee($data['bills'][2][$field]);
    }
});

it('offers and makes the PDF only when Typst is installed', function () {
    config(['billing.typst_binary' => '/nonexistent/typst']);
    $this->actingAs($this->admin)->get(route('admin.billing.run.bills.print', ['month' => '2026-11']))->assertDontSee('Download all as one PDF');
    $this->actingAs($this->admin)->get(route('admin.billing.run.bills.pdf', ['month' => '2026-11']))->assertNotFound();
});

it('downloads the month as one PDF, made by Typst', function () {
    $typst = getenv('TYPST_BINARY');
    if ($typst === false || ! is_executable($typst)) {
        $this->markTestSkipped('TYPST_BINARY is not set to an installed Typst.');
    }
    config(['billing.typst_binary' => $typst]);

    $this->actingAs($this->admin)->get(route('admin.billing.run.bills.print', ['month' => '2026-11']))->assertSee('Download all as one PDF');
    $response = $this->actingAs($this->admin)->get(route('admin.billing.run.bills.pdf', ['month' => '2026-11', 'zone' => 'Zone A']))->assertOk();

    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain('water-bills-2026-11-zone-a.pdf')
        ->and(file_get_contents($response->getFile()->getPathname()))->toStartWith('%PDF');
});

it('is for administrators only', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.billing.run.bills.pdf', ['month' => '2026-11']))->assertForbidden();
});

it('prints both ways to pay when a second Paybill is offered, in the browser and in the PDF', function () {
    config(['billing.business.mpesa_account' => '8104670', 'billing.business.mpesa_own_paybill' => '600123']);
    $bill = fn (): array => app(BillsPdf::class)->data(CarbonImmutable::parse('2026-11-01'), null)['bills'][0];
    $page = fn (): string => (string) preg_replace('/\s+/', ' ', strip_tags((string) $this->actingAs($this->admin)->get(route('admin.billing.run.bills.print', ['month' => '2026-11']))->assertOk()->getContent()));

    expect($bill())->toMatchArray(['paybill' => '522533', 'account' => '8104670#PDF2', 'paybill_recommended' => false, 'other_paybill' => '600123', 'other_account' => 'PDF-2'])
        ->and($page())->toContain('Paybill 522533, Account 8104670#PDF2, or Paybill 600123, Account PDF-2. Your customer number is PDF-2.');
    config(['billing.business.mpesa_own_first' => true]);
    expect($page())->toContain('Paybill 600123, Account PDF-2 (recommended), or Paybill 522533, Account 8104670#PDF2. Your customer number is PDF-2.');

    $typst = getenv('TYPST_BINARY');
    if ($typst !== false && is_executable($typst)) {
        config(['billing.typst_binary' => $typst]);
        $this->actingAs($this->admin)->get(route('admin.billing.run.bills.pdf', ['month' => '2026-11']))->assertOk();
        config(['billing.business.mpesa_paybill' => '', 'billing.business.mpesa_own_paybill' => '']); // no Paybill at all
        $this->actingAs($this->admin)->get(route('admin.billing.run.bills.pdf', ['month' => '2026-11']))->assertOk();
    }
});

it('reads the month a part at a time and still has every bill once, in order', function () {
    config(['billing.print_part' => 2]);
    expect(array_column(app(BillsPdf::class)->data(CarbonImmutable::parse('2026-11-01'), null)['bills'], 'customer_name'))
        ->toBe(['Akinyi Achieng', 'Otieno Odhiambo', 'Wanjiku Kamau']);
    config(['billing.print_part' => 3]); // exactly full: the next part is empty
    expect(app(BillsPdf::class)->data(CarbonImmutable::parse('2026-11-01'), null)['bills'])->toHaveCount(3);
});
