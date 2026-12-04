<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\BankStatementLine;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Decimal;
use App\Support\Staff;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Four eyes on large money movements (owner, 17 Nov 2026): a write-off, refund, payment reversal or payment move
 * of at least the approval threshold waits for the other administrator, who carries it out by approving it. So
 * does recording a bank statement line as a customer's payment (BANK_PAYMENT, see BankStatementService): it puts
 * money on an account with no slip or receipt behind it but the line.
 * With no other active administrator (or a threshold of 0) it goes through at once, as before, so the office
 * is never stuck.
 */
class ApprovalService
{
    public function __construct(private AccountSettlementService $settlements, private PaymentReversalService $reversals, private AccountService $accounts) {}

    /** Whether an action of this amount by this administrator must wait for another one. */
    public function needed(string $amount, ?User $requester): bool
    {
        $threshold = (string) config('billing.approval_threshold', '5000');
        if ($requester === null || Decimal::compare($threshold, '0') <= 0 || Decimal::compare($amount, $threshold) < 0) {
            return false;
        }

        return self::otherApprovers($requester);
    }

    public static function otherApprovers(User $requester): bool
    {
        return User::query()->where('role', 'ADMIN')->where('active', true)->whereKeyNot($requester->id)->exists();
    }

    /**
     * Ask the other administrator. The details are checked now (as the action itself would) so a request is
     * not approved only to fail on a missing reference; the balance is checked again when it is approved.
     *
     * @param  array<string, mixed>  $payload
     */
    public function request(string $kind, Customer $customer, string $amount, string $reason, User $requester, array $payload = [], ?Payment $payment = null, ?BankStatementLine $bankLine = null): ApprovalRequest
    {
        $requester = Staff::admin($requester);
        $reason = trim($reason);
        match ($kind) {
            'WRITE_OFF' => mb_strlen($reason) < 10 ? throw ValidationException::withMessages(['reason' => 'Explain why this debt will not be collected (at least 10 characters).']) : null,
            'REFUND' => match (true) {
                $reason === '' => throw ValidationException::withMessages(['reason' => 'Say why the credit is refunded.']),
                trim((string) ($payload['reference'] ?? '')) === '' && strtolower(trim((string) ($payload['method'] ?? ''))) !== 'cash' => throw ValidationException::withMessages(['reference' => 'Enter the M-Pesa or bank reference of the refund.']),
                default => null,
            },
            'REVERSAL', 'TRANSFER' => mb_strlen($reason) < PaymentReversalService::MIN_REASON ? throw ValidationException::withMessages(['reason' => 'Say why (at least '.PaymentReversalService::MIN_REASON.' characters).']) : null,
            // (Its reason is written by BankStatementService: the line's date and description.)
            'BANK_PAYMENT' => $bankLine === null || $reason === '' ? throw new \InvalidArgumentException('A bank payment request needs its statement line and reason') : null,
            default => throw new \InvalidArgumentException('Unknown approval kind '.$kind),
        };
        if (in_array($kind, ['WRITE_OFF', 'REFUND'], true)) {
            $balance = $this->accounts->accountBalance($customer);
            $most = $kind === 'WRITE_OFF' ? $balance : Decimal::multiply($balance, '-1', 2);
            if (Decimal::compare($amount, '0') <= 0 || Decimal::compare($amount, $most) > 0) {
                throw ValidationException::withMessages(['amount' => $kind === 'WRITE_OFF'
                    ? 'The most you can write off is what the customer owes, KES '.Decimal::format(Decimal::compare($most, '0') > 0 ? $most : '0').'.'
                    : 'The most you can refund is the customer\'s credit, KES '.Decimal::format(Decimal::compare($most, '0') > 0 ? $most : '0').'.']);
            }
        }

        $already = fn () => $bankLine !== null
            ? ValidationException::withMessages(['match' => 'This statement line is already waiting for approval to be recorded. See Approvals.'])
            : ValidationException::withMessages(['reason' => 'This payment is already waiting for approval. See Approvals.']);
        if ($payment !== null && ApprovalRequest::query()->where('payment_id', $payment->id)->where('status', ApprovalRequest::PENDING)->exists()) {
            throw $already();
        }
        if ($bankLine !== null && ApprovalRequest::query()->where('bank_statement_line_id', $bankLine->id)->where('status', ApprovalRequest::PENDING)->exists()) {
            throw $already();
        }
        try {
            // (In a savepoint: a request made at the same moment breaks the unique index without spoiling the caller's transaction.)
            $request = DB::transaction(fn () => ApprovalRequest::query()->create([
                'kind' => $kind, 'customer_id' => $customer->id, 'payment_id' => $payment?->id, 'bank_statement_line_id' => $bankLine?->id, 'amount' => $amount,
                'payload' => $payload, 'reason' => $reason, 'requested_by' => $requester->id, 'status' => ApprovalRequest::PENDING,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw $already();
        }
        ActivityLog::record('requested', $request, [], $request->label().' of KES '.Decimal::format($amount).' for '.$customer->customer_number.' sent for approval: '.$reason);
        Cache::forget('admin-navigation-badges');

        return $request;
    }

    /**
     * The other administrator approves: the action is carried out now, in their name. If it can no longer be
     * done (the customer paid, or the payment was already reversed) the request is marked failed with why.
     */
    public function approve(ApprovalRequest $request, User $approver): ApprovalRequest
    {
        $approver = Staff::admin($approver);

        return DB::transaction(function () use ($request, $approver) {
            $request = $this->pending($request);
            if ($request->requested_by === $approver->id) {
                throw ValidationException::withMessages(['approval' => 'You asked for this, so the other administrator must approve it.']);
            }
            try {
                $result = DB::transaction(fn () => $this->carryOut($request, $approver));
                $request->update(['status' => 'APPROVED', 'decided_by' => $approver->id, 'decided_at' => now(), 'result' => $result]);
                ActivityLog::record('approved', $request, [], $request->label().' of KES '.Decimal::format((string) $request->amount).' approved: '.$result);
            } catch (ValidationException $e) {
                $why = collect($e->errors())->flatten()->implode(' ');
                $request->update(['status' => 'FAILED', 'decided_by' => $approver->id, 'decided_at' => now(), 'result' => 'Could not be done: '.$why]);
                ActivityLog::record('failed', $request, [], $request->label().' could not be done on approval: '.$why);
            }
            Cache::forget('admin-navigation-badges');

            return $request;
        });
    }

    /** The other administrator refuses it (with why), or the one who asked withdraws it. */
    public function reject(ApprovalRequest $request, User $actor, string $note): ApprovalRequest
    {
        $actor = Staff::admin($actor);
        $note = trim($note);

        return DB::transaction(function () use ($request, $actor, $note) {
            $request = $this->pending($request);
            $own = $request->requested_by === $actor->id;
            if (! $own && mb_strlen($note) < 5) {
                throw ValidationException::withMessages(['decisionNote' => 'Say why it is refused (at least 5 characters), so the other administrator knows.']);
            }
            $request->update(['status' => $own ? 'CANCELLED' : 'REJECTED', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note !== '' ? $note : null]);
            ActivityLog::record($own ? 'cancelled' : 'rejected', $request, [], $request->label().' of KES '.Decimal::format((string) $request->amount).($own ? ' withdrawn' : ' refused').($note !== '' ? ': '.$note : '.'));
            Cache::forget('admin-navigation-badges');

            return $request;
        });
    }

    private function pending(ApprovalRequest $request): ApprovalRequest
    {
        $request = ApprovalRequest::query()->lockForUpdate()->findOrFail($request->id);
        if ($request->status !== ApprovalRequest::PENDING) {
            throw ValidationException::withMessages(['approval' => 'This request was already dealt with. The list is up to date now.']);
        }

        return $request;
    }

    private function carryOut(ApprovalRequest $request, User $approver): string
    {
        $customer = Customer::query()->findOrFail($request->customer_id);
        $amount = (string) $request->amount;
        $reason = $request->reason.' (approved by '.$approver->name.')';
        $payload = $request->payload;

        switch ($request->kind) {
            case 'WRITE_OFF':
                $this->settlements->writeOff($customer, $amount, $reason, $approver, 'approval-'.$request->id);

                return 'KES '.Decimal::format($amount).' written off.';
            case 'REFUND':
                $this->settlements->refundCredit($customer, $amount, (string) ($payload['method'] ?? ''), (string) ($payload['reference'] ?? ''), $reason, $approver, 'approval-'.$request->id);

                return 'Refund of KES '.Decimal::format($amount).' recorded.';
            case 'REVERSAL':
                $payment = Payment::query()->findOrFail($request->payment_id);
                $this->reversals->reverse($payment, $approver, mb_substr($reason, 0, 500));

                return 'Payment '.$payment->payment_number.' reversed.';
            case 'BANK_PAYMENT':
                // The line is locked and checked again: it may have been matched or recorded while this waited.
                $recorded = app(BankStatementService::class)->recordApproved($request, $approver);

                return 'Bank payment '.$recorded->payment_number.' recorded from the statement line.';
            default:
                $payment = Payment::query()->findOrFail($request->payment_id);
                $moved = $this->reversals->transfer($payment, Customer::query()->findOrFail((int) ($payload['to_customer_id'] ?? 0)), $approver, mb_substr($reason, 0, 500));

                return 'Payment moved to '.$moved->customer()->value('customer_number').' as '.$moved->payment_number.'.';
        }
    }
}
