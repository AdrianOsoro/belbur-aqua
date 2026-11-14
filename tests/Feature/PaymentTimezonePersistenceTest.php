<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AccountSnapshotTestCase;

final class PaymentTimezonePersistenceTest extends AccountSnapshotTestCase
{
    #[DataProvider('midnightCases')]
    public function test_records_the_utc_instant_and_ledger_day_under_non_utc_sessions(string $timezone, string $inputTime, string $expectedUtc, string $expectedDate): void
    {
        $originalTimezone = $this->sessionTimezone();
        try {
            $this->setSessionTimezone($timezone);
            self::assertSame('UTC', config('app.timezone'));
            self::assertSame('UTC', date_default_timezone_get());
            $bill = $this->bill();
            $actor = User::query()->findOrFail($this->fixture->actor);
            $input = Carbon::parse($inputTime);
            $originalInput = $input->format('Y-m-d H:i:s.uP');
            $reference = $this->fixture->marker.'-receipt';
            $key = (string) Str::uuid();

            $payment = app(PaymentService::class)->recordAndAllocate(
                $this->fixture->customer, $bill, '0.300', 'CASH', $input, $actor,
                transactionReference: $reference, notes: 'Timezone receipt', operationKey: $key,
            );

            self::assertSame($originalInput, $input->format('Y-m-d H:i:s.uP'));
            self::assertSame($expectedUtc.'.000000', $this->storedUtc($payment));
            self::assertSame($expectedUtc.'.000000', $payment->paid_at->copy()->utc()->format('Y-m-d H:i:s.u'));
            self::assertSame($expectedUtc.'.000000', $payment->fresh()->paid_at->copy()->utc()->format('Y-m-d H:i:s.u'));
            self::assertSame(hash('sha256', json_encode([
                'customer' => $this->fixture->customer->id, 'bill' => $bill->id, 'actor' => $actor->id,
                'amount' => '0.30', 'method' => 'CASH', 'date' => str_replace(' ', 'T', $expectedUtc).'+00:00',
                'reference' => $reference, 'notes' => 'Timezone receipt',
            ], JSON_THROW_ON_ERROR)), $payment->operation_payload_hash);
            self::assertSame('0.30', $payment->allocations()->sole()->amount);
            self::assertSame('PARTIALLY_PAID', $bill->fresh()->status);

            // The offset-preserving format must apply only to paid_at, not timestamps().
            foreach (['created_at', 'updated_at'] as $attribute) {
                self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $payment->getRawOriginal($attribute));
            }

            $entry = $this->service->ledger($this->fixture->customer)->firstWhere('type', 'PAYMENT');
            self::assertSame($expectedDate, $entry['date']->toDateString());
            self::assertSame($expectedUtc.'+00:00', $entry['date']->copy()->utc()->format('Y-m-d H:i:sP'));
            self::assertSame('9.70', $entry['balance']);
            $page = $this->page($this->fixture->customer, 2, 1);
            self::assertSame(2, $page->total());
            self::assertSame('PAYMENT', $page->items()[0]['type']);
            self::assertSame($expectedDate, $page->items()[0]['date']);
            self::assertSame('9.70', $page->items()[0]['balance']);
            self::assertSame($timezone, $this->sessionTimezone());
        } finally {
            $this->setSessionTimezone($originalTimezone);
        }
    }

    public static function midnightCases(): array
    {
        return [
            'positive offset just after UTC midnight' => ['Africa/Nairobi', '2026-01-02 03:00:00.987654+03:00', '2026-01-02 00:00:00', '2026-01-02'],
            // The statement day is the Nairobi business day: 23:59:59 UTC is 02:59 on 2 Jan in Nairobi.
            'negative offset just before UTC midnight' => ['America/New_York', '2026-01-01 18:59:59.987654-05:00', '2026-01-01 23:59:59', '2026-01-02'],
        ];
    }

    public function test_replays_the_same_keyed_payment_across_session_and_input_timezones_without_writes(): void
    {
        $originalTimezone = $this->sessionTimezone();
        try {
            $this->setSessionTimezone('Africa/Nairobi');
            $bill = $this->bill();
            $actor = User::query()->findOrFail($this->fixture->actor);
            $key = (string) Str::uuid();
            $service = app(PaymentService::class);
            $first = $service->recordAndAllocate(
                $this->fixture->customer, $bill, '0.300', 'CASH', Carbon::parse('2026-01-02 03:00:00.987654+03:00'), $actor,
                transactionReference: $this->fixture->marker, operationKey: $key,
            );
            self::assertSame('2026-01-02 00:00:00.000000', $this->storedUtc($first));
            $allocation = $first->allocations()->sole()->getAttributes();

            foreach (['America/New_York', 'UTC', 'Africa/Nairobi'] as $timezone) {
                $this->setSessionTimezone($timezone);
                $input = Carbon::parse('2026-01-02 00:00:00.123456+00:00')->setTimezone($timezone);
                [$replay, $queries] = $this->capture(fn () => $service->recordAndAllocate(
                    $this->fixture->customer, $bill, '0.30', 'CASH', $input, $actor,
                    transactionReference: $this->fixture->marker, operationKey: $key,
                ));

                self::assertSame($first->id, $replay->id);
                self::assertSame($first->operation_payload_hash, $replay->operation_payload_hash);
                self::assertSame('2026-01-02 00:00:00.000000', $replay->paid_at->copy()->utc()->format('Y-m-d H:i:s.u'));
                self::assertSame('2026-01-02 00:00:00.000000', $this->storedUtc($replay));
                self::assertCount(0, array_filter($queries, fn ($query) => preg_match('/\A\s*(?:insert|update|delete)\b/i', $query['query'])));
                self::assertSame(1, Payment::query()->where('customer_id', $this->fixture->customer->id)->count());
                self::assertSame($allocation, $replay->allocations()->sole()->getAttributes());
                self::assertSame('PARTIALLY_PAID', $bill->fresh()->status);
                self::assertSame('2026-01-02', $this->service->ledger($this->fixture->customer)->firstWhere('type', 'PAYMENT')['date']->toDateString());
                self::assertSame('2026-01-02', $this->page($this->fixture->customer, 2, 1)->items()[0]['date']);
                self::assertSame($timezone, $this->sessionTimezone());
            }
        } finally {
            $this->setSessionTimezone($originalTimezone);
        }
    }

    public function test_model_assignment_preserves_offsets_on_updates_without_changing_second_precision(): void
    {
        $originalTimezone = $this->sessionTimezone();
        try {
            $this->setSessionTimezone('Africa/Nairobi');
            $payment = app(PaymentService::class)->recordAndAllocate(
                $this->fixture->customer, null, '0.30', 'CASH', Carbon::parse('2026-01-02 00:00:00+00:00'),
                User::query()->findOrFail($this->fixture->actor),
            )->fresh();
            $input = Carbon::parse('2026-01-01 18:59:59.987654-05:00');
            $payment->paid_at = $input;
            $input->addDay();
            $payment->save();

            self::assertSame('2026-01-01 23:59:59.000000', $this->storedUtc($payment));
            self::assertSame('2026-01-01 23:59:59.000000', $payment->fresh()->paid_at->copy()->utc()->format('Y-m-d H:i:s.u'));
            self::assertSame('Africa/Nairobi', $this->sessionTimezone());
        } finally {
            $this->setSessionTimezone($originalTimezone);
        }
    }

    private function bill(): Bill
    {
        $connection = $this->fixture->connection($this->fixture->customer);

        return Bill::query()->findOrFail($this->fixture->bill($connection, '2026-01-01', '10.00', '2026-01-01 00:00:00'));
    }

    private function storedUtc(Payment $payment): string
    {
        return DB::selectOne("SELECT to_char(paid_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS utc_time FROM payments WHERE id = ?", [$payment->id])->utc_time;
    }

    private function sessionTimezone(): string
    {
        return DB::selectOne("SELECT current_setting('TimeZone') AS timezone")->timezone;
    }

    private function setSessionTimezone(string $timezone): void
    {
        DB::selectOne("SELECT set_config('TimeZone', ?, false)", [$timezone]);
    }
}
