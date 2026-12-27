<?php

namespace App\Kcb;

use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Mpesa\MpesaPayments;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * One payment can reach the app under two names: KCB's reference in its notification, and the M-Pesa code on the
 * statement or in the customer's message. This finds the two again, so its money is recorded once.
 *
 * Known for certain (the statement shows both names): the code is kept beside KCB's reference (statement_code). The
 * recorded payment keeps the reference it was recorded with: receipts and the ledger's seal carry it. Only likely
 * (same amount, about the same time, no code to tell): held for an administrator, never recorded by itself.
 */
final class SamePayment
{
    /** Statement columns that hold the bank's own reference, compared without case, spaces or punctuation. */
    private const BANK_COLUMNS = ['bankreference', 'bankreferencenumber', 'bankreferenceno', 'bankref', 'bankrefno', 'ftreference', 'transactionreference'];

    /** @param  array<string, mixed>|null  $raw  a statement row by its column names */
    public static function bankReference(?array $raw): ?string
    {
        foreach ($raw ?? [] as $column => $value) {
            $value = is_scalar($value) ? strtoupper((string) preg_replace('/\s+/', '', (string) $value)) : '';
            if (in_array(preg_replace('/[^a-z0-9]/', '', strtolower((string) $column)), self::BANK_COLUMNS, true) && preg_match('/\A[A-Z0-9-]{4,40}\z/', $value) === 1) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Payments KCB reported with no M-Pesa code, and none found since.
     *
     * @return Builder<MpesaTransaction>
     */
    private static function unnamed(): Builder
    {
        return MpesaTransaction::query()->where('source', 'KCB')->whereNull('statement_code')->whereColumn('trans_id', 'bank_reference');
    }

    /**
     * Every name this payment may be recorded under: the reference itself, and the other one once both are known.
     *
     * @return non-empty-list<string>
     */
    public static function names(string $reference): array
    {
        $reference = strtoupper(trim($reference));
        $row = MpesaTransaction::query()->whereNotNull('statement_code')->where(fn ($q) => $q->where('trans_id', $reference)->orWhere('statement_code', $reference))->first(['trans_id', 'statement_code']);

        return $row === null ? [$reference] : [$row->trans_id, (string) $row->statement_code];
    }

    /**
     * Whether a code read out of KCB's narration cannot simply be this payment's. 'another': KCB already gave it to a
     * payment with another reference, so it is only a word that looks like a code. 'dates': the payment known by it is
     * days away, so it may be this one arriving late, or not: an administrator decides.
     *
     * @return 'another'|'dates'|null
     */
    public static function clash(string $code, string $bankReference, CarbonInterface $paidAt): ?string
    {
        $rows = MpesaTransaction::query()->where(fn ($q) => $q->where('trans_id', $code)->orWhere('statement_code', $code))->get();
        if ($rows->contains(fn (MpesaTransaction $t) => $t->source === 'KCB' && $t->bank_reference !== null && $t->bank_reference !== $bankReference)) {
            return 'another';
        }

        return $rows->contains(fn (MpesaTransaction $t) => $t->bank_reference !== $bankReference && abs($t->paid_at->diffInDays($paidAt)) > 3) ? 'dates' : null;
    }

    /**
     * The payment known by this M-Pesa code, or by this bank reference with the same amount and about the same day (a
     * bank reference alone may be shared by a batch of lines). KCB's own notification again is known by its reference.
     */
    public static function known(?string $code, ?string $bankReference, string $amount, CarbonInterface $paidAt): ?MpesaTransaction
    {
        $byCode = $code === null ? null : MpesaTransaction::query()->where(fn ($q) => $q->where('trans_id', $code)->orWhere('statement_code', $code))->orderByRaw('trans_id = ? DESC', [$code])->first();

        if ($byCode === null && $code === null && $bankReference !== null) {
            $byCode = MpesaTransaction::query()->where('source', 'KCB')->where(fn ($q) => $q->where('trans_id', $bankReference)->orWhere('bank_reference', $bankReference))->orderBy('id')->first();
        }

        return $byCode ?? ($bankReference === null ? null : MpesaTransaction::query()->where(fn ($q) => $q->where('trans_id', $bankReference)->orWhere('bank_reference', $bankReference))
            ->where('amount', $amount)->whereBetween('paid_at', self::around($paidAt, 3))
            // (Never one already named by another code: that is another payment.)
            ->when($code !== null, fn ($q) => $q->where('source', 'KCB')->whereNull('statement_code')->whereColumn('trans_id', 'bank_reference'))
            ->orderBy('id')->first());
    }

    /** The statement shows this KCB payment's M-Pesa code: keep it, and settle or question what was typed in under it. */
    public static function name(MpesaTransaction $transaction, string $code): void
    {
        if ($transaction->source !== 'KCB' || $transaction->trans_id === $code || $transaction->statement_code !== null) {
            return;
        }
        $transaction->update(['statement_code' => $code]);
        $otherMethod = Payment::query()->whereNull('reversed_at')->where('method', '!=', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$code])->first();
        if ($otherMethod !== null && $transaction->status !== MpesaTransaction::IGNORED) {
            $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'resolved_by' => null, 'resolved_at' => null,
                'note' => 'This payment\'s M-Pesa code '.$code.' is also recorded as a '.strtolower((string) $otherMethod->method).' payment ('.$otherMethod->payment_number.', KES '.Decimal::format((string) $otherMethod->amount)
                    .'). The money came in once: '.($transaction->payment_id !== null ? 'reverse the payment that is wrong, then keep this one as recorded.' : 'if that is this money, mark this as not a customer payment.')]);

            return;
        }
        $byHand = Decimal::normalize((string) Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$code])->sum('amount'));
        if (Decimal::compare($byHand, '0') === 0) {
            return;
        }
        $waiting = in_array($transaction->status, [MpesaTransaction::MATCHED, MpesaTransaction::NEEDS_REVIEW], true);
        if ($waiting && Decimal::compare(MpesaPayments::liveTotal($code), $byHand) === 0 && Decimal::compare($byHand, (string) $transaction->amount) === 0
            && ! self::heldByAnother($code, $transaction->customer_id)) {
            $transaction->update(['status' => MpesaTransaction::ALREADY_RECORDED, 'note' => 'Already recorded by hand under its M-Pesa code '.$code.'.', 'resolved_at' => now()]);
        } elseif ($transaction->status !== MpesaTransaction::IGNORED) {
            $transaction->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'resolved_by' => null, 'resolved_at' => null,
                'note' => 'KES '.Decimal::format($byHand).' was also recorded by hand under this payment\'s M-Pesa code '.$code.'. The money came in once: check who paid, reverse a payment that is wrong, then keep this one as recorded or assign it.']);
        }
    }

    /**
     * Why a payment just filed may be one the app already has under its other name; null when nothing suggests it.
     * Asked for a KCB payment with no M-Pesa code, and for a statement line whose code no notification gave.
     */
    public static function doubt(MpesaTransaction $transaction): ?string
    {
        $unnamed = $transaction->source === 'KCB' && $transaction->trans_id === $transaction->bank_reference;
        // The bank's own reference for it is on a KCB payment filed under another code (a word that looked like one).
        if (! $unnamed && $transaction->bank_reference !== null && ($same = MpesaTransaction::query()->where('source', 'KCB')->whereKeyNot($transaction->id)->where('bank_reference', $transaction->bank_reference)
            ->where('amount', $transaction->amount)->where('status', '!=', MpesaTransaction::IGNORED)->first()) !== null) {
            return self::sameAs($transaction, $same->trans_id, 'the same amount and bank reference');
        }
        // The same amount from the same payer: other KCB payments with no code; for one with no code itself, any.
        $others = ($unnamed ? MpesaTransaction::query()->whereNull('statement_code') : self::unnamed())->whereKeyNot($transaction->id)
            // (Two KCB references are two payments, and money paid to another Paybill never reached KCB.)
            ->when($unnamed, fn ($q) => $q->where(fn ($q) => $q->where('source', '!=', 'KCB')->orWhereNull('bank_reference')->orWhereColumn('trans_id', '!=', 'bank_reference')))
            ->when($transaction->paybill !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('paybill')->orWhere('paybill', $transaction->paybill)))
            ->where('amount', $transaction->amount)->where('status', '!=', MpesaTransaction::IGNORED)->whereBetween('paid_at', self::around($transaction->paid_at, 1))->orderBy('id')->get();
        foreach ($others as $other) {
            // Two notifications carry the minute; a statement often only the day.
            $minutes = $other->source !== 'STATEMENT' && $transaction->source !== 'STATEMENT' ? abs($other->paid_at->diffInMinutes($transaction->paid_at)) : 0;
            if ($minutes <= 10 && ! self::differentPhones($other->payer, $transaction->payer)) {
                return self::sameAs($transaction, $other->trans_id, 'the same amount'.($minutes === 0 ? ', about the same day' : ' within minutes').', and no M-Pesa code to tell');
            }
        }

        return $transaction->customer_id === null ? null : self::typedByHand($transaction, $transaction->customer_id);
    }

    private static function sameAs(MpesaTransaction $transaction, string $other, string $why): string
    {
        return 'This may be the same money as '.$other.' ('.$why.'). '.($transaction->status === MpesaTransaction::ALREADY_RECORDED
            ? 'This one is recorded by hand: if '.$other.' is recorded too, reverse one of the two payments. If they are two payments, keep this as recorded.'
            : 'If it is, mark this as not a customer payment; if not, assign it.');
    }

    /** A payment typed in by hand for this customer that may be this KCB payment (which has no M-Pesa code to tell), described; null when none. */
    public static function typedByHand(MpesaTransaction $transaction, int $customerId): ?string
    {
        if ($transaction->source !== 'KCB' || $transaction->trans_id !== $transaction->bank_reference || $transaction->statement_code !== null) {
            return null;
        }
        $typed = Payment::query()->where('customer_id', $customerId)->where('amount', $transaction->amount)->whereIn('method', ['MPESA', 'BANK'])->whereNull('reversed_at')
            ->whereBetween('paid_at', self::around($transaction->paid_at, 1))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mpesa_transactions as t')->where('t.source', '!=', 'STATEMENT')->whereRaw('UPPER(TRIM(payments.transaction_reference)) = t.trans_id'))->orderBy('id')->first();

        return $typed === null ? null : 'KES '.Decimal::format((string) $typed->amount).' was already recorded by hand for this customer ('.$typed->payment_number.', '.$typed->transaction_reference
            .') about the same day. If it is the same money, mark this as not a customer payment; if not, assign it.';
    }

    /**
     * The statement shows M-Pesa took this receipt back, and only its code is known: a KCB payment of the same amount
     * with no code may be the one, so an administrator is asked.
     */
    public static function questionReversed(string $code, string $amount, CarbonInterface $paidAt, ?string $payer): void
    {
        foreach (self::unnamed()->where('amount', $amount)->where('status', '!=', MpesaTransaction::IGNORED)->whereBetween('paid_at', self::around($paidAt, 1))
            // (Not one an administrator already checked and kept: the same statement read again would ask again.)
            ->where(fn ($q) => $q->whereNull('note')->orWhere('note', 'not like', 'Checked by %'))->get() as $row) {
            if (! self::differentPhones($row->payer, $payer)) {
                $row->update(['status' => MpesaTransaction::NEEDS_REVIEW, 'resolved_by' => null, 'resolved_at' => null,
                    'note' => 'M-Pesa reversed '.$code.', the same amount about the same day, and this payment has no M-Pesa code to tell. If it is the one, no money was received: '
                        .($row->payment_id !== null ? 'reverse its payment. If not, keep it as recorded.' : 'mark it as not a customer payment. If not, assign it.')]);
            }
        }
    }

    /** Whether hand-typed money under a code is on another customer's account than the one KCB's notification names. */
    private static function heldByAnother(string $code, ?int $customerId): bool
    {
        return $customerId !== null && Payment::query()->whereNull('reversed_at')->where('method', 'MPESA')->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [$code])->where('customer_id', '!=', $customerId)->exists();
    }

    /**
     * What is wrong with typing this reference in for a customer: KCB already reported that payment. "certain" cannot
     * be confirmed away.
     *
     * @return array{message: string, certain: bool}|null
     */
    public static function reported(string $method, string $code, ?int $customerId, ?string $amount, ?CarbonInterface $paidAt = null): ?array
    {
        if ($method !== 'MPESA') {
            // (Either of its names, typed as a bank or cash payment.)
            $row = MpesaTransaction::query()->where('source', 'KCB')->where(fn ($q) => $q->where('trans_id', $code)->orWhere('bank_reference', $code)->orWhere('statement_code', $code))->where('status', '!=', MpesaTransaction::IGNORED)->first();

            return $row === null ? null : ['certain' => false, 'message' => 'KCB already reported this payment ('.$row->trans_id.'). It is '.($row->payment_id !== null ? 'recorded: nothing more to do' : 'on M-Pesa payments: record it from there')
                .'. If it really is another payment, confirm it and save again.'];
        }
        $known = MpesaTransaction::query()->where('statement_code', $code)->first();
        if ($known !== null && $known->status === MpesaTransaction::IGNORED && $known->mpesa_reversed_at === null) {
            return ['certain' => false, 'message' => 'KCB reported this payment as '.$known->trans_id.', and it was marked as not a customer payment ('.trim((string) $known->note).'). If it really is this customer\'s, confirm it and save again.'];
        }
        if ($known !== null) {
            return ['certain' => true, 'message' => $known->mpesa_reversed_at !== null
                ? 'M-Pesa reversed '.$code.': no money was received for it, so it cannot be recorded as a payment.'
                : 'KCB already reported this payment, as '.$known->trans_id.'. It is '.($known->payment_id !== null ? 'recorded: nothing more to do.' : 'on M-Pesa payments: record it from there.')];
        }
        if ($customerId === null || $amount === null || MpesaTransaction::query()->where('trans_id', $code)->exists()) {
            return null;
        }
        // (Also one that matched nobody yet: paid to the shared account, it may be this customer's.)
        $likely = self::unnamed()->where(fn ($q) => $q->where('customer_id', $customerId)->orWhereNull('customer_id'))->where('amount', $amount)->where('status', '!=', MpesaTransaction::IGNORED)
            ->whereBetween('paid_at', self::around($paidAt ?? now(), 3))->orderByRaw('customer_id IS NULL')->orderByDesc('id')->first();

        return $likely === null ? null : ['certain' => false, 'message' => 'KCB reported KES '.Decimal::format((string) $likely->amount).($likely->customer_id !== null ? ' from this customer' : ', not matched to anyone yet,').' on '.$likely->paid_at->timezone(BusinessDate::timezone())->format('j M \a\t H:i')
            .' ('.$likely->trans_id.', '.($likely->payment_id !== null ? 'already recorded' : 'waiting on M-Pesa payments').'), '.($likely->customer_id !== null ? 'most likely' : 'maybe').' this same money. If it really is another payment, confirm it and save again.'];
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    private static function around(CarbonInterface $time, int $days): array
    {
        return [$time->copy()->subDays($days)->utc(), $time->copy()->addDays($days)->utc()];
    }

    /**
     * Whether both payers show a phone number and they cannot be the same one ("2547****678" and "254712345678" can: the
     * stars hide digits but do not count them, so only the start and the end that show are compared).
     */
    private static function differentPhones(?string $one, ?string $other): bool
    {
        [$a, $b] = [self::phone($one), self::phone($other)];
        if ($a === null || $b === null) {
            return false;
        }

        return ! (str_starts_with($a[0], $b[0]) || str_starts_with($b[0], $a[0])) || ! (str_ends_with($a[1], $b[1]) || str_ends_with($b[1], $a[1]));
    }

    /** @return array{0: string, 1: string}|null the digits that show at the start (after 254 or 0) and at the end */
    private static function phone(?string $payer): ?array
    {
        $payer = (string) preg_replace('/(?<=[\d*])[\s-]+(?=[\d*])/', '', (string) $payer);
        if (preg_match('/(?<![\d*])(?:254|0)([17]\d{8})(?![\d*])/', $payer, $match) === 1) {
            return [$match[1], $match[1]];
        }

        return preg_match('/(?<![\d*])(?:254|0)([17]\d{0,7})\*+(\d*)(?![\d*])/', $payer, $match) === 1 ? [$match[1], $match[2]] : null;
    }
}
