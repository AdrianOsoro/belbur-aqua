<?php

namespace App\Services;

use App\Enums\AdjustmentType;
use App\Enums\BillStatus;
use App\Events\PaymentRecorded;
use App\Kcb\SamePayment;
use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentAllocationAdjustment;
use App\Models\ReconnectionRequest;
use App\Models\ServiceFee;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Idempotency;
use App\Support\ReceiptNumber;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class PaymentService
{
    public function outstanding(Bill $bill): string
    {
        $remaining = Decimal::subtract((string) $bill->total_charges, (string) $bill->paymentAllocations()->sum('amount'), 2);

        return Decimal::compare($remaining, '0', 2) > 0 ? $remaining : '0.00';
    }

    /** Settle customer-wide FIFO; return only the newly applied amount to this bill. */
    public function applyAvailableCredit(Bill $bill): string
    {
        return DB::transaction(function () use ($bill) {
            $connectionId = Bill::query()->whereKey($bill->id)->value('connection_id');
            $customerId = Connection::query()->whereKey($connectionId)->value('customer_id');
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $bill = $this->lockBill($bill, $customer, 'Bill ownership changed while applying credit. Please retry.');
            $before = $this->outstanding($bill);
            $this->applyCustomerCredit($customer);

            return Decimal::subtract($before, $this->outstanding($bill));
        });
    }

    /**
     * Outstanding charges ordered by date, then target column name, then id. Automatic FIFO credit
     * uses the default set; new-service fees are only included for an administrator to target a
     * new receipt at, because water credit never settles them.
     */
    public function eligibleCharges(Customer $customer, bool $includeServiceFees = false): QueryBuilder
    {
        $targets = [
            ['bills', 'bill_id', 'billing_period', 'total_charges'],
            ['reconnection_requests', 'reconnection_request_id', 'assessed_at', 'fee_amount'],
            ['account_adjustments', 'account_adjustment_id', 'adjustment_date', 'amount'],
        ];
        $union = null;
        foreach ($targets as [$table, $column, $date, $amount]) {
            $allocated = DB::table('payment_allocations')->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn($column, $table.'.id');
            // A bill not yet due is paid after everything else that is owed now. A customer reconnecting pays
            // the overdue water and the fee; that money used to go to the newer bill first (it is dated by
            // its billing month), leaving the fee short and the reconnection refused.
            $query = DB::table($table)->selectRaw("$table.id, '$column' AS target_type, $date AS charge_date, $amount AS charge_amount");
            // A reconnection fee an administrator excused (approved unpaid) comes after everything: paid first,
            // it turned the water payments that followed into "overdue water" and reminders about it.
            match ($table) {
                'bills' => $query->selectRaw('CASE WHEN bills.due_date > ? THEN 1 ELSE 0 END AS not_yet_due', [BusinessDate::today()->toDateString()]),
                // Only an exception still in force: the latest approval, on a request still approved or done.
                'reconnection_requests' => $query->selectRaw("CASE WHEN reconnection_requests.status IN ('APPROVED', 'CONFIRMED') AND (SELECT ra.allow_unpaid_fee FROM reconnection_approvals ra WHERE ra.reconnection_request_id = reconnection_requests.id ORDER BY ra.id DESC LIMIT 1) THEN 2 ELSE 0 END AS not_yet_due"),
                default => $query->selectRaw('0 AS not_yet_due'),
            };
            // A balance brought forward at go-live is the oldest debt, whatever its date: dated the cutover day
            // (19 Nov), it sorted after November's bill (dated 1 Nov), so payments cleared the new bill and left
            // the old arrears open.
            $query->selectRaw($table === 'account_adjustments' ? "CASE WHEN account_adjustments.type = 'OPENING_BALANCE' THEN 1 ELSE 0 END AS brought_forward" : '0 AS brought_forward');
            $query->selectSub($allocated, 'allocated_amount')->where($amount, '>', $allocated);
            if ($table === 'bills') {
                $query->whereIn('connection_id', Connection::query()->where('customer_id', $customer->id)->select('id'));
                $query->where('status', '!=', BillStatus::Void->value);
            } else {
                $query->where('customer_id', $customer->id);
            }
            if ($table === 'account_adjustments') {
                $query->whereIn('type', [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value])
                    // Not an undone debit: payments went to it while the water bills stayed overdue.
                    ->whereRaw('NOT EXISTS (SELECT 1 FROM account_adjustments undone WHERE undone.undoes_adjustment_id = account_adjustments.id)');
            }
            $union = $union === null ? $query : $union->unionAll($query);
        }
        if ($includeServiceFees) {
            $allocated = DB::table('payment_allocations')->selectRaw('COALESCE(SUM(amount), 0)')->whereColumn('service_fee_id', 'service_fees.id');
            $charge = DB::raw('service_fees.standard_fee + service_fees.piping_fee');
            $union->unionAll(DB::table('service_fees')
                ->join('connections', 'connections.id', '=', 'service_fees.connection_id')
                ->where('connections.customer_id', $customer->id)
                ->selectRaw("service_fees.id, 'service_fee_id' AS target_type, service_fees.assessed_at AS charge_date, service_fees.standard_fee + service_fees.piping_fee AS charge_amount, 0 AS not_yet_due, 0 AS brought_forward")
                ->selectSub($allocated, 'allocated_amount')
                ->where($charge, '>', $allocated)
                // Not a waived fee: it took payments meant for water bills, which then stayed overdue.
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('account_adjustments as waived')
                    ->whereRaw('waived.waives_service_fee_id = service_fees.id')));
        }

        return DB::query()->fromSub($union, 'eligible_charges')->orderBy('not_yet_due')->orderByDesc('brought_forward')->orderBy('charge_date')->orderBy('target_type')->orderBy('id');
    }

    /**
     * Spread the customer's payments over their charges again, oldest first, as if each had been applied in
     * order. Used after money leaves the account (a payment reversed or moved): only the freed money used to
     * be re-applied, so later payments stayed on newer bills, an older bill looked unpaid, and the customer
     * could land on the disconnection list for a debt oldest-first would have cleared. Allocations an
     * administrator aimed at a particular charge stay where they are. Every change keeps an audit row.
     */
    public function reallocateOldestFirst(Customer $customer, User $actor, string $reason): void
    {
        DB::transaction(function () use ($customer, $actor, $reason) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $automatic = PaymentAllocation::query()
                ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                ->where('payments.customer_id', $customer->id)->whereNull('payments.reversed_at')
                ->where('payment_allocations.amount', '>', 0)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_allocation_operations as o')
                    ->whereColumn('o.payment_allocation_id', 'payment_allocations.id')->where('o.allocation_mode', 'ADMIN_TARGET'))
                // A reconnection that went ahead keeps its fee paid: re-spreading took money off it (a bill is dated
                // by its billing month, before the fee) and hid that much overdue water from collections.
                ->where(fn ($q) => $q->whereNull('payment_allocations.reconnection_request_id')
                    ->orWhereNotIn('payment_allocations.reconnection_request_id', DB::table('reconnection_requests')->where('status', 'CONFIRMED')->select('id')))
                ->orderBy('payment_allocations.id')->lockForUpdate()->get(['payment_allocations.*']);
            $billIds = [];
            foreach ($automatic as $allocation) {
                PaymentAllocationAdjustment::create([
                    'payment_allocation_id' => $allocation->id, 'previous_amount' => (string) $allocation->amount, 'new_amount' => '0.00',
                    'reason' => 'Re-applied oldest first: '.$reason, 'adjusted_by' => $actor->id,
                ]);
                $allocation->update(['amount' => '0.00']);
                if ($allocation->bill_id !== null) {
                    $billIds[] = $allocation->bill_id;
                }
            }
            foreach (Bill::query()->whereIn('id', array_unique($billIds))->where('status', '<>', BillStatus::Void->value)->orderBy('id')->lockForUpdate()->get() as $bill) {
                $allocated = (string) $bill->paymentAllocations()->sum('amount');
                $bill->update(['status' => match (true) {
                    Decimal::compare($allocated, (string) $bill->total_charges) >= 0 => 'PAID',
                    Decimal::compare($allocated, '0') > 0 => BillStatus::PartiallyPaid->value,
                    default => BillStatus::Unpaid->value,
                }]);
            }
            $this->applyCustomerCredit($customer);
        });
    }

    /** Customer lock precedes charge/payment locks; all targets consume the same receipt pool. */
    public function applyCustomerCredit(Customer $customer): void
    {
        DB::transaction(function () use ($customer) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            // Lock connection parents before charge rows, even when the customer has no water bills.
            Connection::query()->where('customer_id', $customer->id)->orderBy('id')->lockForUpdate()->get();
            $charges = $this->eligibleCharges($customer)->get();
            $models = [
                'bill_id' => Bill::class,
                'reconnection_request_id' => ReconnectionRequest::class,
                'account_adjustment_id' => AccountAdjustment::class,
            ];
            foreach ($models as $column => $model) {
                $model::query()->whereIn('id', $charges->where('target_type', $column)->pluck('id'))
                    ->orderBy('id')->lockForUpdate()->get();
            }
            $index = 0;
            $cursor = null;
            while ($index < $charges->count()) {
                $allocated = DB::table('payment_allocations')->selectRaw('COALESCE(SUM(amount), 0)')
                    ->whereColumn('payment_id', 'payments.id');
                $query = Payment::query()->where('customer_id', $customer->id)->whereNull('reversed_at')->select('payments.*')
                    ->selectSub($allocated, 'allocated_amount')->where('payments.amount', '>', $allocated);
                if ($cursor !== null) {
                    $query->where(function ($query) use ($cursor) {
                        $query->where('paid_at', '>', $cursor[0])->orWhere(function ($query) use ($cursor) {
                            $query->where('paid_at', $cursor[0])->where('id', '>', $cursor[1]);
                        });
                    });
                }
                $payments = $query->orderBy('paid_at')->orderBy('id')->limit(100)->lockForUpdate()->get();
                if ($payments->isEmpty()) {
                    break;
                }
                // Preserve allocation identities (including released zero rows) without per-payment SELECTs.
                $existing = PaymentAllocation::query()->whereIn('payment_id', $payments->modelKeys())
                    ->orderBy('id')->lockForUpdate()->get()->keyBy(fn ($row) => $row->payment_id.':'.$this->targetColumn($row).':'.$row->{$this->targetColumn($row)});
                foreach ($payments as $payment) {
                    $cursor = [$payment->getRawOriginal('paid_at'), $payment->id];
                    $available = Decimal::subtract((string) $payment->amount, (string) $payment->getAttribute('allocated_amount'));
                    while ($index < $charges->count() && Decimal::compare($available, '0') > 0) {
                        $charge = $charges[$index];
                        $remaining = Decimal::subtract((string) $charge->charge_amount, (string) $charge->allocated_amount);
                        $amount = Decimal::compare($available, $remaining) < 0 ? $available : $remaining;
                        $key = $payment->id.':'.$charge->target_type.':'.$charge->id;
                        $row = $existing->get($key);
                        if ($row) {
                            $row->update(['amount' => Decimal::add((string) $row->amount, $amount)]);
                        } else {
                            $row = $payment->allocations()->create([$charge->target_type => $charge->id, 'amount' => $amount]);
                            $existing->put($key, $row);
                        }
                        $this->auditTarget($payment, $charge->target_type, $charge->id, $amount, $row->id);
                        $charge->allocated_amount = Decimal::add((string) $charge->allocated_amount, $amount);
                        $available = Decimal::subtract($available, $amount);
                        $charge->changed = true;
                        if (Decimal::compare((string) $charge->allocated_amount, (string) $charge->charge_amount) >= 0) {
                            $index++;
                        }
                    }
                    if ($index >= $charges->count()) {
                        break;
                    }
                }
                if ($payments->count() < 100) {
                    break;
                }
            }
            foreach ($charges as $charge) {
                if ($charge->target_type === 'bill_id' && ($charge->changed ?? false)) {
                    $paid = Decimal::compare((string) $charge->allocated_amount, (string) $charge->charge_amount) >= 0;
                    Bill::query()->whereKey($charge->id)->update(['status' => $paid ? 'PAID' : BillStatus::PartiallyPaid->value]);
                    // Paid in full in time: its early payment discount, if its tariff gives one.
                    $paid && app(EarlyPaymentDiscounts::class)->grantIfEarned((int) $charge->id);
                }
            }
        });
    }

    private function targetColumn(PaymentAllocation $row): string
    {
        return match (true) {
            $row->bill_id !== null => 'bill_id',
            $row->reconnection_request_id !== null => 'reconnection_request_id',
            $row->service_fee_id !== null => 'service_fee_id',
            default => 'account_adjustment_id',
        };
    }

    private function auditTarget(Payment $payment, string $column, int $id, string $amount, int $allocationId, ?User $actor = null, ?string $reason = null): void
    {
        $mode = $actor ? 'ADMIN_TARGET' : 'FIFO';
        // Payload format is kept stable so stored audit rows remain comparable over time.
        $payload = ['payment' => $payment->id, $column === 'bill_id' ? 'bill' : $column => $id, 'amount' => $amount];
        if ($column !== 'bill_id') {
            $payload += ['actor' => $actor?->id, 'mode' => $mode, 'reason' => $reason];
        }
        DB::table('payment_allocation_operations')->insert([
            'operation_key' => (string) Str::uuid(),
            'payload_hash' => Idempotency::hash($payload),
            'payment_allocation_id' => $allocationId, 'amount' => $amount,
            'allocated_by' => $actor?->id, 'allocation_mode' => $mode, 'reason' => $reason,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Lock a charge chosen by an administrator under the already-locked customer.
     *
     * @return array{0: Bill|ReconnectionRequest|AccountAdjustment|ServiceFee, 1: string}
     */
    private function lockTarget(Customer $customer, Bill|ReconnectionRequest|AccountAdjustment|ServiceFee $target): array
    {
        if ($target instanceof Bill) {
            return [$this->lockBill($target, $customer), 'bill_id'];
        }
        if ($target instanceof ServiceFee) {
            // A new-service fee follows its connection's current owner.
            $connectionId = ServiceFee::query()->whereKey($target->id)->value('connection_id');
            $connection = Connection::query()->whereKey($connectionId)->lockForUpdate()->firstOrFail();
            $fee = ServiceFee::query()->lockForUpdate()->findOrFail($target->id);
            if ($fee->isWaived()) {
                throw ValidationException::withMessages(['amount' => 'This new-service fee was waived: nothing more is owed on it.']);
            }
            if ($connection->customer_id !== $customer->id || $fee->connection_id !== $connection->id) {
                throw ValidationException::withMessages(['amount' => 'Service fee ownership changed while recording the payment. Please retry.']);
            }

            return [$fee, 'service_fee_id'];
        }
        $class = $target::class;
        $stored = $class::query()->findOrFail($target->id);
        if ($stored->connection_id !== null) {
            // Settlement follows the charge's snapshotted owner, not a later connection owner.
            Connection::query()->whereKey($stored->connection_id)->lockForUpdate()->firstOrFail();
        }
        $fresh = $class::query()->lockForUpdate()->findOrFail($target->id);
        if ($fresh->customer_id !== $customer->id || $fresh->connection_id !== $stored->connection_id) {
            throw ValidationException::withMessages(['amount' => 'The selected charge ownership changed. Please retry.']);
        }
        if ($fresh instanceof AccountAdjustment && ! in_array($fresh->type, [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value], true)) {
            throw ValidationException::withMessages(['amount' => 'Only opening balances and debit adjustments can receive allocations.']);
        }

        return [$fresh, $fresh instanceof ReconnectionRequest ? 'reconnection_request_id' : 'account_adjustment_id'];
    }

    /** Apply as much of a new receipt as the locked target still needs. */
    private function allocateToTarget(Payment $payment, Bill|ReconnectionRequest|AccountAdjustment|ServiceFee $target, string $column, User $actor, ?string $reason): void
    {
        $charge = (string) match (true) {
            $target instanceof Bill => $target->total_charges,
            $target instanceof ReconnectionRequest => $target->fee_amount,
            $target instanceof ServiceFee => Decimal::add((string) $target->standard_fee, (string) $target->piping_fee),
            default => $target->amount,
        };
        $remaining = Decimal::subtract($charge, (string) PaymentAllocation::query()->where($column, $target->id)->sum('amount'));
        // New-service fee receipts are exact: they never overpay into general credit.
        if ($target instanceof ServiceFee && Decimal::compare((string) $payment->amount, $remaining) > 0) {
            throw ValidationException::withMessages(['amount' => 'The payment cannot exceed the remaining New Service Fee balance.']);
        }
        $amount = Decimal::compare((string) $payment->amount, $remaining) < 0 ? (string) $payment->amount : $remaining;
        if (Decimal::compare($amount, '0') > 0) {
            $row = $payment->allocations()->create([$column => $target->id, 'amount' => $amount]);
            $this->auditTarget($payment, $column, $target->id, $amount, $row->id, $actor, $reason);
        }
        if ($target instanceof Bill) {
            $this->updateBillStatus($target);
        }
    }

    private function updateBillStatus(Bill $bill): void
    {
        $allocated = (string) $bill->paymentAllocations()->sum('amount');
        $status = Decimal::compare($allocated, (string) $bill->total_charges) >= 0
            ? 'PAID'
            : (Decimal::compare($allocated, '0') > 0 ? BillStatus::PartiallyPaid->value : BillStatus::Unpaid->value);
        if ($bill->status !== $status) {
            $bill->update(['status' => $status]);
            $status === 'PAID' && app(EarlyPaymentDiscounts::class)->grantIfEarned($bill->id);
        }
    }

    private function lockBill(Bill $bill, Customer $customer, string $message = 'The selected bill does not belong to this customer.'): Bill
    {
        $connectionId = Bill::query()->whereKey($bill->id)->value('connection_id');
        $connection = Connection::query()->whereKey($connectionId)->lockForUpdate()->firstOrFail();
        $freshBill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
        if ($connection->customer_id !== $customer->id || $freshBill->connection_id !== $connection->id) {
            throw ValidationException::withMessages(['amount' => $message]);
        }
        if ($freshBill->status === BillStatus::Void->value) {
            throw ValidationException::withMessages(['amount' => 'Void bills cannot receive payment allocations.']);
        }

        return $freshBill;
    }

    /** M-Pesa confirmation codes are 10 letters and digits, e.g. QK12AB34CD. */
    public const MPESA_REFERENCE = '/\A[A-Z0-9]{10}\z/';

    /** The largest single payment staff can type (and an M-Pesa notification can carry): far above any real water payment, so a typo is caught. */
    public const MAX_AMOUNT = '10000000.00';

    /**
     * References identify the money received: required for M-Pesa (a valid code) and bank payments,
     * optional for cash and other receipts. M-Pesa codes are stored upper case without spaces.
     */
    private function normalizeReference(string $method, ?string $reference): ?string
    {
        $reference = $reference === null ? null : trim($reference);
        if ($method === 'MPESA' && $reference !== null) {
            $reference = strtoupper((string) preg_replace('/\s+/', '', $reference));
        }
        if ($reference === '' || $reference === null) {
            if (in_array($method, ['MPESA', 'BANK'], true)) {
                throw ValidationException::withMessages(['transactionReference' => $method === 'MPESA'
                    ? 'Enter the M-Pesa confirmation code from the customer\'s message, e.g. QK12AB34CD.'
                    : 'Enter the bank reference or deposit slip number.']);
            }

            return null;
        }
        if (mb_strlen($reference) > 100) {
            throw ValidationException::withMessages(['transactionReference' => 'Transaction reference must not exceed 100 characters.']);
        }
        // (Or KCB's own reference, for a payment KCB reported without the M-Pesa code.)
        if ($method === 'MPESA' && preg_match(self::MPESA_REFERENCE, $reference) !== 1 && ! MpesaTransaction::query()->where('source', 'KCB')->where('trans_id', $reference)->exists()) {
            throw ValidationException::withMessages(['transactionReference' => 'An M-Pesa code is 10 letters and digits, e.g. QK12AB34CD.']);
        }

        return $reference;
    }

    /**
     * A reference already on another payment usually means the same money entered twice:
     * - for the same customer it is always refused (record one payment for the total instead);
     * - for another customer it is allowed only when the administrator confirms the money is being
     *   split (one M-Pesa payment for several meters) or, for other methods, that it is a different payment.
     * Call after lockReference(), whose transaction-scoped lock serializes concurrent entries of a code.
     *
     * @return bool whether the reference is a confirmed share of an earlier payment's
     */
    private function assertReferenceUnused(string $method, ?string $reference, bool $allowRepeated, Customer $customer, string $amount = '0.00', bool $receiptRemainder = false): bool
    {
        if ($reference === null) {
            return false;
        }
        // A known M-Pesa receipt never pays out more than it brought in, whichever screen records it (a split
        // receipt of 1,000 took another 500 through Record payment with "confirm the split" ticked).
        if ($method === 'MPESA' && ($received = MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [strtoupper(trim($reference))])->max('amount')) !== null) {
            $recorded = MpesaPayments::liveTotal($reference);
            if (Decimal::compare(Decimal::add($recorded, $amount), Decimal::normalize((string) $received)) > 0) {
                throw ValidationException::withMessages(['transactionReference' => 'M-Pesa '.strtoupper(trim($reference)).' brought in KES '.Decimal::format(Decimal::normalize((string) $received))
                    .' and KES '.Decimal::format($recorded).' of it is already recorded: at most KES '.Decimal::format(Decimal::subtract(Decimal::normalize((string) $received), $recorded)).' is left.']);
            }
        }
        // A receipt M-Pesa reversed brought in nothing (the "pay, reverse, show the SMS" trick); one marked "not a
        // customer payment" is recorded only once confirmed.
        if ($method === 'MPESA' && MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [strtoupper(trim($reference))])->whereNotNull('mpesa_reversed_at')->exists()) {
            throw ValidationException::withMessages(['transactionReference' => 'M-Pesa reversed '.strtoupper(trim($reference)).': no money was received for it, so it cannot be recorded as a payment.']);
        }
        if ($method === 'MPESA' && ($ignored = MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [strtoupper(trim($reference))])
            ->where('status', MpesaTransaction::IGNORED)->orderByDesc('id')->first()) !== null) {
            if ($ignored->mpesa_reversed_at !== null) {
                throw ValidationException::withMessages(['transactionReference' => 'M-Pesa reversed '.strtoupper(trim($reference)).': no money was received for it, so it cannot be recorded as a payment.']);
            }
            if (! $allowRepeated) {
                throw ValidationException::withMessages(['transactionReference' => 'M-Pesa '.strtoupper(trim($reference)).' was marked as not a customer payment ('.trim((string) $ignored->note)
                    .'). If it really is this customer\'s payment, confirm it and save again.']);
            }
        }
        // The other way round: an M-Pesa code already recorded as a bank or cash payment (KCB paybill money typed
        // as Bank) is most likely the same money: confirm it first.
        if ($method === 'MPESA' && ! $allowRepeated && ($other = Payment::query()->whereNull('reversed_at')->where('method', '!=', 'MPESA')
            ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim($reference))])->first()) !== null) {
            throw ValidationException::withMessages(['transactionReference' => strtoupper(trim($reference)).' is already recorded as a '.strtolower((string) $other->method).' payment ('.$other->payment_number
                .'). If that was this M-Pesa money, it is recorded already; if it really is a different payment, confirm it and save again.']);
        }
        // A bank or cash reference that is a known M-Pesa receipt code is most likely that M-Pesa payment keyed
        // under the wrong method (its notification would then be recorded a second time): confirm it first.
        // (Also one already recorded as an M-Pesa payment, with no receipt row yet: the receipt paid twice.)
        if ($method !== 'MPESA' && ! $allowRepeated && (MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [strtoupper(trim($reference))])->exists()
            || Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim($reference))])->exists())) {
            throw ValidationException::withMessages(['transactionReference' => strtoupper(trim($reference)).' is an M-Pesa receipt code. If this payment came by M-Pesa, choose M-Pesa; if it really is a different payment with the same reference, confirm it and save again.']);
        }
        // A reversed payment no longer holds its reference: the money can be recorded again correctly. Only the
        // same kind of payment counts: a bank slip number can equal an unrelated M-Pesa code.
        $existing = Payment::query()->with('customer:id,customer_number,name')->whereNull('reversed_at')->where('method', $method)
            ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim($reference))])->orderBy('id')->get();
        if ($existing->isEmpty()) {
            return false;
        }
        $first = $existing->first();
        $where = $first->payment_number.' for '.$first->customer->customer_number.' on '.$first->paid_at->format('j M Y');
        // (Unless recording the rest of a receipt from the M-Pesa page, e.g. after its amount was corrected: the
        // receipt cap above still holds.)
        if ($method === 'MPESA' && ! $receiptRemainder && $existing->contains('customer_id', $customer->id)) {
            throw ValidationException::withMessages(['transactionReference' => "This M-Pesa code is already recorded for this customer ({$where}). Record one payment for the full amount instead."]);
        }
        if (! $allowRepeated) {
            throw ValidationException::withMessages(['transactionReference' => $method === 'MPESA'
                ? "This M-Pesa code is already recorded ({$where}). If one payment is being split between customers, confirm the split and save again."
                : "This reference is already used ({$where}). If this really is a different payment, confirm it and save again."]);
        }

        return true;
    }

    /**
     * The payment (or M-Pesa receipt) already carrying a typed reference, described for Record payment's warning
     * and confirmation box; null when unused. What the screen warns about before saving: assertReferenceUnused()
     * still decides when it is saved.
     *
     * @param  string|null  $amount  as typed so far, to recognise a payment KCB reported without its M-Pesa code
     * @return array{label: string, same_customer: bool, message?: string, confirm?: string|null}|null
     */
    public function referenceInUse(string $method, string $typed, ?int $customerId, ?string $amount = null, ?CarbonInterface $paidAt = null): ?array
    {
        $key = strtoupper(trim((string) preg_replace('/\s+/', $method === 'MPESA' ? '' : ' ', $typed)));
        if (mb_strlen($key) < 4) {
            return null;
        }
        // A reversed payment no longer uses its code: "reverse, then record correctly" must work.
        $existing = Payment::query()->with('customer:id,customer_number')->whereNull('reversed_at')->where('method', $method)
            ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$key])->orderBy('id')->get();
        if ($existing->isEmpty()) {
            if (($reported = SamePayment::reported($method, $key, $customerId, $amount === null ? null : Decimal::fromMoneyInput($amount), $paidAt)) !== null) {
                return ['label' => $key, 'same_customer' => false, 'message' => $reported['message'], 'confirm' => $reported['certain'] ? null : 'This is another payment'];
            }
            // A bank or cash reference that is a known M-Pesa receipt code: confirm it is a different payment
            // (the server asks; the screen offered no way to confirm).
            if ($method !== 'MPESA' && (MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [$key])->exists()
                || Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$key])->exists())) {
                return ['label' => 'the M-Pesa receipt '.$key, 'same_customer' => false,
                    'message' => $key.' is an M-Pesa receipt code. If this money came by M-Pesa, choose M-Pesa; if it really is a different payment, tick the box below.',
                    'confirm' => 'This is a different payment with the same reference'];
            }
            // An M-Pesa code already recorded as a bank or cash payment: most likely the same money (the server
            // asks to confirm; the screen offered no box, so a different payment could never be recorded).
            if ($method === 'MPESA' && ($other = Payment::query()->with('customer:id,customer_number')->whereNull('reversed_at')->where('method', '!=', 'MPESA')
                ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$key])->first()) !== null) {
                return ['label' => $other->payment_number, 'same_customer' => false,
                    'message' => $key.' is already recorded as a '.strtolower((string) $other->method).' payment ('.$other->payment_number.' for '.$other->customer?->customer_number.'). If that was this M-Pesa money, it is recorded already; if it really is a different payment, tick the box below.',
                    'confirm' => 'This is a different payment with the same reference'];
            }
            // An M-Pesa receipt waiting on the M-Pesa page for another customer: recording it here for this one
            // put the money on the wrong account unseen.
            if ($method === 'MPESA' && ($row = MpesaTransaction::query()->with('customer:id,customer_number')->whereRaw('UPPER(TRIM(trans_id)) = ?', [$key])
                ->whereIn('status', [MpesaTransaction::MATCHED])->whereNotNull('customer_id')->where('customer_id', '!=', $customerId)->first()) !== null) {
                return ['label' => $key, 'same_customer' => false,
                    'message' => 'M-Pesa '.$key.' is waiting on the M-Pesa page, matched to '.$row->customer?->customer_number.' (the account number the payer typed). If it really is this customer\'s, tick the box below.',
                    'confirm' => 'This really is this customer\'s payment'];
            }
            // An M-Pesa receipt set aside on the M-Pesa page as not a customer payment: recorded only once confirmed.
            if ($method === 'MPESA' && ($ignored = MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [$key])
                ->where(fn ($q) => $q->where('status', MpesaTransaction::IGNORED)->orWhereNotNull('mpesa_reversed_at'))->orderByRaw('mpesa_reversed_at IS NULL')->orderByDesc('id')->first()) !== null) {
                return $ignored->mpesa_reversed_at !== null
                    ? ['label' => 'M-Pesa reversed '.$key, 'same_customer' => false, 'message' => 'M-Pesa reversed '.$key.': no money was received for it, so it cannot be recorded as a payment.', 'confirm' => null]
                    : ['label' => 'M-Pesa '.$key, 'same_customer' => false, 'message' => 'M-Pesa '.$key.' was marked as not a customer payment ('.trim((string) $ignored->note).'). If it really is this customer\'s payment, tick the box below.',
                        'confirm' => 'This really is this customer\'s payment'];
            }

            return null;
        }
        $first = $existing->first();

        return [
            'label' => $first->payment_number.' for '.$first->customer->customer_number.' on '.$first->paid_at->timezone(BusinessDate::timezone())->format('j M Y')
                .($existing->count() > 1 ? ' and '.($existing->count() - 1).' more' : ''),
            'same_customer' => $customerId !== null && $existing->contains('customer_id', $customerId),
        ];
    }

    /** The receipt's lock: taken before any customer lock, by every path that records or moves a payment. */
    public function lockReference(?string $reference): void
    {
        if ($reference !== null) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['payment-reference:'.strtoupper(trim($reference))]);
        }
    }

    public function recordAndAllocate(
        Customer $customer,
        ?Bill $bill,
        string $amount,
        string $method,
        CarbonInterface $paidAt,
        User $recordedBy,
        ?string $transactionReference = null,
        ?string $notes = null,
        ?string $operationKey = null,
        ?ReconnectionRequest $reconnectionRequest = null,
        ?string $allocationReason = null,
        ?AccountAdjustment $accountAdjustment = null,
        ?ServiceFee $serviceFee = null,
        bool $allowRepeatedReference = false,
        bool $receiptRemainder = false,
        bool $askIfRepeated = false,
    ): Payment {
        Idempotency::assertValidKey($operationKey);
        // Amounts are rounded to cents here (an established contract, see ServiceFeePaymentIdempotencyTest);
        // where people type amounts, Record payment refuses more than 2 decimals and anything above MAX_AMOUNT.
        try {
            $amount = Decimal::nonNegative($amount, 2);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount as a number, e.g. 1500 or 1500.50.']);
        }
        if (Decimal::compare($amount, '0') <= 0) {
            throw ValidationException::withMessages(['amount' => 'Payment amount must be greater than zero.']);
        }
        // A typo in the date must not put money on a future day (cash-up, statements, oldest-first order).
        if (BusinessDate::isFuture(CarbonImmutable::parse($paidAt->toIso8601String())->setTimezone(BusinessDate::timezone()))) {
            throw ValidationException::withMessages(['paidAt' => 'The payment date cannot be in the future.']);
        }
        // Nor decades back (1926 for 2026 left today's cash out of the cash-up). Not M-Pesa: its date is the receipt's.
        if ($method !== 'MPESA' && BusinessDate::isLongAgo(CarbonImmutable::parse($paidAt->toIso8601String())->setTimezone(BusinessDate::timezone()))) {
            throw ValidationException::withMessages(['paidAt' => 'The payment date '.BusinessDate::LONG_AGO_MESSAGE]);
        }
        if (! in_array($method, Payment::METHODS, true)) {
            throw ValidationException::withMessages(['method' => 'Invalid payment method.']);
        }
        $transactionReference = $this->normalizeReference($method, $transactionReference);
        $paidAt = $paidAt->copy()->utc()->startOfSecond();
        $targets = array_values(array_filter([$bill, $reconnectionRequest, $accountAdjustment, $serviceFee]));
        if (count($targets) > 1) {
            throw ValidationException::withMessages(['amount' => 'Select only one charge target.']);
        }
        $payload = [
            'customer' => $customer->id, 'bill' => $bill?->id, 'actor' => $recordedBy->id,
            'amount' => $amount, 'method' => $method, 'date' => $paidAt->toIso8601String(),
            'reference' => $transactionReference, 'notes' => $notes,
        ];
        if ($reconnectionRequest || $accountAdjustment || $allocationReason !== null) {
            $payload += ['reconnection_request' => $reconnectionRequest?->id, 'account_adjustment' => $accountAdjustment?->id, 'allocation_reason' => $allocationReason];
        }
        if ($serviceFee !== null) {
            $payload['service_fee'] = $serviceFee->id;
        }
        $hash = Idempotency::hash($payload);

        try {
            return DB::transaction(function () use ($customer, $targets, $amount, $method, $paidAt, $recordedBy, $transactionReference, $notes, $operationKey, $hash, $allocationReason, $allowRepeatedReference, $receiptRemainder, $askIfRepeated) {
                // Lock order everywhere: the receipt first, then customers. A split held the receipt and one
                // customer and waited for a second customer that a manual entry held while waiting for the
                // receipt: a database deadlock.
                $this->lockReference($transactionReference);
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                $recordedBy = Staff::admin($recordedBy);
                [$target, $column] = $targets === [] ? [null, null] : $this->lockTarget($customer, $targets[0]);
                $connectionId = $target !== null
                    ? $target->connection_id
                    : $customer->connections()->where('status', 'ACTIVE')->orderBy('id')->lockForUpdate()->first()?->id;
                // An exact receipt replay only returns the original receipt; it never reapplies credit. The
                // reference is locked (above) before the replay check, so a concurrent retry of this same payment
                // waits and then replays it, rather than being refused as a repeated reference.
                if ($existing = Idempotency::replay(Payment::query(), $operationKey, $hash)) {
                    return $existing;
                }
                // The same amount and method for this customer a few minutes ago, asked under the customer's lock (two
                // admins at the desk at the same moment both recorded it, and the customer got two receipts).
                if ($askIfRepeated && ($twin = Payment::query()->with('recordedBy:id,name')->where('customer_id', $customer->id)->where('method', $method)->whereNull('reversed_at')
                    ->where('amount', $amount)->where('created_at', '>=', now()->subMinutes(10))
                    // (Not the same M-Pesa code: that is refused below as already recorded, and "tick and save again"
                    // led only to that refusal.)
                    ->when($method === 'MPESA' && $transactionReference !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('transaction_reference')
                        ->orWhereRaw('UPPER(TRIM(transaction_reference)) <> ?', [strtoupper(trim($transactionReference))])))
                    ->latest('id')->first()) !== null) {
                    throw ValidationException::withMessages(['confirmRepeat' => 'KES '.Decimal::format((string) $twin->amount).' '.(['MPESA' => 'M-Pesa', 'CASH' => 'cash', 'BANK' => 'bank', 'OTHER' => 'other'][$twin->method] ?? $twin->method).' was recorded for this customer at '
                        .$twin->created_at?->timezone(BusinessDate::timezone())->format('H:i').($twin->recordedBy ? ' by '.$twin->recordedBy->name : '').' ('.$twin->payment_number.'). If this is another payment, tick "This is another payment" and save again.']);
                }
                // Not onto an inactive (closed) account: its credit sits where no list or total shows it.
                if ($customer->status !== 'ACTIVE') {
                    throw ValidationException::withMessages(['customer' => $customer->name.' is inactive. Reactivate the customer to take a payment, or record it for the customer who now has the connection.']);
                }
                // The same money already reported by KCB under its own reference. (Not when a recorded payment is only moved.)
                if ($transactionReference !== null && ! str_starts_with((string) $operationKey, 'transfer:') && ! str_starts_with((string) $operationKey, 'mpesa:')
                    && ($reported = SamePayment::reported($method, strtoupper(trim($transactionReference)), $customer->id, $amount, $paidAt)) !== null && ($reported['certain'] || ! $allowRepeatedReference)) {
                    throw ValidationException::withMessages(['transactionReference' => $reported['message']]);
                }
                $shared = $this->assertReferenceUnused($method, $transactionReference, $allowRepeatedReference, $customer, $amount, $receiptRemainder);
                // An M-Pesa receipt dated in a month already closed (a late statement, a callback missed then): recorded
                // today, its own time kept in the note. Recorded on its own date, the closed month's figures changed
                // after they went to the accountant (owner's decision, 14 Nov 2026). (The replay hash keeps the receipt's
                // time, so a retry still matches.)
                $receiptTime = CarbonImmutable::parse($paidAt->toIso8601String())->setTimezone(BusinessDate::timezone());
                // (Not a payment moved to its real owner: a move is not a new receipt, and it keeps its date as a cash
                // move does.)
                $redated = false;
                if ($method === 'MPESA' && ! str_starts_with((string) $operationKey, 'transfer:') && app(BillingPeriodService::class)->isClosed($receiptTime)) {
                    $redated = true;
                    $notes = ltrim(($notes !== null && trim($notes) !== '' ? trim($notes).' · ' : '').'M-Pesa time '.$receiptTime->format('j M Y H:i').': '.$receiptTime->format('F Y').' was closed, so it is recorded today.');
                    $paidAt = now()->utc()->startOfSecond();
                }
                $payment = Payment::create([
                    'payment_number' => ReceiptNumber::next(),
                    'customer_id' => $customer->id, 'connection_id' => $connectionId,
                    'amount' => $amount, 'method' => $method, 'paid_at' => $paidAt,
                    'transaction_reference' => $transactionReference, 'recorded_by' => $recordedBy->id,
                    'notes' => $notes, 'operation_key' => $operationKey,
                    'operation_payload_hash' => $operationKey === null ? null : $hash,
                    'reference_shared' => $shared,
                ]);
                // lockTarget() gives a target with its column, so there is a column whenever there is a target.
                if ($target !== null) {
                    $this->allocateToTarget($payment, $target, $column, $recordedBy, $allocationReason);
                }
                // A receipt set aside as "not a customer payment", now confirmed as this customer's: the M-Pesa page
                // and data health no longer call it set aside.
                // (Not for a payment the M-Pesa page records from the row itself: that row is settled there.)
                if ($method === 'MPESA' && $transactionReference !== null && ! str_starts_with((string) $operationKey, 'mpesa:')) {
                    $code = strtoupper(trim($transactionReference));
                    $whole = fn (MpesaTransaction $row) => Decimal::compare(MpesaPayments::liveTotal($code), (string) $row->amount) === 0;
                    foreach (MpesaTransaction::query()->whereIn(DB::raw('UPPER(TRIM(trans_id))'), SamePayment::names($code))->whereNull('mpesa_reversed_at')->whereNull('payment_id')
                        ->whereIn('status', [MpesaTransaction::IGNORED, MpesaTransaction::NEEDS_REVIEW, MpesaTransaction::MATCHED])->get() as $row) {
                        if ($row->status === MpesaTransaction::IGNORED) {
                            // Only part of it: the rest waits to be assigned (it dropped out of every list).
                            $row->update($whole($row)
                                ? ['status' => MpesaTransaction::RECORDED, 'payment_id' => $payment->id, 'customer_id' => $customer->id,
                                    'note' => 'Set aside, then confirmed as '.$customer->customer_number.'\'s payment by '.$recordedBy->name.'.']
                                : ['status' => MpesaTransaction::NEEDS_REVIEW, 'customer_id' => null,
                                    'note' => 'Set aside, then KES '.Decimal::format(MpesaPayments::liveTotal($code)).' of it confirmed as a customer payment by '.$recordedBy->name.': assign the rest, or correct it.']);
                        } elseif ($row->status === MpesaTransaction::MATCHED && $row->customer_id !== null && $row->customer_id !== $customer->id) {
                            // Matched to the payer's account but typed in for another customer (confirmed on purpose):
                            // to be checked, not left "matched, not recorded" for Record all.
                            $row->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'note' => 'Recorded by hand for '.$customer->customer_number
                                .', but the account number points to another customer. Check who paid: move the payment if it is wrong, or keep it as recorded.']);
                        } elseif ($whole($row) && ($row->customer_id === null || $row->customer_id === $customer->id)) {
                            // Typed in by hand in full while it waited: it leaves Needs attention.
                            $row->update(['status' => MpesaTransaction::ALREADY_RECORDED, 'customer_id' => $customer->id, 'note' => 'Recorded by hand for '.$customer->customer_number.'.',
                                'resolved_by' => $recordedBy->id, 'resolved_at' => now()]);
                        }
                    }
                }
                $this->applyCustomerCredit($customer);
                // What follows (field list, reconnection, receipt text): App\Reactions. No thank-you for a receipt
                // re-dated out of a closed month: it is weeks old, and the text would thank them for a payment on a
                // day they did not pay. (Nor a move of one, which carries the note.)
                $redated = $redated || str_contains((string) $notes, 'was closed, so it is recorded today');
                event(new PaymentRecorded($payment, $customer, thankCustomer: ! $redated));

                return $payment;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A global key can race across different customer locks; the failed transaction has rolled back.
            return Idempotency::replay(Payment::query(), $operationKey, $hash) ?? throw $e;
        }
    }
}
