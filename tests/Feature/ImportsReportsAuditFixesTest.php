<?php

use App\Imports\Customers\CustomerImporter;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\User;
use App\Queries\FinancialReports;
use App\Rules\KnownPlaceholders;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Sms\AfricasTalkingGateway;
use App\Sms\SendingControls;
use App\Support\Csv;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Fixes from the launch audit: imports, reports, CSV exports and SMS settings.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false]);
    Storage::fake('customer-imports');
    Storage::fake('local');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->stage = function (array $rows) {
        $defaults = ['CustomerID' => '', 'Name' => '', 'MeterNo' => '', 'Phone' => '', 'Zone' => '', 'Address' => '',
            'ConnectionDate' => '', 'OpeningReading' => '', 'OpeningArrears' => '', 'Status' => '',
            'DisconnectedDate' => '', 'DisconnectedReason' => '', 'ReconnectedDate' => '', 'DisconnectedBy' => '', 'DisconnectedNote' => ''];
        $output = fopen('php://temp', 'w+b');
        fputcsv($output, array_keys($defaults), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($output, array_values(array_replace($defaults, $row)), ',', '"', '');
        }
        rewind($output);
        $batch = app(CustomerImportPreview::class)->stage(UploadedFile::fake()->createWithContent('customers.csv', (string) stream_get_contents($output)), $this->admin);

        return collect(app(CustomerImporter::class)->plan($batch))->keyBy('source_row')->all();
    };
});

it('makes exported text cells safe to open in a spreadsheet, and leaves numbers alone', function (mixed $value, mixed $cell) {
    expect(Csv::cell($value))->toBe($cell);
})->with([
    ['=HYPERLINK("http://x")', '\'=HYPERLINK("http://x")'], ['+254712', '+254712'], ['+cmd', '\'+cmd'], ['@SUM(A1)', '\'@SUM(A1)'],
    ["\tcmd", "'\tcmd"], ['-cmd', '\'-cmd'], ['-500.00', '-500.00'], ['Jane', 'Jane'], ['', ''], [12, 12], [null, null],
]);

it('writes a safe CSV row', function () {
    $handle = fopen('php://temp', 'w+b');
    Csv::row($handle, ['=1+1', 'Jane', '-20.00']);
    rewind($handle);
    expect(stream_get_contents($handle))->toBe("'=1+1,Jane,-20.00\n");
});

it('falls back to today on the cash-up page for a day or month that is not a real date', function () {
    foreach (['nonsense', '2026-13-45', '2027-01-01', '2026-02-30'] as $day) {
        Livewire::withQueryParams(['day' => $day])->test('admin.reports.cash-up')->assertOk()->assertSet('day', '2026-11-20');
    }
    Livewire::test('admin.reports.cash-up')->set('day', 'garbage')->assertOk()->assertSet('day', '2026-11-20')
        ->call('shift', 1)->assertSet('day', '2026-11-20')
        ->call('shift', -1)->assertSet('day', '2026-11-19')
        ->set('journalMonth', '2026-99')->assertSet('journalMonth', '2026-11')
        ->set('journalMonth', '2026-10')->call('exportJournal')->assertFileDownloaded('accounts-2026-10.csv');
});

it('counts a reversal against collections in the month it was reversed, not the month it was paid', function () {
    $customer = Customer::create(['customer_number' => 'CUS-0001', 'name' => 'Payer', 'status' => 'ACTIVE']);
    $this->travelTo(Carbon::parse('2026-10-30 10:00:00', 'Africa/Nairobi'));
    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now(), $this->admin);
    $this->travelTo(Carbon::parse('2026-11-02 10:00:00', 'Africa/Nairobi'));
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Bounced');

    $months = collect(app(FinancialReports::class)->billingAndCollections(2))->keyBy(fn ($row) => $row['month']->format('Y-m'));
    expect($months['2026-10']['collected'])->toBe('500.00')->and($months['2026-11']['collected'])->toBe('-500.00');
});

it('warns about an import ID that matches an existing one once Excel dropped its leading zeros', function () {
    Customer::create(['customer_number' => 'CUS-0100', 'name' => 'Zero Lead', 'status' => 'ACTIVE', 'legacy_customer_id' => '0071234']);
    $plan = ($this->stage)([['CustomerID' => '71234', 'Name' => 'Zero Lead', 'Phone' => '0712000001']]);

    expect($plan[2]['action'])->toBe(CustomerImporter::SKIP)->and(implode(' ', $plan[2]['notes']))->toContain('CUS-0100');
});

it('spots a hand-added customer whose phone was typed in another format', function () {
    $manual = Customer::create(['name' => 'Jane Wanjiru', 'phone' => '+254 712 000 002', 'status' => 'ACTIVE']);
    $plan = ($this->stage)([['CustomerID' => '9100000000099', 'Name' => 'Jane Wanjiru', 'Phone' => '0712000002']]);

    expect($plan[2]['action'])->toBe(CustomerImporter::SKIP)->and($plan[2]['notes'][0])->toContain($manual->customer_number);
});

it('refuses settings money typed as 1e3 with a message, not a server error', function () {
    expect(fn () => Settings::save(['billing.reconnection_fee' => '1e3'], $this->admin))->toThrow(ValidationException::class);
    Settings::save(['billing.reconnection_fee' => '1500'], $this->admin);
    expect(config('billing.reconnection_fee'))->toBe('1500.00');
});

it('reads test-mode staff phones separated by commas, new lines or spaces', function () {
    config(['sms.test_numbers' => "0712 345 678, 0722000001 0733000002\n+254744000003"]);
    expect(SendingControls::testNumbers())->toBe(['+254712345678', '+254722000001', '+254733000002', '+254744000003']);
});

it('refuses placeholders written slightly wrong', function (string $template, bool $ok) {
    $passes = Validator::make(['t' => $template], ['t' => [new KnownPlaceholders(['{name}', '{balance}'])]])->passes();
    expect($passes)->toBe($ok);
})->with([
    ['Hi {name}, you owe {balance}', true], ['Hi {first name}', false], ['Hi { name }', false], ['Hi {{name}}', false],
    ['You owe {balance', false], ['You owe balance}', false], ['Hi {}', false], ['Plain text', true],
]);

it('treats "Failed to connect" as a text that never left', function () {
    $method = new ReflectionMethod(AfricasTalkingGateway::class, 'neverConnected');
    $exception = new ConnectionException('cURL error 28: Failed to connect to api.africastalking.com port 443 after 10001 ms: Timeout was reached');
    expect($method->invoke(null, $exception))->toBeTrue();
});
