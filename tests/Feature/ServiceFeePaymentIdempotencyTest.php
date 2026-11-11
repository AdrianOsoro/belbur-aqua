<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ServiceFee;
use App\Models\User;
use App\Services\ServiceFeeService;
use App\Support\Idempotency;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function serviceFeePaymentIdempotencyFee(User $actor, string $total = '0.30'): ServiceFee
{
    $customer = Customer::create([
        'customer_number' => 'SFI-'.Str::random(16), 'name' => 'Idempotency customer', 'status' => 'ACTIVE',
    ]);
    $connection = Connection::create([
        'connection_number' => 'SFI-'.Str::random(16), 'customer_id' => $customer->id, 'status' => 'ACTIVE',
    ]);

    return ServiceFee::create([
        'connection_id' => $connection->id, 'standard_fee' => $total, 'piping_fee' => '0.00',
        'assessed_at' => '2026-10-12', 'created_by' => $actor->id,
    ]);
}

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->fee = serviceFeePaymentIdempotencyFee($this->admin);
    $this->service = app(ServiceFeeService::class);
    $this->arguments = [
        'serviceFee' => $this->fee, 'amount' => '0.30',
        'paymentDate' => Carbon::parse('2026-10-12 08:15:12.123456', 'Africa/Nairobi'),
        'method' => 'CASH', 'recordedBy' => $this->admin,
        'transactionReference' => 'REF', 'notes' => 'Notes', 'operationKey' => (string) Str::uuid(),
    ];
});

it('replays the normalized payload without writes even when the fee is fully paid', function () {
    $this->arguments['amount'] = '0.295';
    $dateBefore = $this->arguments['paymentDate']->format('Y-m-d H:i:s.uP');
    $payment = $this->service->recordPayment(...$this->arguments)->fresh();
    expect($payment->amount)->toBe('0.30')
        ->and($payment->paid_at->toDateString())->toBe('2026-10-12')
        ->and($this->arguments['paymentDate']->format('Y-m-d H:i:s.uP'))->toBe($dateBefore)
        ->and($payment->operation_payload_hash)->toBe(Idempotency::hash([
            'customer' => $payment->customer_id, 'bill' => null, 'actor' => $this->admin->id,
            'amount' => '0.30', 'method' => 'CASH', 'date' => '2026-10-12T00:00:00+00:00',
            'reference' => 'REF', 'notes' => 'Notes', 'service_fee' => $this->fee->id,
        ]))
        ->and($this->service->status($this->fee))->toBe('PAID');
    $before = $payment->getAttributes();
    $this->arguments['amount'] = '+0000.3000';
    // A DATE column stores the caller's calendar day, not its UTC instant or time of day.
    $this->arguments['paymentDate'] = Carbon::parse('2026-10-12 23:59:59.999999', 'Pacific/Auckland');
    $this->travel(1)->days();
    DB::connection()->enableQueryLog();
    DB::connection()->flushQueryLog();
    try {
        $retry = $this->service->recordPayment(...$this->arguments);
        $writes = array_filter(DB::connection()->getQueryLog(), fn ($query) => preg_match('/^\s*(insert|update|delete)\b/i', $query['query']));
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }
    expect($retry->id)->toBe($payment->id)->and($retry->getAttributes())->toBe($before)
        ->and($writes)->toBe([])->and(Payment::count())->toBe(1)
        ->and($this->service->balance($this->fee))->toBe('0.00');
});

it('replays installments after intervening payments settle the exact fractional balance', function () {
    $this->arguments['amount'] = '0.10';
    $first = $this->service->recordPayment(...$this->arguments);
    expect($this->service->balance($this->fee))->toBe('0.20');
    $secondArguments = array_replace($this->arguments, ['amount' => '0.20', 'operationKey' => (string) Str::uuid(), 'transactionReference' => 'REF-2']);
    $second = $this->service->recordPayment(...$secondArguments);
    $this->arguments['amount'] = '0.1000';
    $secondArguments['amount'] = '0.2000';
    expect($this->service->recordPayment(...$this->arguments)->id)->toBe($first->id)
        ->and($this->service->recordPayment(...$secondArguments)->id)->toBe($second->id)
        ->and($first->id)->not->toBe($second->id)
        ->and($this->service->paid($this->fee))->toBe('0.30')
        ->and($this->service->status($this->fee))->toBe('PAID')
        ->and($this->fee->payments()->count())->toBe(2);
});

it('preserves unkeyed callers and allows intentional identical installments with null keys', function () {
    $payments = [];
    for ($i = 0; $i < 3; $i++) {
        $payments[] = $this->service->recordPayment(
            $this->fee, '0.10', $this->arguments['paymentDate'], 'CASH', $this->admin, 'REF', 'Notes',
            allowRepeatedReference: true, // three receipts deliberately share one receipt number
        );
    }
    expect(collect($payments)->pluck('id')->unique())->toHaveCount(3)
        ->and(collect($payments)->pluck('operation_key')->all())->toBe([null, null, null])
        ->and(collect($payments)->pluck('operation_payload_hash')->all())->toBe([null, null, null])
        ->and($this->service->paid($this->fee))->toBe('0.30')
        ->and(DB::table('payments')->count())->toBe(3);
});

it('fingerprints every input and rejects conflicting replays before balance validation', function (string $field) {
    $original = $this->service->recordPayment(...$this->arguments)->fresh();
    $before = $original->getAttributes();
    $this->arguments[$field] = match ($field) {
        'serviceFee' => serviceFeePaymentIdempotencyFee($this->admin),
        'amount' => '0.31',
        'paymentDate' => $this->arguments['paymentDate']->copy()->addDay(),
        'method' => 'BANK',
        'recordedBy' => User::factory()->create(['role' => 'ADMIN', 'active' => true]),
        'transactionReference' => 'OTHER-REF',
        'notes' => 'Other notes',
    };
    $level = DB::connection()->transactionLevel();
    expect(fn () => $this->service->recordPayment(...$this->arguments))
        ->toThrow(ValidationException::class, 'already used for a different request');
    expect(Payment::count())->toBe(1)->and($original->fresh()->getAttributes())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe($level);
})->with(['serviceFee', 'amount', 'paymentDate', 'method', 'recordedBy', 'transactionReference', 'notes']);

it('distinguishes null notes from empty notes', function () {
    $this->arguments['notes'] = null;
    $this->service->recordPayment(...$this->arguments);
    $this->arguments['notes'] = '';
    expect(fn () => $this->service->recordPayment(...$this->arguments))
        ->toThrow(ValidationException::class, 'already used for a different request');
    expect(Payment::count())->toBe(1);
});

it('treats a blank reference as no reference, so a retry with either replays the same receipt', function () {
    $this->arguments['transactionReference'] = null;
    $first = $this->service->recordPayment(...$this->arguments);
    $this->arguments['transactionReference'] = '  ';

    expect($this->service->recordPayment(...$this->arguments)->id)->toBe($first->id)
        ->and($first->transaction_reference)->toBeNull()
        ->and(Payment::count())->toBe(1);
});

it('uses the full supported decimal precision without float conversion', function () {
    $this->fee->update(['standard_fee' => '9999999999.99']);
    $this->arguments['amount'] = '9999999999.994';
    $payment = $this->service->recordPayment(...$this->arguments);
    $this->arguments['amount'] = '9999999999.99';
    expect($payment->amount)->toBe('9999999999.99')
        ->and($this->service->recordPayment(...$this->arguments)->id)->toBe($payment->id)
        ->and($this->service->balance($this->fee))->toBe('0.00');
});

it('rejects invalid amounts without consuming the retry key', function (string $amount) {
    $level = DB::connection()->transactionLevel();
    $this->arguments['amount'] = $amount;
    expect(fn () => $this->service->recordPayment(...$this->arguments))->toThrow(ValidationException::class);
    expect(Payment::count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe($level);
    $this->arguments['amount'] = '0.30';
    expect($this->service->recordPayment(...$this->arguments)->operation_key)->toBe($this->arguments['operationKey']);
})->with(['0', '0.004', '-0.001', '1e2', 'bad', ' 0.10 ', '10000000000', '9999999999.995']);

it('validates operation keys before any payment is written', function (string $key) {
    $this->arguments['operationKey'] = $key;
    try {
        $this->service->recordPayment(...$this->arguments);
        $this->fail('Invalid operation key was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('operationKey');
    }
    expect(Payment::count())->toBe(0);
})->with(['', str_repeat('a', 101), 'invalid key', "key\n", 'key/', '🧾']);

it('accepts the existing financial operation key alphabet and length boundary', function () {
    $this->arguments['operationKey'] = str_repeat('a', 94).'._:-09';
    $payment = $this->service->recordPayment(...$this->arguments);
    expect($payment->operation_key)->toBe($this->arguments['operationKey'])
        ->and($this->service->recordPayment(...$this->arguments)->id)->toBe($payment->id);
});

it('validates metadata before SQL and retains the key for a corrected request', function (string $argument, string $field, string $value) {
    $valid = $this->arguments;
    $this->arguments[$argument] = $value;
    $level = DB::connection()->transactionLevel();
    try {
        $this->service->recordPayment(...$this->arguments);
        $this->fail('Invalid payment metadata was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }
    expect(Payment::count())->toBe(0)->and(DB::connection()->transactionLevel())->toBe($level);
    expect($this->service->recordPayment(...$valid)->operation_key)->toBe($valid['operationKey']);
})->with([
    ['method', 'method', 'CHEQUE'],
    ['transactionReference', 'transactionReference', str_repeat('é', 101)],
    ['notes', 'notes', str_repeat('é', 2001)],
]);

it('accepts metadata length boundaries without truncating the hashed payload', function () {
    $this->arguments['transactionReference'] = str_repeat('é', 100);
    $this->arguments['notes'] = str_repeat('é', 2000);
    $payment = $this->service->recordPayment(...$this->arguments)->fresh();
    expect($payment->transaction_reference)->toBe($this->arguments['transactionReference'])
        ->and($payment->notes)->toBe($this->arguments['notes'])
        ->and($this->service->recordPayment(...$this->arguments)->id)->toBe($payment->id);
});

it('does not consume a key after overpayment or a rejected recorder', function (bool $databaseFailure) {
    $valid = $this->arguments;
    if ($databaseFailure) {
        $missingActor = new User;
        $missingActor->id = 999999999;
        $this->arguments['recordedBy'] = $missingActor;
    } else {
        $this->arguments['amount'] = '0.31';
    }
    $level = DB::connection()->transactionLevel();
    expect(fn () => $this->service->recordPayment(...$this->arguments))
        ->toThrow($databaseFailure ? AuthorizationException::class : ValidationException::class);
    expect(Payment::where('operation_key', $valid['operationKey'])->exists())->toBeFalse()
        ->and(DB::connection()->transactionLevel())->toBe($level)
        ->and($this->service->balance($this->fee))->toBe('0.30');
    expect($this->service->recordPayment(...$valid)->operation_key)->toBe($valid['operationKey']);
})->with([false, true]);

it('enforces key uniqueness in the database across different fee owners', function () {
    $payment = $this->service->recordPayment(...$this->arguments);
    $duplicate = $payment->replicate();
    $duplicate->payment_number = 'PAY-'.Str::uuid();
    $duplicate->customer_id = Connection::findOrFail(serviceFeePaymentIdempotencyFee($this->admin)->connection_id)->customer_id;
    $level = DB::connection()->transactionLevel();
    expect(fn () => DB::transaction(fn () => $duplicate->save()))->toThrow(UniqueConstraintViolationException::class);
    expect(DB::connection()->transactionLevel())->toBe($level)->and(Payment::count())->toBe(1);
});

it('uses persisted parents and preserves customer connection fee lock order for keyed payments', function () {
    $other = serviceFeePaymentIdempotencyFee($this->admin);
    $connection = Connection::findOrFail($this->fee->connection_id);
    $this->fee->connection_id = $other->connection_id;
    $this->fee->standard_fee = '999.00';
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = [$query->sql, $query->bindings];
        }
    });
    $payment = $this->service->recordPayment(...$this->arguments);
    foreach (['customers', 'connections', 'service_fees'] as $index => $table) {
        expect($locks[$index][0])->toContain('"'.$table.'"')
            ->and($locks[$index][1])->toBe([[$connection->customer_id, $connection->id, $this->fee->id][$index]]);
    }
    expect($payment->allocations()->sole()->service_fee_id)->toBe($this->fee->id)
        ->and($this->fee->fresh()->connection_id)->toBe($connection->id)
        ->and($this->service->balance($this->fee->fresh()))->toBe('0.00');
});

it('rechecks ownership even on a replay and rolls back changes before retrying', function (string $parent, bool $replay) {
    if ($replay) {
        $this->service->recordPayment(...$this->arguments);
    }
    $connectionId = $this->fee->connection_id;
    $otherCustomer = Customer::create([
        'customer_number' => 'SFI-'.Str::random(16), 'name' => 'Other owner', 'status' => 'ACTIVE',
    ]);
    $otherConnection = Connection::create([
        'connection_number' => 'SFI-'.Str::random(16), 'customer_id' => $otherCustomer->id, 'status' => 'ACTIVE',
    ]);
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $parent, $connectionId, $otherCustomer, $otherConnection): void {
        if (! $changed && str_contains($query->sql, '"customers"') && str_contains(strtolower($query->sql), 'for update')) {
            $changed = true;
            if ($parent === 'customer') {
                Connection::whereKey($connectionId)->update(['customer_id' => $otherCustomer->id]);
            } else {
                ServiceFee::whereKey($this->fee->id)->update(['connection_id' => $otherConnection->id]);
            }
        }
    });
    $level = DB::connection()->transactionLevel();
    expect(fn () => $this->service->recordPayment(...$this->arguments))
        ->toThrow(ValidationException::class, 'ownership changed');
    expect($changed)->toBeTrue()->and(Payment::count())->toBe($replay ? 1 : 0)
        ->and(DB::connection()->transactionLevel())->toBe($level)
        ->and($this->fee->fresh()->connection_id)->toBe($connectionId);
    expect($this->service->recordPayment(...$this->arguments)->operation_key)->toBe($this->arguments['operationKey'])
        ->and(Payment::count())->toBe(1);
})->with([['customer', false], ['connection', false], ['customer', true], ['connection', true]]);
