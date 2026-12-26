<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillTextInbox;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

it('shows a page of bill texts exactly as they would be sent, without looking up each bill again', function () {
    $this->travelTo(Carbon::parse('2027-01-03 09:00:00', 'Africa/Nairobi'));
    config(['sms.bill_review' => true]);
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($admin);
    TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $admin->id])
        ->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    foreach (range(1, 12) as $n) {
        $customer = Customer::create(['customer_number' => 'SP-'.$n, 'name' => 'Speed '.$n, 'status' => 'ACTIVE', 'phone' => sprintf('07120010%02d', $n)]);
        $connection = Connection::create(['connection_number' => 'SP-C'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-12-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'SP-M'.$n, 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-12-01', 'initial_reading' => '10', 'created_by' => $admin->id]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-12-01'), Carbon::parse('2027-01-03'), (string) (10 + $n), $admin);
        // Some owe more, some have credit: each text must keep its own customer's balance.
        if ($n % 3 !== 0) {
            AccountAdjustment::create(['customer_id' => $customer->id, 'type' => $n % 3 === 1 ? 'DEBIT_ADJUSTMENT' : 'CREDIT_ADJUSTMENT', 'amount' => $n % 3 === 1 ? '250.00' : '1500.00', 'adjustment_date' => '2027-01-03', 'reason' => 'Test', 'created_by' => $admin->id]);
        }
    }
    $inbox = app(BillTextInbox::class);
    $inbox->paginate();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = $inbox->paginate();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($page->count())->toBe(12)->and($queries)->toBeLessThanOrEqual(12 * 5 + 12);
    foreach ($page as $row) {
        expect($row->body_now)->toBe($inbox->bodyAsSent($row))->toContain('Meter '.$row->meter_number.' read');
    }
});
