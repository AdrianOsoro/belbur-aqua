<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillTextInbox;
use App\Services\MeterReadingCorrectionService;
use App\Services\ReadingService;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['queue.default' => 'sync', 'sms.bill_review' => true, 'sms.send.bill_issued' => true]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);

    // A meter that used about 10 m³ a month for three months.
    $this->meter = function (string $n, array $readings): MeterInstallation {
        $customer = Customer::create(['customer_number' => 'BT-'.$n, 'name' => 'Bill Text '.$n, 'status' => 'ACTIVE', 'phone' => '07120000'.$n]);
        $connection = Connection::create(['connection_number' => 'BT-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'BT-M-'.$n, 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
        foreach ($readings as $i => $value) {
            $month = Carbon::parse('2026-07-01')->addMonths($i);
            $this->travelTo($month->copy()->addDays(5));
            // With a photo of the dial: an agent's reading without one is held for checking.
            app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(4), (string) $value, $this->agent, photoPath: 'readings/dial.jpg');
        }

        return $installation;
    };
});

it('holds bill texts after an agent reads meters, flags readings that look wrong, and sends only what the admin approves', function () {
    ($this->meter)('10', [10, 20, 30, 40]);     // normal: 10 m³ again
    ($this->meter)('11', [10, 20, 30, 130]);    // 100 m³: probably misread
    $inbox = app(BillTextInbox::class);

    // Earlier months were also held; send them so only October is waiting.
    app(Messenger::class)->release(SmsMessage::query()->where('status', 'HELD')->whereHas('customer')->get()->filter(fn ($m) => ! str_contains($m->body, 'October')));
    expect(SmsMessage::query()->where('status', 'HELD')->count())->toBe(2);

    $rows = collect($inbox->paginate()->items())->keyBy('customer_number');
    expect($rows['BT-10']->warning)->toBeNull()
        ->and($rows['BT-11']->warning)->toContain('Unusually high');

    Livewire::test('admin.messages.bill-texts')
        ->assertSee('Bill Text 11')->assertSee('Unusually high')
        ->call('confirmSend', 'normal')
        ->call('send')
        ->assertSee('Bill Text 11');

    expect(SmsMessage::query()->where('status', 'HELD')->pluck('customer_id')->all())->toBe([Customer::query()->where('customer_number', 'BT-11')->value('id')]);
});

it('updates a waiting text when the reading is corrected, then sends one at a time', function () {
    $installation = ($this->meter)('12', [10, 20, 30, 130]);
    SmsMessage::query()->where('status', 'HELD')->where('body', 'not like', '%October%')->update(['status' => 'SKIPPED']);
    $held = SmsMessage::query()->where('status', 'HELD')->firstOrFail();
    expect($held->body)->toContain('Used 100.00 m3');

    $reading = $installation->readings()->latest('billing_period')->first();
    app(MeterReadingCorrectionService::class)->correct($reading, '40', $this->admin, 'Agent misread the dial');
    expect($held->fresh()->body)->toContain('Used 10.00 m3');

    Livewire::test('admin.messages.bill-texts')->call('sendOne', $held->id)->assertSee('All done');
    expect($held->fresh()->status)->not->toBe('HELD');
});

it('lets the admin tick texts and send just those, edit one, or skip one', function () {
    ($this->meter)('13', [10, 20]);
    ($this->meter)('14', [10, 20]);
    $ids = SmsMessage::query()->where('status', 'HELD')->whereHas('customer', fn ($q) => $q->where('customer_number', 'BT-13'))->pluck('id')->all();

    Livewire::test('admin.messages.bill-texts')
        ->set('selected', array_map('strval', $ids))
        ->call('confirmSend', 'selected')->call('send');
    expect(SmsMessage::query()->whereIn('id', $ids)->where('status', 'HELD')->count())->toBe(0);

    $other = SmsMessage::query()->where('status', 'HELD')->first();
    Livewire::test('admin.messages.bill-texts')->call('edit', $other->id)->set('editBody', 'Corrected wording')->call('saveEdit')
        ->call('skip', $other->id);
    expect($other->fresh())->body->toBe('Corrected wording')->status->toBe('SKIPPED');
});

it('keeps the inbox to administrators', function () {
    $this->actingAs($this->agent);
    $this->get(route('admin.messages.bills'))->assertForbidden();
});
