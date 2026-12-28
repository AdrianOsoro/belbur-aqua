<?php

namespace App\Sms;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\MissedReading;
use App\Models\Payment;
use App\Models\PaymentArrangement;
use App\Models\PaymentArrangementInstalment;
use App\Models\ServiceInterruption;
use App\Models\SmsMessage;
use App\Models\User;
use App\Queries\BillTextInbox;
use App\Queries\CollectionsWorklist;
use App\Queries\UnconfirmedOpeningBalances;
use App\Services\AccountService;
use App\Services\CollectionAgreementService;
use App\Services\MeterRereadService;
use App\Services\StatementLinks;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\PaymentInstructions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The automatic customer messages. A message failing to be recorded never blocks the bill or payment
 * it is about: the error is reported and the money record stands.
 */
final class CustomerNotifications
{
    /** Customer texts are kept to 2 SMS parts (owner, 15 Nov 2026); Messenger::MAX_PARTS stays the hard limit. */
    public const TARGET_PARTS = 2;

    public function __construct(private Messenger $messenger, private AccountService $accounts, private StatementLinks $statementLinks) {}

    public function billIssued(Bill $bill): void
    {
        $this->safely('bill_issued', function () use ($bill) {
            $customer = $bill->connection()->firstOrFail()->customer()->firstOrFail();
            // Held for review, or only when it looks worth checking (a normal bill texts the customer straight away).
            $reason = app(BillTextInbox::class)->reviewReason($bill);
            $hold = (bool) config('sms.bill_review', true)
                && (! config('sms.bill_review_flagged_only', true) || $reason !== null);
            $this->messenger->queue($customer, 'bill_issued', $this->billBody($bill), 'bill:'.$bill->id, hold: $hold);
            // A reading that looks wrong goes back to the meter agent; its text waits meanwhile.
            if ($hold && app(BillTextInbox::class)->rereadAtOnce($bill) && ($actor = Auth::user()) instanceof User) {
                app(MeterRereadService::class)->raise($bill, 'Held: '.app(BillTextInbox::class)->reviewText($bill), $actor);
            }
        });
        $this->leakAlert($bill);
    }

    /**
     * Use this many times the meter's usual, and at least LEAK_MIN m³ more, may be a leak. Higher than what marks a bill
     * to check (BillTextInbox::SPIKE_FACTOR): the text says "far more than your usual".
     */
    public const LEAK_FACTOR = 2;

    public const LEAK_MIN = 5;

    /**
     * A bill whose use was far above the meter's usual: the customer may have a leak they cannot see. The text is only
     * prepared (once per bill) and waits on Possible leaks, where an administrator is told of it first. Never sent
     * without one approving it (owner, 28 Dec 2026).
     */
    public function leakAlert(Bill $bill): void
    {
        $this->safely('leak_alert', function () use ($bill) {
            $bill = $bill->fresh() ?? $bill;
            // A newer bill for the connection: what an older one suggested is no longer news.
            $older = Bill::query()->where('connection_id', $bill->connection_id)->where('billing_period', '<', $bill->billing_period)->select('id');
            SmsMessage::query()->where('kind', 'leak_alert')->where('status', SmsMessage::HELD)->where('subject_type', 'leak')->whereIn('subject_id', $older)
                ->update(SmsMessage::skipped('Not sent: out of date, a later bill has been issued.') + ['updated_at' => now()]);
            if (($body = $this->leakBody($bill)) === null) {
                return;
            }
            $customer = $bill->connection()->firstOrFail()->customer()->firstOrFail();
            $message = $this->messenger->queue($customer, 'leak_alert', $body, 'leak:bill:'.$bill->id, hold: true);
            // No phone to text: still shown to the administrator, who can visit or correct the number.
            if ($message?->skip_reason === SkipReason::NoPhone->value) {
                $message->update(['status' => SmsMessage::HELD, 'error' => null]);
            }
        });
    }

    /** The possible-leak text for a bill, or null when its use is not far above the meter's usual. */
    public function leakBody(Bill $bill): ?string
    {
        $inbox = app(BillTextInbox::class);
        $usual = $inbox->usualUse($bill);
        $used = (float) $bill->consumption;
        if ($usual === null || $used < $usual * self::LEAK_FACTOR || $used - $usual < self::LEAK_MIN || $inbox->reviewReason($bill) !== 'high') {
            return null;
        }

        return $this->render('leak_alert', $bill->connection()->firstOrFail()->customer()->firstOrFail(), [
            '{used}' => Decimal::format((string) $bill->consumption, 1),
            '{usual}' => Decimal::format(number_format($usual, 4, '.', ''), 1),
            '{month}' => $bill->billing_period->format('F Y'),
        ]);
    }

    /** After a bill is corrected: its waiting leak text shows the new figures, or goes when its use is no longer high. */
    public function leakCorrected(Bill $bill): void
    {
        $this->safely('leak_alert', function () use ($bill) {
            $bill = $bill->fresh() ?? $bill;
            $waiting = SmsMessage::query()->where('kind', 'leak_alert')->where('subject', 'leak:bill:'.$bill->id)->where('status', SmsMessage::HELD);
            $body = $this->leakBody($bill);
            if ($body === null) {
                $waiting->update(SmsMessage::skipped(Messenger::LEAK_OVER) + ['updated_at' => now()]);
            } elseif ($waiting->update(['body' => Messenger::plain($body), 'edited_at' => null, 'updated_at' => now()]) === 0) {
                $this->leakAlert($bill);
            }
        });
    }

    /**
     * A bill corrected after its text already went out: the customer is told the new figures, once per
     * correction (they used to keep only the first, wrong text).
     */
    public function billCorrected(Bill $bill, int $correctionId): void
    {
        $this->safely('bill_issued', function () use ($bill, $correctionId) {
            $customer = $bill->connection()->firstOrFail()->customer()->firstOrFail();
            // One waiting corrected text per bill: a second correction updates it instead of adding another.
            // (Also one that failed: tried again later, it and a new one both went out with the same figures.)
            $waiting = SmsMessage::query()->where('kind', 'bill_issued')->where('subject_type', 'bill_correction')->where('subject_id', $bill->id)
                ->whereIn('status', [SmsMessage::HELD, SmsMessage::PAUSED, SmsMessage::FAILED])->orderByDesc('id')->first();
            if ($waiting !== null) {
                $failed = $waiting->status === SmsMessage::FAILED;
                // Dated now: it is this correction's text (kept with the first one's date, it was skipped as older
                // than the bill text that went out with the first correction's figures).
                // A failed one comes back for approval, with the new figures.
                // (An edit is said to be replaced, as on a bill text; a paused one keeps its reason.)
                $note = $waiting->edited_at !== null ? 'Your edited wording was replaced because the reading was corrected again.'
                    : ($waiting->status === SmsMessage::PAUSED ? $waiting->error : null);
                $waiting->update(($failed ? ['status' => SmsMessage::HELD, 'error' => 'Corrected again after it failed: check and send.'] : [])
                    + ['body' => Messenger::plain($this->correctedBillBody($bill)), 'edited_at' => null, 'created_at' => now(), 'error' => $note]);

                return;
            }
            // Held for review like a new bill text: a reading an agent misread is corrected again before it goes.
            $this->messenger->queue($customer, 'bill_issued', $this->correctedBillBody($bill), 'bill:'.$bill->id.':corrected:'.$correctionId,
                hold: (bool) config('sms.bill_review', true));
        });
    }

    /** Short and current: the new figures and today's total, no "is ready" or a due date already gone. */
    public function correctedBillBody(Bill $bill): string
    {
        $customer = $bill->connection()->firstOrFail()->customer()->firstOrFail();
        $balance = $this->accounts->accountBalance($customer);
        $total = Decimal::compare($balance, '0') < 0
            ? 'You have KES '.Decimal::format(Decimal::subtract('0', $balance)).' credit.'
            : 'TOTAL DUE now: KES '.Decimal::toPay($balance).'.';
        $pay = PaymentInstructions::text($customer);
        $phone = (string) config('billing.business.phone', '');

        return 'Belbur Aqua: your '.$bill->billing_period->format('F Y').' water bill was CORRECTED to '.Decimal::format((string) $bill->consumption, 2)
            .' m3, KES '.Decimal::format((string) $bill->total_charges).'. '.$total
            .($pay !== '' && Decimal::compare($balance, '0') > 0 ? ' Pay via '.$pay.'.' : '')
            .($phone !== '' ? ' Queries: '.$phone.'.' : '');
    }

    /** The bill text with today's figures (used again when a held text is sent, unless it was edited). */
    public function billBody(Bill $bill): string
    {
        $bill->loadMissing(['connection.customer', 'meterReading.meterInstallation.meter']);
        $customer = $bill->connection->customer;
        $paid = Decimal::normalize((string) $bill->paymentAllocations()->sum('amount'));
        $outstanding = Decimal::subtract((string) $bill->total_charges, $paid);
        $balance = $this->accounts->accountBalance($customer);
        $total = Decimal::compare($balance, '0') > 0 ? $balance : '0.00';
        $outstanding = Decimal::compare($outstanding, '0') > 0 ? $outstanding : '0.00';
        // Everything else on the account, so the text always adds up: bill − paid on it + other = total due.
        // Other is negative when credit covers part of it (an opening credit, a write-off); the text then
        // says so, instead of "Arrears 0.00 | TOTAL DUE 0.00" under a bill (texts were sent that did not add up).
        $other = Decimal::subtract($total, $outstanding);
        $arrears = Decimal::compare($other, '0') > 0 ? $other : '0.00';
        // (No "|": each counts as two characters in an SMS.) Arrears only when there are some.
        $balanceLine = (Decimal::compare($other, '0') > 0 ? 'Arrears KES '.Decimal::format($other).'. '
                : (Decimal::compare($other, '0') < 0 ? 'Less credit KES '.Decimal::format(Decimal::subtract('0', $other)).'. ' : ''))
            // (Whole shillings, rounded up: what to pay. The bill and the arrears before it keep their cents.)
            .'TOTAL DUE KES '.Decimal::toPay($total)
            // A bill paid in full with money left over: say so (it read "TOTAL DUE 0.00" with no word of credit).
            .(Decimal::compare($balance, '0') < 0 ? '. Credit left KES '.Decimal::format(Decimal::subtract('0', $balance)) : '');

        $meter = (string) ($bill->meterReading?->meterInstallation?->meter->meter_number ?? '');
        $reading = $bill->meterReading?->is_estimated
            ? 'Meter '.$meter.' was not read: estimated use '.self::reading((string) $bill->consumption).' m3.'
            : 'Meter '.$meter.' read '.self::reading((string) $bill->current_reading).' (last '.self::reading((string) $bill->previous_reading).'), used '.self::reading((string) $bill->consumption).' m3.';

        return $this->render('bill_issued', $customer, [
            '{month}' => $bill->billing_period->format('F Y'),
            '{reading}' => $reading,
            '{estimated}' => $bill->meterReading?->is_estimated ? ' (ESTIMATED)' : '',
            '{meter}' => (string) ($bill->meterReading?->meterInstallation?->meter->meter_number ?? ''),
            // Whole readings without ".00": the dial shows 1245, not 1,245.00.
            '{prev}' => self::reading((string) $bill->previous_reading),
            '{curr}' => self::reading((string) $bill->current_reading),
            '{used}' => self::reading((string) $bill->consumption),
            '{charge}' => Decimal::format((string) $bill->consumption_charge),
            '{standing}' => Decimal::format((string) $bill->standing_fee).((int) $bill->months_covered > 1 ? ' for '.$bill->months_covered.' months' : ''),
            '{bill}' => Decimal::format((string) $bill->total_charges),
            '{paid}' => Decimal::compare($paid, '0') > 0 ? ' (KES '.Decimal::format($paid).' paid)' : '',
            '{balance}' => $balanceLine,
            '{arrears}' => Decimal::format($arrears),
            '{total}' => Decimal::toPay($total),
            '{due}' => $bill->due_date->format('j M Y'),
        ], nothingToPay: Decimal::compare($total, '0') <= 0, balance: $balance);
    }

    public function paymentReceived(Payment $payment): void
    {
        // A payment entered days late (catching up on old cash, a backlog of statement lines) would text a
        // stale "thank you" with today's balance: only receipts for payments made in the last week
        // (a weekly M-Pesa statement upload still confirms each payment).
        if ($payment->paid_at->lt(now()->subDays(7))) {
            return;
        }
        $this->safely('payment_received', function () use ($payment) {
            $this->messenger->queue($payment->customer()->firstOrFail(), 'payment_received', $this->receiptBody($payment), 'payment:'.$payment->id);
        });
    }

    /** The receipt text, with the balance as it stands now (rebuilt when a paused receipt is finally sent). */
    public function receiptBody(Payment $payment): string
    {
        return $this->render('payment_received', $payment->customer()->firstOrFail(), [
            '{amount}' => Decimal::format((string) $payment->amount),
            // How it was paid, and the M-Pesa or bank reference if any: "M-Pesa UKS7Q2B9XZ", "cash".
            '{ref}' => $payment->transaction_reference !== null
                ? Payment::methodLabel($payment->method).' '.$payment->transaction_reference
                : strtolower(Payment::methodLabel($payment->method)),
            '{date}' => $payment->paid_at->timezone(BusinessDate::timezone())->format('j M Y'),
        ]);
    }

    public function overdueReminder(Bill $bill, string $outstanding): void
    {
        $this->safely('overdue_reminder', function () use ($bill, $outstanding) {
            $customer = $bill->connection()->firstOrFail()->customer()->firstOrFail();
            $this->messenger->queue($customer, 'overdue_reminder', $this->reminderBody($bill, $outstanding), 'bill:'.$bill->id);
        });
    }

    public function reminderBody(Bill $bill, string $outstanding): string
    {
        return $this->render('overdue_reminder', $bill->connection()->firstOrFail()->customer()->firstOrFail(), [
            '{month}' => $bill->billing_period->format('F Y'),
            '{outstanding}' => Decimal::toPay($outstanding),
            '{due}' => $bill->due_date->format('j M Y'),
        ]);
    }

    public function warningBody(Customer $customer, string $overdue, string $since): string
    {
        // The day the customer goes on the disconnection list (the field list, AUTOMATION.md): when that is
        // switched off, a week, so the text never promises a date nobody keeps.
        $days = (int) config('billing.collections.auto_field_after_days', 3);

        return $this->render('disconnection_warning', $customer, ['{arrears}' => Decimal::toPay($overdue), '{since}' => $since,
            '{by}' => BusinessDate::today()->addDays($days > 0 ? $days : 7)->format('j M Y'),
            '{fee}' => Decimal::format((string) config('billing.reconnection_fee', '1000.00'))]);
    }

    /** One warning per debt (its oldest due date) while the customer stays on the disconnection list. */
    public function disconnectionWarning(Customer $customer, string $overdue, string $since): void
    {
        // Not again within a month of a warning that went out: paying the oldest bill moved the debt's date, and
        // the customer was warned again two days later for money the first warning covered (and the field
        // countdown restarted each time).
        $resumed = DB::table('customers')->where('customers.id', $customer->id)->selectRaw(CollectionsWorklist::RESUMED_SQL.' AS r', CollectionsWorklist::resumedBindings())->value('r');
        // (An attempt that could not reach them, no mobile number, counts too while it stands: it starts the field
        // countdown, and a new attempt every day would restart it.)
        $recent = SmsMessage::query()->where('customer_id', $customer->id)->whereNull('copy_of_id')->where('kind', 'disconnection_warning')
            // (Only while the phone is the one that attempt was for: a number added or corrected since got no warning
            // for a month.)
            // (... or one waiting under the pause or daily limit: it goes when sending resumes, and a new one was
            // added every morning beside it.)
            ->where(fn ($q) => $q->where(fn ($q) => CollectionsWorklist::whereReached($q))->orWhere('status', SmsMessage::PAUSED)->orWhere(fn ($q) => CollectionsWorklist::whereUnreachable($q)
                ->when(PhoneNumber::kenyan($customer->phone), fn ($q, string $phone) => $q->where('phone', $phone), fn ($q) => $q->whereNull('phone'))))
            ->where('created_at', '>=', CollectionsWorklist::standingSince())
            // ... a warning about this debt: one sent before it was itself due for disconnection was about an
            // earlier debt (paid since), and this one went to the field list unwarned.
            ->when(($sinceDay = CarbonImmutable::createFromFormat('!j M Y', $since)) instanceof CarbonImmutable, fn ($q) => $q->where('created_at', '>=',
                CollectionsWorklist::warnableFrom($sinceDay->toDateString())))
            // ... and since collections last resumed (a plan broke, a hold ended): then they are warned again.
            ->when($resumed !== null, fn ($q) => $q->where('created_at', '>=', $resumed))
            ->exists();
        if ($recent) {
            return;
        }
        $this->safely('disconnection_warning', function () use ($customer, $overdue, $since, $resumed) {
            $body = $this->warningBody($customer, $overdue, $since);
            // Once per debt: a customer who pays up and falls behind again (a new "since" date) is warned about the
            // new debt. Keyed by calendar month, a customer listed on 30 Nov was warned again on 1 Dec.
            $sinceDate = CarbonImmutable::createFromFormat('!j M Y', $since);
            $subject = 'customer:'.$customer->id.':'.($sinceDate !== null ? $sinceDate->format('Y-m-d') : BusinessDate::today()->format('Y-m'))
                // (a new key once collections resumed after a plan or hold: the same debt is warned again; to the
                // second, as a hold placed and lifted the same day as a warning resumes collections again)
                .($resumed !== null && $sinceDate !== null && CarbonImmutable::parse((string) $resumed)->greaterThan($sinceDate) ? ':'.CarbonImmutable::parse((string) $resumed)->format('YmdHis') : '');
            // A warning under this key that no longer counts (the days setting was raised, or it is older than a
            // warning stands): warn again under today's date. The same key was refused and the customer was
            // never warned again nor put on the field list. (Also an old attempt that could not reach them: with
            // no new attempt, a payment reversed weeks later sent the crew out that morning.)
            if (SmsMessage::query()->where('kind', 'disconnection_warning')->where('subject', $subject)
                ->where(fn ($q) => $q->where(fn ($q) => CollectionsWorklist::whereReached($q))->orWhere(fn ($q) => CollectionsWorklist::whereUnreachable($q)))->exists()) {
                $subject .= ':w'.BusinessDate::today()->format('Ymd');
            }
            $this->messenger->queue($customer, 'disconnection_warning', $body, $subject);
        });
    }

    public function arrangementAgreed(PaymentArrangement $plan): void
    {
        $this->safely('arrangement_agreed', function () use ($plan) {
            $first = $plan->instalments->first();
            $body = $this->render('arrangement_agreed', $plan->customer, [
                '{total}' => Decimal::toPay((string) $plan->total_amount), '{count}' => (string) $plan->instalments->count(),
                '{amount}' => Decimal::toPay((string) ($first->amount ?? '0')), '{first_due}' => (string) $first?->due_date->format('j M Y'),
            ]);
            $this->messenger->queue($plan->customer, 'arrangement_agreed', $body, 'plan:'.$plan->id);
        });
    }

    public function interruptionNotice(Customer $customer, ServiceInterruption $interruption): void
    {
        $this->safely('interruption_notice', function () use ($customer, $interruption) {
            if ($this->phoneAlreadyTold($customer, 'interruption_notice', 'interruption:'.$interruption->id.':')) {
                return;
            }
            $tz = BusinessDate::timezone();
            $body = $this->render('interruption_notice', $customer, [
                '{zones}' => $interruption->zonesLabel(), '{cause}' => $interruption->cause,
                '{start}' => $interruption->starts_at->timezone($tz)->format('j M g:ia'),
                '{until}' => $interruption->expected_end_at ? ' to '.$interruption->expected_end_at->timezone($tz)->format('j M g:ia') : '',
            ]);
            $this->messenger->queue($customer, 'interruption_notice', $body, 'interruption:'.$interruption->id.':'.$customer->id);
        });
    }

    /** Only to a phone the notice reached: nobody else expects the water to go off. */
    public function interruptionCalledOff(Customer $customer, ServiceInterruption $interruption): void
    {
        $this->safely('interruption_called_off', function () use ($customer, $interruption) {
            // (Not one still queued: it is dropped, as the work is called off by then.)
            $told = [SmsMessage::SENDING, SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::DELIVERED];
            if (! Messenger::isLive()) {
                $told[] = SmsMessage::LOGGED; // before go-live the log shows what customers would have been sent
            }
            if (! SmsMessage::query()->where('kind', 'interruption_notice')->where('subject', 'interruption:'.$interruption->id.':'.$customer->id)->whereIn('status', $told)->exists()) {
                return;
            }
            $body = $this->render('interruption_called_off', $customer, ['{zones}' => $interruption->zonesLabel()]);
            $this->messenger->queue($customer, 'interruption_called_off', $body, 'called-off:'.$interruption->id.':'.$customer->id);
        });
    }

    public function supplyRestored(Customer $customer, ServiceInterruption $interruption): void
    {
        $this->safely('supply_restored', function () use ($customer, $interruption) {
            if ($this->phoneAlreadyTold($customer, 'supply_restored', 'restored:'.$interruption->id.':')) {
                return;
            }
            $body = $this->render('supply_restored', $customer, ['{zones}' => $interruption->zonesLabel()]);
            $this->messenger->queue($customer, 'supply_restored', $body, 'restored:'.$interruption->id.':'.$customer->id);
        });
    }

    public function missedReading(Customer $customer, MissedReading $missed): void
    {
        $this->safely('missed_reading', function () use ($customer, $missed) {
            $body = $this->render('missed_reading', $customer, ['{reason}' => MissedReading::CUSTOMER_ASKS[$missed->reason] ?? 'Please let us in when we next visit']);
            $this->messenger->queue($customer, 'missed_reading', $body, 'missed:'.$missed->meter_installation_id.':'.$missed->billing_period->format('Y-m'));
        });
    }

    /**
     * An instalment reminder with today's figures: what is still to pay on it (part may be paid already), and at most
     * what is owed (a credit since the plan left less than an instalment, and the text asked for it all).
     */
    public function instalmentReminderBody(Customer $customer, PaymentArrangementInstalment $instalment): string
    {
        $amount = Decimal::normalize((string) $instalment->amount);
        $plan = $instalment->arrangement;
        if ($plan !== null) {
            $progress = app(CollectionAgreementService::class)->progress($plan);
            if ($progress['nextDue']?->id === $instalment->id && $progress['nextDueAmount'] !== null && Decimal::compare($progress['nextDueAmount'], $amount) < 0) {
                $amount = $progress['nextDueAmount'];
            }
        }
        $owed = app(AccountService::class)->accountBalance($customer);
        if (Decimal::compare($owed, $amount) < 0 && Decimal::compare($owed, '0') > 0) {
            $amount = $owed;
        }

        return $this->render('instalment_reminder', $customer, [
            '{amount}' => Decimal::toPay($amount), '{due}' => $instalment->due_date->format('j M Y'),
        ]);
    }

    /** @return SmsMessage|null the reminder (null when switched off, failed to queue, or already sent) */
    public function instalmentReminder(Customer $customer, PaymentArrangementInstalment $instalment): ?SmsMessage
    {
        $message = null;
        $this->safely('instalment_reminder', function () use ($customer, $instalment, &$message) {
            $message = $this->messenger->queue($customer, 'instalment_reminder', $this->instalmentReminderBody($customer, $instalment), 'instalment:'.$instalment->id);
        });

        return $message?->fresh();
    }

    /**
     * A message from its template in config/sms.php → templates. Every template can use {name},
     * {customer_number}, {balance}, {balance_text}, {pay} and {phone} (the business contact number).
     *
     * {statement} is the customer's own statement link (StatementLinks), while that setting is on. It goes in only
     * when it costs nothing: the text stays within 2 parts and has no more parts than without it.
     *
     * @param  array<string, string>  $values
     * @param  bool  $nothingToPay  leave out the sentence saying how to pay
     * @param  bool  $withLink  false once the link has been left out
     */
    private function render(string $kind, Customer $customer, array $values, ?string $name = null, bool $nothingToPay = false, bool $withLink = true, ?string $balance = null): string
    {
        $balance ??= $this->accounts->accountBalance($customer);
        $pay = PaymentInstructions::text($customer);
        $template = (string) config('sms.templates.'.$kind, '');
        // Nothing to pay (credit covers it): no "Pay by … to M-Pesa" under "TOTAL DUE KES 0.00".
        if ($pay === '' || $nothingToPay) {
            // No Paybill set: the sentence saying how to pay goes, not just the placeholder.
            // The sentence goes from just after the previous full stop, so the space before the next one stays
            // ("…still unpaid.Unpaid bills…" ran two sentences together).
            $template = (string) preg_replace('/\s*[^.]*\{pay\}[^.]*\./', '', $template);
        }
        // Checked for length with a link of the real length; the customer's link is only looked up (or made) once
        // it fits. Without one, the words before {statement} go with it, from the previous full stop ("Statement:"),
        // so "Statement: Queries: ..." is never sent. A link ends no sentence with "." (phones took the dot into it).
        $sampleLink = StatementLinks::url(str_repeat('0', StatementLinks::TOKEN_LENGTH));
        $useLink = $withLink && StatementLinks::enabled() && str_contains($template, '{statement}');
        if (! $useLink) {
            $template = (string) preg_replace('/\s*[^.\n]*\{statement\}\.?/', '', $template);
        }
        $text = strtr($template, $values + [
            // The number only beside the Paybill account it explains: receipts and notices stay 1 SMS part.
            '{name}' => str_contains($template, '{pay}') ? self::addressee($customer, $name) : ($name ?? self::firstName($customer)),
            '{customer_number}' => (string) $customer->customer_number,
            // A customer in credit read "New balance: KES -6,084.31": say it in words.
            '{balance}' => Decimal::compare($balance, '0') < 0 ? '0.00 (credit KES '.Decimal::format(ltrim($balance, '-')).')' : Decimal::toPay($balance),
            // The balance as a sentence: "KES 0.00 (credit KES 600.00)" gave a customer in credit two amounts.
            '{balance_text}' => match (true) {
                // The app has no opening balance for this customer yet (go-live not finished): a figure would be
                // wrong, and three customers in credit would have been told they owe. The receipt still goes.
                str_contains($template, '{balance_text}') && UnconfirmedOpeningBalances::has($customer->id) => 'Your account balance is being updated',
                Decimal::compare($balance, '0') > 0 => 'You now owe KES '.Decimal::toPay($balance),
                Decimal::compare($balance, '0') < 0 => 'You have KES '.Decimal::format(ltrim($balance, '-')).' credit',
                default => 'Your account is fully paid',
            },
            '{pay}' => $pay,
            '{phone}' => (string) config('billing.business.phone', ''),
            '{statement}' => $sampleLink,
        ]);

        // Tidy what an empty setting leaves behind, e.g. "Queries: ." when no phone is configured.
        $text = trim((string) preg_replace(['/ ?Queries: ?\.?$/m', '/Pay via M-Pesa:? ?(\n|$)/'], ['', '$1'], $text));
        // Over 2 SMS parts (a long name, large figures, a long account reference): the least needed words go
        // first, the "Queries" phone and then the name, so the amounts, how to pay and the due date stay.
        $fits = fn (string $body) => mb_strlen($plain = Messenger::plain($body, cut: false)) <= Messenger::MAX_LENGTH && MessageTemplate::parts($plain) <= self::TARGET_PARTS;
        if ($useLink) {
            // Only where it costs nothing: within 2 parts, and no more parts than the text without it (a 1-part receipt
            // stays 1 part), with nothing else ("Queries", the name) given up for it.
            $without = $this->render($kind, $customer, $values, $name, $nothingToPay, withLink: false, balance: $balance);
            $parts = fn (string $body): int => MessageTemplate::parts(Messenger::plain($body, cut: false));
            $link = $fits($text) && $parts($text) <= $parts($without) ? $this->statementLinks->urlForText($customer) : null;
            if ($link === null) {
                return $without;
            }
            $text = str_replace($sampleLink, $link, $text);
        }
        if (! $fits($text)) {
            $text = trim((string) preg_replace('/ ?Queries: ?[^\n]*$/m', '', $text));
        }
        if (! $fits($text) && $name === null) {
            // (Keeping "nothing to pay": dropping it brought "Pay by ... to M-Pesa" back under "TOTAL DUE KES 0.00".)
            return $this->render($kind, $customer, $values, 'Customer', $nothingToPay, withLink: false, balance: $balance);
        }

        return $text;
    }

    /** A meter figure as on the dial: "1245" or "1245.5", never "1,245.00". */
    private static function reading(string $value): string
    {
        $plain = Decimal::normalize($value, 2);

        return str_contains($plain, '.') ? rtrim(rtrim($plain, '0'), '.') : $plain;
    }

    /**
     * Who a text that says how to pay is to: "Mary (customer no. 10231)". The number is the one after the "#" in the
     * Paybill account, so customers see what it is (client, 23 Dec 2026: "8104670#10231" alone was confusing). Where the name is dropped
     * to keep a text short ($name 'Customer'), the number stays: "Customer no. 10231".
     */
    private static function addressee(Customer $customer, ?string $name): string
    {
        $number = trim((string) $customer->customer_number);
        if ($number === '') {
            return $name ?? self::firstName($customer);
        }

        return $name === 'Customer' ? 'Customer no. '.$number : ($name ?? self::firstName($customer)).' (customer no. '.$number.')';
    }

    /** The first word of the customer's name ("Mary" for "Mary Wanjiku Kamau"), as texts address them. */
    public static function firstName(Customer $customer): string
    {
        $first = (string) strtok(trim((string) $customer->name), ' /,');

        return $first !== '' ? $first : 'Customer';
    }

    /** A phone shared by two accounts already told about this (one notice per phone, not per account). */
    private function phoneAlreadyTold(Customer $customer, string $kind, string $subjectPrefix): bool
    {
        $phone = PhoneNumber::kenyan($customer->phone);

        return $phone !== null && SmsMessage::query()->where('kind', $kind)->where('subject', 'like', $subjectPrefix.'%')->where('phone', $phone)
            ->where('customer_id', '!=', $customer->id)->exists();
    }

    private function safely(string $kind, callable $send): void
    {
        if (! config('sms.send.'.$kind, true)) {
            return;
        }
        try {
            $send();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
