<?php

namespace Tests\Support;

use App\Models\Customer;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** UUID-owned, committed fixtures; no migrations, truncation, or model observers. */
final class AccountSnapshotFixture
{
    public string $marker;

    public int $actor;

    public int $tariff;

    public Customer $customer;

    public array $customerIds = [];

    private array $installations = [];

    private array $meters = [];

    public static function create(): self
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new RuntimeException('Fixtures require an existing schema and no enclosing test transaction.');
        }

        return DB::transaction(function (): self {
            $fixture = new self;
            $fixture->marker = 'AS-'.Str::uuid();
            $fixture->actor = DB::table('users')->insertGetId([
                'name' => $fixture->marker, 'email' => $fixture->marker.'@example.invalid',
                'password' => 'not-a-login-hash', 'role' => 'ADMIN', 'active' => true,
            ]);
            // A bounded period before existing tariffs also respects the period
            // exclusion constraint, including an existing open-ended tariff.
            $earliest = DB::table('tariff_schedules')->min('effective_from');
            $tariffDate = CarbonImmutable::parse($earliest === null ? '1900-01-01' : (string) $earliest)
                ->subDays($fixture->actor + 1)->toDateString();
            $fixture->tariff = DB::table('tariff_schedules')->insertGetId([
                'name' => $fixture->marker,
                'effective_from' => $tariffDate, 'effective_to' => $tariffDate,
                'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $fixture->actor,
            ]);
            $fixture->customer = $fixture->createCustomer();

            return $fixture;
        });
    }

    public function createCustomer(string $status = 'ACTIVE'): Customer
    {
        $id = DB::table('customers')->insertGetId([
            'customer_number' => 'AS-'.bin2hex(random_bytes(12)),
            'name' => $this->marker, 'status' => $status,
        ]);
        $this->customerIds[] = $id;

        return Customer::query()->findOrFail($id);
    }

    public function connection(Customer $customer, string $status = 'ACTIVE'): int
    {
        $connection = DB::table('connections')->insertGetId([
            'connection_number' => 'AS-'.bin2hex(random_bytes(12)),
            'customer_id' => $customer->id, 'status' => $status,
        ]);
        $meter = DB::table('meters')->insertGetId(['meter_number' => 'AS-'.Str::uuid(), 'status' => 'INSTALLED']);
        $this->meters[] = $meter;
        $this->installations[$connection] = DB::table('meter_installations')->insertGetId([
            'connection_id' => $connection, 'meter_id' => $meter, 'installed_at' => '1990-01-01',
            'initial_reading' => '0.0000', 'created_by' => $this->actor,
        ]);

        return $connection;
    }

    public function bill(int $connection, string $period, string $amount, string $time, string $status = 'UNPAID'): int
    {
        $reading = DB::table('meter_readings')->insertGetId([
            'meter_installation_id' => $this->installations[$connection], 'billing_period' => $period,
            'reading_date' => $period, 'reading_value' => '1.0000', 'recorded_by' => $this->actor,
            'reading_purpose' => 'BILLING', 'created_at' => $time, 'updated_at' => $time,
        ]);

        return DB::table('bills')->insertGetId([
            'bill_number' => 'AS-'.Str::uuid(), 'connection_id' => $connection,
            'meter_reading_id' => $reading, 'tariff_schedule_id' => $this->tariff,
            'billing_period' => $period, 'previous_reading' => '0.0000', 'current_reading' => '1.0000',
            'consumption' => '1.0000', 'rate_per_m3' => $amount, 'consumption_charge' => $amount,
            'standing_fee' => '0.00', 'total_charges' => $amount, 'due_date' => $period,
            'status' => $status, 'created_at' => $time, 'updated_at' => $time,
        ]);
    }

    public function payment(Customer $customer, ?int $connection, string $amount, string $time, ?string $reference = null): int
    {
        // Offset-free fixture inputs represent application UTC, not the DB session.
        $paidAt = CarbonImmutable::parse($time, 'UTC')->utc();

        return DB::table('payments')->insertGetId([
            'payment_number' => 'AS-'.Str::uuid(), 'customer_id' => $customer->id,
            'connection_id' => $connection, 'amount' => $amount, 'method' => 'CASH',
            'transaction_reference' => $reference, 'paid_at' => $paidAt->format('Y-m-d H:i:s.uP'), 'recorded_by' => $this->actor,
            'notes' => $this->marker, 'created_at' => $paidAt->format('Y-m-d H:i:s.u'), 'updated_at' => $paidAt->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function adjustment(Customer $customer, string $type, string $amount, string $date, string $time, ?int $connection = null, ?string $reference = null): int
    {
        return DB::table('account_adjustments')->insertGetId([
            'customer_id' => $customer->id, 'connection_id' => $connection, 'type' => $type,
            'amount' => $amount, 'adjustment_date' => $date, 'reference' => $reference,
            'reason' => $this->marker, 'created_by' => $this->actor, 'created_at' => $time, 'updated_at' => $time,
        ]);
    }

    public function allocate(int $payment, int $bill, string $amount): int
    {
        return DB::table('payment_allocations')->insertGetId([
            'payment_id' => $payment, 'bill_id' => $bill, 'amount' => $amount,
        ]);
    }

    public function history(int $months, int $connectionCount = 3, int $paymentsPerMonth = 6): array
    {
        $connections = [];
        for ($i = 0; $i < $connectionCount; $i++) {
            $connections[] = $this->connection($this->customer, $i % 2 ? 'DISCONNECTED' : 'ACTIVE');
        }
        $bills = $payments = $adjustments = [];
        DB::transaction(function () use ($months, $paymentsPerMonth, $connections, &$bills, &$payments, &$adjustments): void {
            for ($month = 0; $month < $months; $month++) {
                $date = CarbonImmutable::parse('1990-01-01')->addMonths($month)->toDateString();
                $time = $date.' 10:00:00';
                foreach ($connections as $index => $connection) {
                    $bills[] = $bill = $this->bill($connection, $date, $index % 2 ? '0.30' : '101.01', $time, $month % 5 ? 'UNPAID' : 'VOID');
                    $payment = $this->payment($this->customer, $connection, '0.10', $time);
                    $payments[] = $payment;
                    $this->allocate($payment, $bill, '0.10');
                }
                for ($i = count($connections); $i < $paymentsPerMonth; $i++) {
                    $payments[] = $this->payment($this->customer, null, $i % 2 ? '0.20' : '0.10', $time);
                }
                $adjustments[] = $this->adjustment($this->customer, 'DEBIT_ADJUSTMENT', '0.03', $date, $time);
                $adjustments[] = $this->adjustment($this->customer, 'CREDIT_ADJUSTMENT', '0.02', $date, $time);
            }
        });

        return compact('connections', 'bills', 'payments', 'adjustments');
    }

    /** Independent PHP oracle: three source reads, no SQL union, window, or service calls. */
    public function expectedLedger(Customer $customer): array
    {
        $entries = [];
        foreach (DB::table('bills')->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->where('connections.customer_id', $customer->id)->select('bills.*', 'connections.connection_number')->get() as $bill) {
            $entries[] = [
                // The Nairobi day the bill was issued (created_at holds UTC wall-clock time).
                'date' => $bill->created_at === null ? $bill->billing_period : CarbonImmutable::parse($bill->created_at, 'UTC')->setTimezone(BusinessDate::timezone())->toDateString(),
                'type' => 'BILL', 'reference' => $bill->bill_number,
                'connection' => $bill->connection_number, 'debit' => (string) $bill->total_charges, 'credit' => '0.00',
                'time' => $bill->created_at, 'order' => 1, 'id' => (int) $bill->id,
            ];
        }
        foreach (DB::table('payments')->leftJoin('connections', 'connections.id', '=', 'payments.connection_id')
            ->where('payments.customer_id', $customer->id)->select('payments.*', 'connections.connection_number')->get() as $payment) {
            $entries[] = [
                'date' => CarbonImmutable::parse($payment->paid_at, 'UTC')->setTimezone(BusinessDate::timezone())->toDateString(), 'type' => 'PAYMENT',
                'reference' => $payment->transaction_reference ?? $payment->payment_number,
                'connection' => $payment->connection_number, 'debit' => '0.00', 'credit' => (string) $payment->amount,
                'time' => $payment->paid_at, 'order' => 2, 'id' => (int) $payment->id,
            ];
        }
        foreach (DB::table('account_adjustments')->leftJoin('connections', 'connections.id', '=', 'account_adjustments.connection_id')
            ->where('account_adjustments.customer_id', $customer->id)->select('account_adjustments.*', 'connections.connection_number')->get() as $adjustment) {
            $credit = $adjustment->type === 'CREDIT_ADJUSTMENT';
            $entries[] = [
                'date' => $adjustment->adjustment_date, 'type' => $adjustment->type,
                'reference' => $adjustment->reference ?? 'ADJ-'.$adjustment->id,
                'connection' => $adjustment->connection_number,
                'debit' => $credit ? '0.00' : (string) $adjustment->amount,
                'credit' => $credit ? (string) $adjustment->amount : '0.00',
                'time' => $adjustment->created_at, 'order' => 3, 'id' => (int) $adjustment->id,
            ];
        }
        foreach ($entries as &$entry) {
            // PostgreSQL sorts NULL times last; normalize timestamp/timestamptz ties.
            $entry['time'] = $entry['time'] === null ? '99999' : CarbonImmutable::parse($entry['time'], 'UTC')->utc()->format('Y-m-d H:i:s.u');
        }
        unset($entry);
        usort($entries, fn ($a, $b) => [$a['date'], $a['time'], $a['order'], $a['id']] <=> [$b['date'], $b['time'], $b['order'], $b['id']]);
        $balance = '0.00';
        foreach ($entries as &$entry) {
            $entry['debit'] = Decimal::normalize($entry['debit']);
            $entry['credit'] = Decimal::normalize($entry['credit']);
            $entry['balance'] = $balance = Decimal::subtract(Decimal::add($balance, $entry['debit']), $entry['credit']);
            unset($entry['time'], $entry['order'], $entry['id']);
        }
        unset($entry);

        return $entries;
    }

    public function cleanup(): void
    {
        DB::transaction(function (): void {
            $owners = DB::table('customers')->whereIn('id', $this->customerIds)->lockForUpdate()->get();
            if ($owners->count() !== count($this->customerIds) || $owners->contains(fn ($owner) => $owner->name !== $this->marker)) {
                throw new RuntimeException('Fixture ownership mismatch: refusing cleanup.');
            }
            $payments = DB::table('payments')->whereIn('customer_id', $this->customerIds)->select('id');
            $bills = DB::table('bills')->whereIn('connection_id', array_keys($this->installations))->select('id');
            $allocations = DB::table('payment_allocations')->whereIn('payment_id', $payments)->orWhereIn('bill_id', $bills)->select('id');
            DB::table('payment_allocation_operations')->whereIn('payment_allocation_id', clone $allocations)->delete();
            DB::table('payment_allocations')->whereIn('id', $allocations)->delete();
            DB::table('payments')->whereIn('customer_id', $this->customerIds)->delete();
            DB::table('account_adjustments')->whereIn('customer_id', $this->customerIds)->delete();
            DB::table('bills')->whereIn('connection_id', array_keys($this->installations))->delete();
            DB::table('meter_readings')->whereIn('meter_installation_id', $this->installations)->delete();
            DB::table('meter_installations')->whereIn('id', $this->installations)->delete();
            DB::table('connections')->whereIn('customer_id', $this->customerIds)->delete();
            // Payment receipts queue a text per payment; without this they outlived the fixture.
            DB::table('sms_messages')->whereIn('customer_id', $this->customerIds)->delete();
            DB::table('customers')->whereIn('id', $this->customerIds)->delete();
            DB::table('meters')->whereIn('id', $this->meters)->delete();
            DB::table('tariff_schedules')->where('id', $this->tariff)->where('name', $this->marker)->delete();
            DB::table('users')->where('id', $this->actor)->where('name', $this->marker)->delete();
        });
    }
}
