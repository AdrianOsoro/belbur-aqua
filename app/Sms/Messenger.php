<?php

namespace App\Sms;

use App\Enums\BillStatus;
use App\Jobs\SendSms;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\PaymentArrangement;
use App\Models\PaymentArrangementInstalment;
use App\Models\ServiceInterruption;
use App\Models\SmsCampaign;
use App\Models\SmsMessage;
use App\Models\User;
use App\Queries\BillTextInbox;
use App\Queries\CollectionsWorklist;
use App\Queries\UnconfirmedOpeningBalances;
use App\Services\AccountService;
use App\Services\CollectionAgreementService;
use App\Services\MeterRereadService;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Records a customer message and queues it for sending once the surrounding transaction commits. */
final class Messenger
{
    /** Longest message, in characters (three SMS parts). */
    public const MAX_LENGTH = 459;

    /** The most SMS parts one text may cost (459 plain characters, fewer with special characters). */
    public const MAX_PARTS = 3;

    /**
     * Validation rule for wording typed by staff: what counts is the parts it costs once cleaned (an emoji or
     * an accented letter makes each part 70 characters, so 459 characters became 7 parts).
     *
     * @return \Closure(string, mixed, \Closure): void
     */
    public static function partsRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && MessageTemplate::parts(self::plain($value, false)) > self::MAX_PARTS) {
                $fail('This text would cost '.MessageTemplate::parts(self::plain($value, false)).' SMS parts; keep it to '.self::MAX_PARTS.' (remove emoji and special letters, or shorten it).');
            }
        };
    }

    /** A bill text still waiting after this many days is out of date and is skipped, not sent. */
    public const BILL_TEXT_MAX_AGE_DAYS = 45;

    /** Collections texts sent again on the next run when the last one never reached the customer. */
    private const RETRIED_WHEN_UNSENT = ['disconnection_warning', 'overdue_reminder', 'instalment_reminder'];

    /**
     * Africa's Talking codes that are about the number itself, so sending again will fail again. Anything else
     * (no credit, a wrong sender ID or API key on go-live morning) is retried once fixed.
     */
    public const PERMANENT_FAILURES = ['UserInBlacklist', 'UserInBlackList', 'InvalidPhoneNumber', 'UnsupportedNumberType',
        'UserDoesNotExist', 'UserIsInactive', 'DoNotDisturbRejection', 'NotNetworkSubscriber', 'NotNetworkSubcriber', 'UserAccountSuspended', 'UserNotSubscribedToProduct',
        // (Refused at send for the number's route: sent again every morning for ever, and the customer never reached
        // the field list.)
        'CouldNotRoute', 'RejectedByGateway'];

    /** Failures on our side (credit, sender ID): fixed by the office, so worth sending again. */
    public const OWN_SIDE_FAILURES = ['InsufficientBalance', 'InsufficientCredit', 'InvalidSenderId'];

    /** The error a delivery report gives a failed text (SmsDeliveryReportController::apply). */
    public const DELIVERY_FAILED_PREFIX = 'Not delivered: ';

    /**
     * Failed texts worth sending again: not a number refused for good, and not one the network took and then could
     * not deliver (phone off, dead SIM). Those were sent again every day, a paid text each time, for weeks.
     *
     * @param  \Illuminate\Database\Query\Builder|Builder<SmsMessage>  $query
     */
    public static function whereRetryableFailure(\Illuminate\Database\Query\Builder|Builder $query, string $column = 'error', string $statusColumn = 'status'): void
    {
        $query->where($statusColumn, SmsMessage::FAILED)->where(fn ($q) => $q->whereNull($column)->orWhere(function ($q) use ($column) {
            foreach (self::PERMANENT_FAILURES as $code) {
                $q->where($column, 'not ilike', '%'.$code.'%');
            }
            $q->where(function ($q) use ($column) {
                $q->where($column, 'not like', self::DELIVERY_FAILED_PREFIX.'%');
                foreach (self::OWN_SIDE_FAILURES as $code) {
                    $q->orWhere($column, 'ilike', '%'.$code.'%');
                }
            });
        }));
    }

    /**
     * A failed text that may still have reached the customer: the gateway had taken an earlier send (sent_at), and
     * what failed since was a re-send, for a reason worth retrying (no credit, a busy gateway). Not a delivery report
     * saying it was not delivered, even for a reason on our side, nor a number refused for good: those reached nobody.
     *
     * @param  \Illuminate\Database\Query\Builder|Builder<SmsMessage>  $query
     */
    public static function whereMaybeReachedFailure(\Illuminate\Database\Query\Builder|Builder $query): void
    {
        $query->whereNotNull('sent_at')->where(fn ($q) => self::whereRetryableFailure($q))
            ->where(fn ($q) => $q->whereNull('error')->orWhere('error', 'not like', self::DELIVERY_FAILED_PREFIX.'%'));
    }

    /**
     * Failed texts the app sends again by itself (the morning run, "Try failed texts again"): worth retrying, and not
     * one that may already have reached the customer (whereMaybeReachedFailure), which is sent again only on purpose,
     * on its own row. (The morning run re-sent such a reminder: the customer could get it twice.)
     *
     * @param  \Illuminate\Database\Query\Builder|Builder<SmsMessage>  $query
     */
    public static function whereRetryableUnreached(\Illuminate\Database\Query\Builder|Builder $query, string $prefix = ''): void
    {
        $query->where(fn ($q) => self::whereRetryableFailure($q, $prefix.'error', $prefix.'status'))
            ->where(fn ($q) => $q->whereNull($prefix.'sent_at')->orWhere($prefix.'error', 'like', self::DELIVERY_FAILED_PREFIX.'%'));
    }

    /** The same test as whereMaybeReachedFailure, for one text. */
    public static function isMaybeReachedFailure(SmsMessage $message): bool
    {
        if ($message->status !== SmsMessage::FAILED || $message->sent_at === null) {
            return false;
        }
        $error = (string) $message->error;
        if (str_starts_with($error, self::DELIVERY_FAILED_PREFIX)) {
            return false;
        }
        foreach (self::PERMANENT_FAILURES as $code) {
            if (stripos($error, $code) !== false) {
                return false;
            }
        }

        return true;
    }

    /** Whether texts really go to customers now (a provider is set up and test mode is off). */
    public static function isLive(): bool
    {
        // The same test as the gateway binding in AppServiceProvider.
        return config('sms.driver') === 'africastalking' && filled(config('sms.africastalking.api_key')) && ! config('sms.test_mode', false);
    }

    /** @var array<int, string> current wording for collections texts checked on release, by message id */
    private array $freshBodies = [];

    /** Whether the texts being released were each chosen on their own (Send on one text) rather than in bulk. */
    private bool $oneByOne = false;

    /** How many texts the last release() or resumePaused() skipped as out of date, for the screen to say so. */
    public int $skipped = 0;

    /** Edited bill texts put back on Bill texts by the last release (the account changed since the edit). */
    public int $backForReview = 0;

    /**
     * @param  string|null  $subject  what the message is about ("bill:12"); a subject is messaged once per kind
     */
    public function queue(Customer $customer, string $kind, string $body, ?string $subject = null, ?User $sentBy = null, bool $hold = false, ?string $toPhone = null): ?SmsMessage
    {
        // Normally the customer's main phone; a reply goes back to the number that texted in.
        $phone = PhoneNumber::kenyan($toPhone ?? $customer->phone);
        try {
            $message = DB::transaction(fn (): SmsMessage => SmsMessage::query()->create([
                'customer_id' => $customer->id, 'kind' => $kind, 'subject' => $subject,
                'phone' => $phone, 'body' => self::plain($body),
                'status' => $phone === null ? SmsMessage::SKIPPED : ($hold ? SmsMessage::HELD : SmsMessage::QUEUED),
                'error' => $phone === null ? 'No valid mobile number on the customer\'s account.' : null,
                'skip_reason' => $phone === null ? SkipReason::NoPhone->value : null,
                'sent_by' => $sentBy?->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            // Already messaged about this. A collections text that never reached the customer (no phone then,
            // failed, or only logged before texts went live) is tried again: it used to count as "warned" for ever.
            if ($phone === null || $hold || ! in_array($kind, self::RETRIED_WHEN_UNSENT, true)) {
                return null;
            }
            $retried = SmsMessage::query()->where('kind', $kind)->where('subject', $subject)
                ->where(fn ($q) => $q->where('status', SmsMessage::LOGGED)
                    // Not a number the network refuses for good (blacklisted, invalid): that failed again every day.
                    // Nor one taken and then not delivered (phone off): see whereRetryableFailure.
                    ->orWhere(fn ($q) => self::whereRetryableUnreached($q))
                    // ... or one that failed on a number corrected since (sent now to the new one)
                    ->orWhere(fn ($q) => $q->where('status', SmsMessage::FAILED)->where('phone', '!=', $phone))
                    // Skipped for no phone, or as out of date while sending was paused (it was lost for good).
                                        // ... or as no longer due while it waited (paid, a plan later cancelled): due again now, so warned now.
                    // (SkipReason::RETRYABLE: no phone then, out of date while paused, no longer due or owing while it
                    // waited, its kind switched off, or held back by a warning that then failed.)
                    ->orWhere(fn ($q) => $q->where('status', SmsMessage::SKIPPED)->whereIn('skip_reason', SkipReason::retryableValues())))
                // Dated now: the field countdown runs from when the warning really goes out, not from a logged
                // or failed attempt weeks earlier.
                ->update(['phone' => $phone, 'body' => self::plain($body), 'status' => SmsMessage::QUEUED, 'error' => null, 'skip_reason' => null, 'sent_at' => null, 'customer_id' => $customer->id, 'created_at' => now(), 'updated_at' => now()]);
            if ($retried !== 1) {
                return null;
            }
            $message = SmsMessage::query()->where('kind', $kind)->where('subject', $subject)->firstOrFail();
        }
        if ($phone !== null && ! $hold) {
            SendSms::dispatch($message->id)->afterCommit();
        }

        return $message;
    }

    /**
     * A message body ready to send: typographic punctuation swapped for plain characters (one curly
     * apostrophe in a name made every part hold 70 characters instead of 160, doubling the cost), then
     * cut to the longest message.
     */
    public static function plain(string $body, bool $cut = true): string
    {
        $body = strtr(trim($body), ['’' => "'", '‘' => "'", '‚' => "'", '“' => '"', '”' => '"', '„' => '"',
            '–' => '-', '—' => '-', '…' => '...', "\u{00A0}" => ' ', '•' => '-', '×' => 'x',
            // Not in the SMS alphabet either: one "m³" in an interruption notice made 106 texts cost 4 parts each.
            '³' => '3', '²' => '2', '°' => ' deg', '`' => "'", '´' => "'"]);
        // Letters with marks the SMS alphabet lacks ("Wanjirũ", "Kĩmani"): written without the mark. One of them
        // made each part hold 70 characters and a bill text lost its amounts to fit.
        if (preg_match('/[^\x00-\x7F]/u', $body) === 1 && class_exists(\Normalizer::class)) {
            $body = (string) preg_replace('/(?<=[A-Za-z])\p{Mn}+/u', '', (string) \Normalizer::normalize($body, \Normalizer::FORM_D));
            $body = (string) \Normalizer::normalize($body, \Normalizer::FORM_C);
        }

        if (! $cut) {
            return $body;
        }
        // Cut to what fits in MAX_PARTS parts: "|" and other two-place characters count twice, so cutting at 459
        // characters still made a 4-part text.
        // Whole lines from the end first (the "Queries" line before the amounts), then characters.
        while (str_contains($body, "\n") && (mb_strlen($body) > self::MAX_LENGTH || MessageTemplate::parts($body) > self::MAX_PARTS)) {
            $body = rtrim(mb_substr($body, 0, (int) mb_strrpos($body, "\n")));
        }
        $body = mb_substr($body, 0, self::MAX_LENGTH);
        while (mb_strlen($body) > 0 && MessageTemplate::parts($body) > self::MAX_PARTS) {
            $body = mb_substr($body, 0, -1);
        }

        return $body;
    }

    /** A message an administrator writes to one customer. Sent even if they opted out of announcements. */
    public function sendFromStaff(Customer $customer, string $body, User $author): SmsMessage
    {
        return $this->queue($customer, 'manual', $body, null, $author) ?? throw new \LogicException('A staff message has no subject and cannot be a duplicate.');
    }

    /** What the last release left unsent, for the toast: " 2 out of date were skipped: …". */
    public function leftOutNote(): string
    {
        return ($this->skipped > 0 ? ' '.$this->skipped.' '.($this->skipped === 1 ? 'was' : 'were').' not sent (out of date or no longer needed): see Messages for why.' : '')
            .($this->backForReview > 0 ? ' '.$this->backForReview.' '.($this->backForReview === 1 ? 'text is' : 'texts are').' back on Bill texts to check (see the note on each).' : '');
    }

    /**
     * Bill texts waiting for approval whose bill is past its due date: they would be skipped when sent ("please
     * pay by" a date gone), so they are skipped now and leave the approval list. Corrected-bill texts stay.
     */
    public static function skipPastDueHeld(): int
    {
        $today = now()->timezone(BusinessDate::timezone())->format('Y-m-d');

        // A correction that waited on its bill text, once that text went out (with the corrected figures).
        $settled = SmsMessage::query()->where('kind', 'bill_issued')->where('status', SmsMessage::HELD)->where('error', self::WAITING_ON_ORIGINAL)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('sms_messages as o')->where('o.kind', 'bill_issued')
                ->where('o.subject_type', 'bill')->whereColumn('o.subject_id', 'sms_messages.subject_id')->where('sms_messages.subject_type', 'bill_correction')->whereIn('o.status', [SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::DELIVERED]))
            ->update(SmsMessage::skipped('Not sent: the bill text that went out already shows the corrected figures.') + ['updated_at' => now()]);

        return $settled + SmsMessage::query()->where('kind', 'bill_issued')->where('status', SmsMessage::HELD)->where('subject_type', 'bill')
            ->whereIn('subject_id', DB::table('bills')->whereDate('due_date', '<', $today)->select('id'))
            ->update(SmsMessage::skipped('Not sent: out of date, the bill\'s due date passed before the text was approved.') + ['updated_at' => now()]);
    }

    /**
     * Send held messages. A bill text nobody edited is rebuilt first, so it shows the account as it
     * stands now (a payment may have come in since the bill was issued).
     *
     * @param  iterable<SmsMessage>  $messages
     */
    public function release(iterable $messages, bool $oneByOne = false): int
    {
        $sent = 0;
        $this->skipped = 0;
        $this->backForReview = 0;
        $this->oneByOne = $oneByOne;
        foreach ($messages as $message) {
            if ($message->status === SmsMessage::HELD && $this->sendWaiting($message, SmsMessage::HELD)) {
                $sent++;
                if ($message->kind === 'bill_issued') {
                    app(MeterRereadService::class)->withdrawForSubject($message->subject, 'Not needed: the bill text was approved and sent.');
                }
            }
        }

        return $sent;
    }

    /**
     * Bill texts approved while texts were only logged (test week), sent now that texts are live: each through
     * the same checks as a waiting text (current, not due, rebuilt with today's account).
     *
     * @param  iterable<SmsMessage>  $messages
     */
    public function sendLogged(iterable $messages): int
    {
        $sent = 0;
        $this->skipped = 0;
        $this->backForReview = 0;
        if (! self::isLive()) {
            return 0;
        }
        foreach ($messages as $message) {
            if ($message->status === SmsMessage::LOGGED && $message->kind === 'bill_issued' && $this->sendWaiting($message, SmsMessage::LOGGED)) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Send a failed message again. A message that may already have reached the customer (unconfirmed, or a
     * send that was interrupted) is only re-sent when an administrator says so, after checking Africa's Talking.
     *
     * @return bool whether it was queued
     */
    public function retry(SmsMessage $message, ?User $evenIfMaybeSentBy = null): bool
    {
        $this->skipped = 0;
        $this->backForReview = 0;
        if ($message->phone === null) {
            return false;
        }
        if ($message->status === SmsMessage::FAILED) {
            // As for a paused text: to the current phone, rebuilt, and not when out of date.
            return $this->sendWaiting($message, SmsMessage::FAILED);
        }
        // A bill text approved while texts were only logged (test week) can be sent once texts are live, while
        // its bill is current and not yet due (sendWaiting checks that).
        if ($message->status === SmsMessage::LOGGED && $message->kind === 'bill_issued' && self::isLive()) {
            return $this->sendWaiting($message, SmsMessage::LOGGED);
        }
        if ($evenIfMaybeSentBy === null || ! $message->maybeSent()) {
            return false;
        }
        $requeued = DB::transaction(function () use ($message, $evenIfMaybeSentBy): bool {
            $requeued = SmsMessage::query()->whereKey($message->id)->where('status', $message->status)
                // (Marked as sent before, attempts at least 1, even when the worker died mid-send before counting it:
                // a deliberate re-send is not skipped as out of date, and parked by a pause it still counts.)
                ->update(['status' => SmsMessage::QUEUED, 'attempts' => DB::raw('GREATEST(attempts, 1)'), 'sent_at' => DB::raw('COALESCE(sent_at, updated_at)'), 'updated_at' => now()]) === 1;
            $requeued && ActivityLog::record('text re-sent', $message, [], 'Sent a text again that may already have reached the customer (checked by '.$evenIfMaybeSentBy->name.').');

            return $requeued;
        });
        $requeued && SendSms::dispatch($message->id)->afterCommit();

        return $requeued;
    }

    /**
     * Try every text that failed in the last few days again (a wrong sender ID, key or credit at go-live failed
     * a whole batch, and each had to be tried again by hand). Not one the network refuses for good.
     */
    public function retryFailed(int $days = 3): int
    {
        $queued = $skipped = $back = 0;
        self::retryableFailed($days)->orderBy('id')->chunkById(200, function ($messages) use (&$queued, &$skipped, &$back) {
            foreach ($messages as $message) {
                $this->retry($message) && $queued++;
                $skipped += $this->skipped;
                $back += $this->backForReview;
            }
        });
        $this->skipped = $skipped;
        $this->backForReview = $back;

        return $queued;
    }

    /**
     * Failed texts worth trying again together: recent, not staff alerts (one about a stopped worker two days
     * ago is no news now) nor test texts (sms:check --send-test, sent again by running it again), not numbers the
     * network refuses for good.
     *
     * @return Builder<SmsMessage>
     */
    public static function retryableFailed(int $days = 3): Builder
    {
        // (Not one taken and not delivered, phone off: the button re-sent those daily, and re-dated a warning, so
        // the field visit slipped. The per-row "Try again" is still there for a deliberate retry.)
        // (Nor a failed re-send of one the gateway had already taken: it may have reached the customer, so sending it
        // again is the deliberate per-row choice, not the bulk button's.)
        return SmsMessage::query()->whereNotIn('kind', ['system_alert', 'test'])->whereNotNull('phone')->where('updated_at', '>=', now()->subDays($days))
            ->where(fn ($q) => self::whereRetryableUnreached($q));
    }

    /** Send every paused text (after the pause switch is turned off, or the next day under the daily limit). */
    public function resumePaused(): int
    {
        $resumed = 0;
        $this->skipped = 0;
        $this->backForReview = 0;
        SmsMessage::query()->where('status', SmsMessage::PAUSED)->orderBy('id')
            ->chunkById(500, function ($messages) use (&$resumed) {
                foreach ($messages as $message) {
                    if ($this->sendWaiting($message, SmsMessage::PAUSED)) {
                        $resumed++;
                    }
                }
            });

        return $resumed;
    }

    /**
     * Send a text that has been waiting (held for review, or paused), as things stand now. It goes to the
     * customer's current phone (a corrected number used to be ignored), an unedited bill text is rebuilt
     * with today's account, and a text that is out of date is skipped instead of sent: weeks-old bill texts
     * ("Send all" once offered June to September in one go), a reminder for a debt since paid.
     * Each step is a conditional UPDATE on the row as it is now, so a text another administrator just
     * skipped is not sent, and one they just edited keeps their wording.
     */
    /**
     * The last check before a queued text is handed to the provider, with the account as it is now: a text
     * queued a while ago (a busy queue, a retry) still went to a customer who had since texted STOP, been
     * deactivated, changed phone, paid, or agreed a plan. Skips it (with the reason) or brings its phone and
     * collections figures up to date. Returns whether it may be sent.
     */
    public function checkBeforeSend(SmsMessage $message): bool
    {
        $queued = fn () => SmsMessage::query()->whereKey($message->id)->where('status', SmsMessage::QUEUED);
        if ($message->copy_of_id !== null) {
            return $this->secondPhoneStillDue($message, SmsMessage::QUEUED);
        }
        if ($this->originalOnItsWay($message)) {
            $queued()->update(['status' => SmsMessage::HELD, 'error' => self::WAITING_ON_ORIGINAL, 'updated_at' => now()]);

            return false;
        }
        if ($this->billTextWaitsForBalance($message, SmsMessage::QUEUED)) {
            return false;
        }
        if (($reason = $this->outOfDate($message, SmsMessage::QUEUED)) !== null) {
            $queued()->update(SmsMessage::skipped($reason) + ['updated_at' => now()]);

            return false;
        }
        $changes = [];
        if (! in_array($message->kind, ['self_service', 'system_alert'], true) && $message->customer !== null) {
            $phone = PhoneNumber::kenyan($message->customer->phone);
            if ($phone === null) {
                $queued()->update(SmsMessage::skipped('No valid mobile number on the customer\'s account.') + ['updated_at' => now()]);

                return false;
            }
            if ($phone !== $message->phone) {
                $changes['phone'] = $phone; // the customer's number was corrected after it was queued
            }
        }
        if (isset($this->freshBodies[$message->id])) {
            $changes['body'] = self::plain($this->freshBodies[$message->id]);
            unset($this->freshBodies[$message->id]);
        }
        // An unedited bill text is built again with today's figures, as when it is released: one already in
        // the queue when its reading was corrected went out with the old amounts.
        if ($message->edited_at === null && ($bill = $this->billOf($message)) !== null) {
            $notifications = app(CustomerNotifications::class);
            $body = self::plain(str_contains((string) $message->subject, ':corrected:') ? $notifications->correctedBillBody($bill) : $notifications->billBody($bill));
            if ($body !== $message->body) {
                $changes['body'] = $body;
            }
        }
        if ($changes !== []) {
            $queued()->update($changes + ['updated_at' => now()]);
            $message->refresh();
        }

        return true;
    }

    /**
     * Takes a failed text off the Overview's Today list once an administrator has dealt with it. The text stays as it
     * is, failed, on Messages. False when it is not failed (any more) or was already dismissed.
     */
    public function dismissFromOverview(SmsMessage $message, ?User $by): bool
    {
        return DB::transaction(function () use ($message, $by): bool {
            $by = Staff::admin($by);
            // (Not through the model, which would set updated_at: a failure counts as recent by it, so dismissing one
            // would have put it back among those "Try failed texts again" sends.)
            $dismissed = DB::table('sms_messages')->where('id', $message->id)->where('status', SmsMessage::FAILED)
                ->where(fn ($q) => $q->whereNull('overview_dismissed_at')->orWhereColumn('overview_dismissed_at', '<', 'updated_at'))
                ->update(['overview_dismissed_at' => now(), 'overview_dismissed_by' => $by->id]) === 1;
            if ($dismissed) {
                ActivityLog::record('dismissed', $message, [], 'Failed text to '.($message->customer->name ?? $message->phone ?? 'staff').' taken off the Overview: '.$message->error);
            }

            return $dismissed;
        });
    }

    /** How long a copy to the second phone stays worth sending after its text went to the first. */
    public const SECOND_PHONE_MAX_AGE_HOURS = 48;

    /**
     * The same text, to the customer's second phone, once it has gone to the first: every check (out of date, opted
     * out, rebuilt with today's figures) was made on the text itself, so the copy carries its final wording. Its
     * own row, for its delivery report, the daily limit and Messages. Not when the second phone is the first.
     */
    public function queueSecondPhone(SmsMessage $original): ?SmsMessage
    {
        if ($original->copy_of_id !== null || $original->customer_id === null || in_array($original->kind, SmsMessage::NOT_TO_SECOND_PHONE, true)) {
            return null;
        }
        $customer = Customer::query()->find($original->customer_id);
        $phone = PhoneNumber::kenyan($customer?->alt_phone);
        if ($customer === null || $phone === null || $phone === $original->phone || $phone === PhoneNumber::kenyan($customer->phone)) {
            return null;
        }
        if ($this->announcedTo($phone, $original)) {
            return null;
        }
        try {
            // (In its own savepoint: a clash inside a caller's transaction aborted the whole of it.)
            $copy = DB::transaction(fn (): SmsMessage => SmsMessage::query()->create([
                'customer_id' => $customer->id, 'kind' => $original->kind, 'copy_of_id' => $original->id,
                'phone' => $phone, 'body' => $original->body, 'status' => SmsMessage::QUEUED, 'sent_by' => $original->sent_by,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null; // already copied
        }
        SendSms::dispatch($copy->id)->afterCommit();

        return $copy;
    }

    /**
     * Whether this phone already has, or is about to get, the same text of the same announcement from another
     * customer: one customer's second phone can be another's first (a landlord's and a tenant's).
     */
    private function announcedTo(string $phone, SmsMessage $original): bool
    {
        if ($original->kind !== 'announcement' || ! config('sms.announcements_once_per_phone', true)
            || preg_match('/\Acampaign:\d+:/', (string) $original->subject, $campaign) !== 1) {
            return false;
        }
        $sameCampaign = $campaign[0].'%';

        // (A text that failed or was skipped did not reach the phone: the copy still goes.)
        return SmsMessage::query()->where('kind', 'announcement')->where('phone', $phone)->where('body', $original->body)
            ->whereKeyNot($original->id)->whereNotIn('status', [SmsMessage::FAILED, SmsMessage::SKIPPED])
            ->where(fn ($q) => $q->where('subject', 'like', $sameCampaign)
                ->orWhereIn('copy_of_id', SmsMessage::query()->select('id')->where('kind', 'announcement')->where('subject', 'like', $sameCampaign)))
            ->exists();
    }

    /**
     * Whether a copy for the second phone may still go, as things are now: the customer still active and the number
     * still their second phone (corrected, it goes to the new one; removed, or made their first, it does not), not
     * an announcement after STOP, not a kind switched off since, and not days late.
     */
    private function secondPhoneStillDue(SmsMessage $copy, string $from): bool
    {
        $customer = Customer::query()->find($copy->customer_id);
        $phone = PhoneNumber::kenyan($customer?->alt_phone);
        $reason = match (true) {
            $customer === null || $customer->status !== 'ACTIVE' => 'Not sent: the customer is no longer active.',
            $phone === null || $phone === PhoneNumber::kenyan($customer->phone) => 'Not sent: the customer has no second phone now.',
            $copy->kind === 'announcement' && $customer->sms_opt_out => 'Not sent: the customer texted STOP for announcements.',
            $copy->created_at !== null && $copy->created_at->lt(now()->subHours(self::SECOND_PHONE_MAX_AGE_HOURS)) => 'Not sent: out of date, it waited more than '.(self::SECOND_PHONE_MAX_AGE_HOURS / 24).' days.',
            default => $this->kindSwitchedOff($copy, $from),
        };
        $waiting = SmsMessage::query()->whereKey($copy->id)->where('status', $from);
        if ($reason !== null) {
            $this->skipped += $waiting->update(SmsMessage::skipped($reason) + ['updated_at' => now()]);

            return false;
        }
        if ($phone !== $copy->phone) {
            $waiting->update(['phone' => $phone, 'updated_at' => now()]);
            $copy->refresh();
        }

        return true;
    }

    private const WAITING_ON_ORIGINAL = 'Waiting: the bill text itself is being sent now, with the corrected figures. If it goes out, this one is not needed; if it fails, use Try again on the bill text on Messages.';

    /**
     * A corrected-bill text while the bill text itself is queued or being sent, unedited (so built with the
     * corrected figures): not sent as well, but kept for review rather than dropped (if that send then failed,
     * the correction was lost too).
     */
    private function originalOnItsWay(SmsMessage $message): bool
    {
        return preg_match('/\Abill:(\d+):corrected:/', (string) $message->subject, $m) === 1
            && SmsMessage::query()->where('kind', 'bill_issued')->where('subject', 'bill:'.$m[1])
                ->whereIn('status', [SmsMessage::QUEUED, SmsMessage::SENDING])->whereNull('edited_at')->exists();
    }

    /**
     * Texts that quote what the customer owes or has paid towards: not sent while the customer's opening balance is
     * unconfirmed (UnconfirmedOpeningBalances), as the figure would be wrong. A receipt still goes, without the
     * balance (CustomerNotifications); a bill text waits on Bill texts; the others are skipped and come again.
     */
    public const BALANCE_KINDS = ['bill_issued', 'overdue_reminder', 'disconnection_warning', 'instalment_reminder', 'arrangement_agreed'];

    public const OPENING_BALANCE_UNCONFIRMED = 'Not sent: the opening balance is not confirmed on the go-live checklist, so the balance in this text would be wrong. Confirm it there.';

    public const BILL_TEXT_WAITS_FOR_BALANCE = 'Waiting: this customer\'s opening balance is not confirmed on the go-live checklist, so the total due would be wrong. Confirm it there, then send.';

    /** A bill text sent on its way for a customer whose opening balance is unconfirmed: back to Bill texts. */
    private function billTextWaitsForBalance(SmsMessage $message, string $from): bool
    {
        if ($message->kind !== 'bill_issued' || ! UnconfirmedOpeningBalances::has($message->customer_id)) {
            return false;
        }
        $this->backForReview += SmsMessage::query()->whereKey($message->id)->where('status', $from)
            ->update(['status' => SmsMessage::HELD, 'error' => self::BILL_TEXT_WAITS_FOR_BALANCE, 'updated_at' => now()]);

        return true;
    }

    /** What the activity log calls a waiting text an administrator sends on its way, by where it waited. */
    private const RELEASED_ACTIONS = [
        SmsMessage::HELD => 'text approved',
        SmsMessage::LOGGED => 'logged text sent',
        SmsMessage::FAILED => 'text sent again',
        SmsMessage::PAUSED => 'paused text sent',
    ];

    private function sendWaiting(SmsMessage $message, string $from): bool
    {
        $waiting = fn () => SmsMessage::query()->whereKey($message->id)->where('status', $from);
        if ($message->copy_of_id !== null) {
            if (! $this->secondPhoneStillDue($message, $from)) {
                return false;
            }
            $released = $waiting()->update(['status' => SmsMessage::QUEUED, 'error' => null, 'updated_at' => now()]
                + ($from === SmsMessage::FAILED && ! self::isMaybeReachedFailure($message) ? ['sent_at' => null] : []));
            $released === 1 && SendSms::dispatch($message->id);

            return $released === 1;
        }
        if ($this->billTextWaitsForBalance($message, $from)) {
            return false;
        }
        if ($this->originalOnItsWay($message)) {
            $this->backForReview += $waiting()->update(['status' => SmsMessage::HELD, 'error' => self::WAITING_ON_ORIGINAL, 'updated_at' => now()]);

            return false;
        }
        // An edited bill text the account has moved on from, coming back from a pause, failure or test week: back
        // to Bill texts to be checked (it was skipped with advice no screen could follow, and never sent).
        // (Also one sent with "Send all": it stays on Bill texts instead of being lost; sent on its own, it goes.)
        if ((in_array($from, [SmsMessage::PAUSED, SmsMessage::FAILED, SmsMessage::LOGGED], true) || ($from === SmsMessage::HELD && ! $this->oneByOne))
            && $message->kind === 'bill_issued' && $message->edited_at !== null
            && $message->customer_id !== null && BillTextInbox::accountChangedSince((int) $message->customer_id, $message->edited_at)) {
            $this->backForReview += $waiting()->update(['status' => SmsMessage::HELD, 'error' => 'Back for review: the account changed after the wording was edited. Edit it again or send it on its own as it is.', 'updated_at' => now()]);

            return false;
        }
        if (($reason = $this->outOfDate($message, $from)) !== null) {
            $this->skipped += $waiting()->update(SmsMessage::skipped($reason) + ['updated_at' => now()]);

            return false;
        }
        $changes = ['status' => SmsMessage::QUEUED, 'error' => null, 'updated_at' => now()];
        // Sent on its own on purpose: the edited wording is approved as of now, so a later pause or failure
        // compares changes with this moment, not with when it was edited.
        if ($from === SmsMessage::HELD && $this->oneByOne && $message->edited_at !== null) {
            $changes['edited_at'] = now();
        }
        if (! in_array($message->kind, ['self_service', 'system_alert'], true) && $message->customer !== null) {
            $phone = PhoneNumber::kenyan($message->customer->phone);
            if ($phone === null) {
                $this->skipped += $waiting()->update(SmsMessage::skipped('No valid mobile number on the customer\'s account.') + ['updated_at' => now()]);

                return false;
            }
            $changes['phone'] = $phone;
        }
        // (Not one the gateway had taken before, whose re-send failed: it may have reached the customer, so it keeps
        // its first send's date and stays counted; re-dated and cleared, a retry while credit was out un-counted the
        // warning, it went again the next day, and the field visit slipped. Only to the same phone, though: one
        // that reached nobody, or went to a number since corrected, is a new send dated now.)
        $maybeReached = $from === SmsMessage::FAILED && self::isMaybeReachedFailure($message) && ($changes['phone'] ?? $message->phone) === $message->phone;
        // Collections texts go with today's figures, dated when they go (the field countdown runs from then).
        if (isset($this->freshBodies[$message->id])) {
            // (Not re-dated when it may already have reached the customer and was parked after being sent again: its
            // countdown runs from the first send.)
            $changes += ['body' => self::plain($this->freshBodies[$message->id])] + (($from === SmsMessage::PAUSED && $message->sent_at !== null) || $maybeReached ? [] : ['created_at' => now()]);
            unset($this->freshBodies[$message->id]);
        }
        // (A failed collections text sent again is dated now too, so the send job's age check lets it go.)
        if ($from === SmsMessage::FAILED && ! $maybeReached && in_array($message->kind, ['overdue_reminder', 'disconnection_warning', 'instalment_reminder'], true)) {
            $changes['created_at'] ??= now();
        }
        // A failed text sent again is a new send: it has not reached anyone yet.
        if ($from === SmsMessage::FAILED && ! $maybeReached) {
            $changes['sent_at'] = null;
        }
        $released = 0;
        if ($message->edited_at === null && ($bill = $this->billOf($message)) !== null) {
            $notifications = app(CustomerNotifications::class);
            $body = str_contains((string) $message->subject, ':corrected:') ? $notifications->correctedBillBody($bill) : $notifications->billBody($bill);
            $released = $waiting()->whereNull('edited_at')->update($changes + ['body' => self::plain($body)]);
        } elseif ($message->edited_at === null && ($payment = $this->paymentOf($message)) !== null) {
            // A paused receipt's "New balance" was the balance when it was written.
            $released = $waiting()->whereNull('edited_at')->update($changes + ['body' => self::plain(app(CustomerNotifications::class)->receiptBody($payment))]);
        } elseif ($message->customer !== null && ($campaign = $this->campaignOf($message)) !== null) {
            // So is a paused announcement's {balance}: written again with today's.
            $balance = app(AccountService::class)->accountBalances([$message->customer->id])->get($message->customer->id);
            $released = $waiting()->update($changes + ['body' => self::plain(MessageTemplate::render($campaign->body, $message->customer, $balance))]);
        }
        if ($released === 0) {
            $released = $waiting()->update($changes);
        }
        if ($released === 1) {
            SendSms::dispatch($message->id);
            // Who sent it on its way: an administrator's approval, "Try again" or "Send paused texts". (A bill text
            // recorded in test week went out by hand on 23 Dec 2026 with no name against it.) Not the morning run.
            if (($by = Auth::user()) instanceof User) {
                ActivityLog::record(self::RELEASED_ACTIONS[$from] ?? 'text sent', $message, [], (SmsMessage::KINDS[$message->kind] ?? 'A')
                    .' text to '.($message->customer->name ?? $message->phone ?? 'staff').': sent by '.$by->name.'.');
            }
        }

        return $released === 1;
    }

    /**
     * Why a waiting text should no longer be sent, or null: each rule in turn, the first that applies wins (the
     * order matters). It was one 200-line method; some rules also rebuild the text with today's figures
     * (freshBodies) once the earlier ones have passed.
     */
    private function outOfDate(SmsMessage $message, string $from): ?string
    {
        $customer = $message->customer;
        // A notice about an interruption still to come stays news until it is over (one paused overnight by the
        // daily limit was dropped, and customers were not told about tomorrow's shutdown).
        $interruption = $message->kind === 'interruption_notice' && preg_match('/\Ainterruption:(\d+):/', (string) $message->subject, $m) === 1
            ? ServiceInterruption::query()->find((int) $m[1]) : null;

        return $this->noLongerForThisCustomer($message, $customer, $from)
            ?? (in_array($message->kind, self::BALANCE_KINDS, true) && $message->kind !== 'bill_issued' && UnconfirmedOpeningBalances::has($message->customer_id)
                ? self::OPENING_BALANCE_UNCONFIRMED : null)
            ?? ($message->kind === 'bill_issued' ? $this->billTextOutOfDate($message) : null)
            ?? ($message->kind === 'payment_received' ? $this->receiptOutOfDate($message) : null)
            ?? $this->kindSwitchedOff($message, $from)
            ?? $this->interruptionOver($message, $interruption)
            ?? $this->planTextOutOfDate($message, $customer, $from)
            ?? $this->missedReadingOutOfDate($message)
            ?? $this->leakOutOfDate($message)
            ?? $this->tooOld($message, $from, $interruption)
            ?? $this->editedBeforeAccountChanged($message, $from)
            ?? $this->collectionsTextOutOfDate($message, $customer, $from);
    }

    /** The customer left, opted out, changed their mind, or left the announcement's audience. */
    private function noLongerForThisCustomer(SmsMessage $message, ?Customer $customer, string $from): ?string
    {
        if ($customer !== null && $customer->status !== 'ACTIVE' && $message->kind !== 'system_alert') {
            return 'Not sent: the customer is no longer active.';
        }
        if ($customer !== null && $message->kind === 'announcement' && $customer->sms_opt_out) {
            return 'Not sent: the customer texted STOP for announcements.';
        }
        // A STOP or START confirmation that waited, when the customer has changed it back since: sent last, it told
        // them announcements were off when they were on again.
        if ($customer !== null && preg_match('/\Aopt:(stop|start):/', (string) $message->subject, $opt) === 1 && (bool) $customer->sms_opt_out !== ($opt[1] === 'stop')) {
            return 'Not sent: the customer changed this since.';
        }
        // (Nor one a newer confirmation to the same phone replaces: STOP, START, STOP across a pause sent "no longer
        // get announcements" twice.)
        if ($message->kind === 'self_service' && str_starts_with((string) $message->subject, 'opt:')
            && SmsMessage::query()->where('kind', 'self_service')->where('phone', $message->phone)->where('subject', 'like', 'opt:%')->where('id', '>', $message->id)->exists()) {
            return 'Not sent: a newer confirmation replaces it.';
        }
        // An announcement that waited (paused, failed) and whose audience the customer has left since, such as
        // "owing at least 1,000" after paying in full: it told a customer who had paid to pay or be disconnected.
        if ($customer !== null && $from !== SmsMessage::QUEUED && ($campaign = $this->campaignOf($message)) !== null
            && ! Customer::query()->whereKey($customer->id)->whereIn('id', app(MessageAudience::class)->query($campaign->audience, $campaign->audience_options ?? []))->exists()) {
            return 'Not sent: the customer is no longer in this announcement\'s audience.';
        }

        return null;
    }

    /** A bill text, or a corrected-bill text, out of date or already covered by another. */
    private function billTextOutOfDate(SmsMessage $message): ?string
    {
        $bill = $this->billOf($message);
        if ($bill === null) {
            return 'Not sent: the bill no longer exists.';
        }
        // (A correction of an older bill still goes: it fixes figures the customer already has.)
        if (! str_contains((string) $message->subject, ':corrected:')
            && Bill::query()->where('connection_id', $bill->connection_id)->where('billing_period', '>', $bill->billing_period)->where('status', '!=', BillStatus::Void->value)->exists()) {
            return 'Not sent: out of date, a later bill has been issued.';
        }
        // A corrected-bill text has no due date in it and corrects a bill of any age.
        $corrected = str_contains((string) $message->subject, ':corrected:');
        // "Please pay by" a date already gone reads as a mistake; reminders cover a bill past its due date.
        if (! $corrected && $bill->due_date->format('Y-m-d') < now()->timezone(BusinessDate::timezone())->format('Y-m-d')) {
            return 'Not sent: out of date, the bill\'s due date ('.$bill->due_date->format('j M Y').') has passed.';
        }
        if (! $corrected && $bill->created_at !== null && $bill->created_at->lt(now()->subDays(self::BILL_TEXT_MAX_AGE_DAYS))) {
            return 'Not sent: out of date, the bill was issued more than '.self::BILL_TEXT_MAX_AGE_DAYS.' days ago.';
        }
        // Went (or is going) out; before going live, logged counts the same way.
        $reached = [SmsMessage::QUEUED, SmsMessage::SENDING, SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::DELIVERED, ...(self::isLive() ? [] : [SmsMessage::LOGGED])];
        $texts = SmsMessage::query()->where('kind', 'bill_issued')->whereKeyNot($message->id);
        if ($corrected) {
            // A correction of a bill text the customer never got (only logged before going live) makes no sense
            // on its own: send the bill text itself instead (it shows the corrected figures).
            if (self::isLive() && ! (clone $texts)->where('subject', 'bill:'.$bill->id)->whereIn('status', $reached)->exists()) {
                return 'Not sent: the customer never received this bill\'s text. Send the bill text itself (Messages, Try again, or "Send logged bill texts" on Bill texts): it shows the corrected figures.';
            }
            // Replaced by a later correction that already went out (a "Try again" on an old one sent a duplicate).
            if ((clone $texts)->where('subject_type', 'bill_correction')->where('subject_id', $bill->id)->where('id', '>', $message->id)->whereIn('status', $reached)->exists()) {
                return 'Not sent: a later correction of this bill was already sent.';
            }
            // An earlier correction tried again after this one was made went out with today's figures too.
            if ($message->created_at !== null && (clone $texts)->where('subject_type', 'bill_correction')->where('subject_id', $bill->id)->where('id', '!=', $message->id)->whereIn('status', $reached)
                ->whereNotNull('sent_at')->where('sent_at', '>=', $message->created_at)->exists()) {
                return 'Not sent: another correction of this bill already went out with these figures.';
            }
            // The bill text itself went out after this correction was made: it already shows the corrected figures.
            if ($message->created_at !== null && (clone $texts)->where('subject', 'bill:'.$bill->id)->whereNotNull('sent_at')
                ->where('sent_at', '>=', $message->created_at)->exists()) {
                return 'Not sent: the bill text that went out already shows the corrected figures.';
            }
        } elseif ((clone $texts)->where('subject_type', 'bill_correction')->where('subject_id', $bill->id)
            // Only one that really went out: a correction still waiting in the queue alongside this bill text made
            // both skip each other, and the customer got nothing.
            ->whereIn('status', array_values(array_diff($reached, [SmsMessage::QUEUED])))->exists()) {
            return 'Not sent: a corrected text for this bill was already sent.';
        }

        return null;
    }

    /** A receipt for a payment since reversed, moved, or now on another account. */
    private function receiptOutOfDate(SmsMessage $message): ?string
    {
        $payment = $this->paymentOf($message);
        if ($payment === null || $payment->reversed_at !== null) {
            return $payment?->transferred_to_payment_id !== null
                ? 'Not sent: the payment was moved to another account.'
                : 'Not sent: the payment was reversed.';
        }
        if ($payment->customer_id !== $message->customer_id) {
            return 'Not sent: the payment is now on another account.';
        }

        return null;
    }

    /** A kind of text switched off in Settings since it was written. */
    private function kindSwitchedOff(SmsMessage $message, string $from): ?string
    {
        // A bill text edited by hand keeps its amounts as they were then: one edited before a payment or an
        // adjustment is only sent when an administrator sends that text on its own (not by a pause or "send all").
        // A kind of text switched off in Settings since it was written is not sent from a pause or a retry.
        // (Not for a text just queued or approved: new texts are gated when written, and approving one is the decision.)
        if (! in_array($from, [SmsMessage::HELD, SmsMessage::QUEUED], true) && ! in_array($message->kind, ['manual', 'self_service', 'system_alert', 'announcement'], true) && config('sms.send.'.$message->kind, true) === false) {
            return 'Not sent: this kind of text was switched off in Settings.';
        }

        return null;
    }

    /** An interruption notice once the interruption is over or long begun. */
    private function interruptionOver(SmsMessage $message, ?ServiceInterruption $interruption): ?string
    {
        // (Twelve hours from the later of its start and the text: one logged late, while the water is still off, goes.)
        if ($interruption !== null && ($interruption->ended_at !== null || ($interruption->starts_at->lt(now()->subHours(12)) && $message->created_at?->lt(now()->subHours(12))))) {
            return 'Not sent: the interruption is over, or began more than 12 hours ago.';
        }

        return null;
    }

    /** A payment plan or instalment text once the plan or instalment no longer stands (rebuilt otherwise). */
    private function planTextOutOfDate(SmsMessage $message, ?Customer $customer, string $from): ?string
    {
        // A plan text only while the plan stands, and an instalment reminder only for the instalment still due
        // (one cancelled, or paid while the text waited, was still announced or asked for).
        if ($message->kind === 'arrangement_agreed' && preg_match('/\Aplan:(\d+)\z/', (string) $message->subject, $m) === 1
            && PaymentArrangement::query()->whereKey((int) $m[1])->value('status') !== PaymentArrangement::ACTIVE) {
            return 'Not sent: the payment plan is no longer active.';
        }
        if ($message->kind === 'instalment_reminder' && preg_match('/\Ainstalment:(\d+)\z/', (string) $message->subject, $m) === 1) {
            $instalment = PaymentArrangementInstalment::query()->with('arrangement')->find((int) $m[1]);
            $plan = $instalment?->arrangement;
            if ($plan === null || $plan->status !== PaymentArrangement::ACTIVE
                || app(CollectionAgreementService::class)->progress($plan)['nextDue']?->id !== $instalment->id) {
                return 'Not sent: that instalment is paid, or the plan is no longer active.';
            }
            // Written again with today's figures when it waited (paused: it asked for an amount a credit had since cut).
            if ($from !== SmsMessage::QUEUED && $customer !== null && $message->edited_at === null) {
                $this->freshBodies[$message->id] = app(CustomerNotifications::class)->instalmentReminderBody($customer, $instalment);
            }
        }

        return null;
    }

    /** A "could not read your meter" text after the meter was read. */
    private function missedReadingOutOfDate(SmsMessage $message): ?string
    {
        // A "could not read your meter" text after the meter was read and billed after all.
        if ($message->kind === 'missed_reading' && preg_match('/\Amissed:(\d+):(\d{4}-\d{2})/', (string) $message->subject, $m) === 1
            && MeterReading::query()->where('meter_installation_id', (int) $m[1])->where('reading_purpose', 'BILLING')->whereDate('billing_period', $m[2].'-01')->where('is_estimated', false)->exists()) {
            return 'Not sent: the meter was read after all.';
        }

        return null;
    }

    public const LEAK_OVER = 'Not sent: the reading was corrected, and the use is no longer unusually high.';

    /** A possible-leak text once its bill is gone, corrected down, or followed by a later one. */
    private function leakOutOfDate(SmsMessage $message): ?string
    {
        if ($message->kind !== 'leak_alert' || preg_match('/\Aleak:bill:(\d+)\z/', (string) $message->subject, $m) !== 1) {
            return null;
        }
        $bill = Bill::query()->where('status', '!=', BillStatus::Void->value)->find((int) $m[1]);

        return match (true) {
            $bill === null => 'Not sent: the bill no longer exists.',
            Bill::query()->where('connection_id', $bill->connection_id)->where('billing_period', '>', $bill->billing_period)->where('status', '!=', BillStatus::Void->value)->exists() => 'Not sent: out of date, a later bill has been issued.',
            app(CustomerNotifications::class)->leakBody($bill) === null => self::LEAK_OVER,
            default => null,
        };
    }

    /** A text that waited longer than it stays news. */
    private function tooOld(SmsMessage $message, string $from, ?ServiceInterruption $interruption): ?string
    {
        // A text that waited (paused, or failed and sent again) is only worth sending while it is still news.
        $maxAgeHours = ['self_service' => str_starts_with((string) $message->subject, 'opt:') ? null : 1, 'interruption_notice' => $interruption !== null ? null : 12, 'supply_restored' => 12, 'interruption_called_off' => 72, 'missed_reading' => 72, 'announcement' => 72, 'manual' => 72, 'test' => 1][$message->kind] ?? null;
        if ($from !== SmsMessage::HELD && $maxAgeHours !== null && $message->created_at !== null && $message->created_at->lt(now()->subHours($maxAgeHours))) {
            return 'Not sent: out of date, it waited more than '.($maxAgeHours < 24 ? $maxAgeHours.' '.($maxAgeHours === 1 ? 'hour' : 'hours') : ($maxAgeHours / 24).' days').'.';
        }

        return null;
    }

    /** An edited bill text whose account has changed since the edit. */
    private function editedBeforeAccountChanged(SmsMessage $message, string $from): ?string
    {
        // Checked when a waiting text is released (in bulk, or from a pause or failure); not again by the send job
        // a moment later, which no longer knows the text was sent on its own on purpose.
        if ($from !== SmsMessage::QUEUED && ($from !== SmsMessage::HELD || ! $this->oneByOne) && $message->kind === 'bill_issued' && $message->edited_at !== null && $message->customer_id !== null
            && BillTextInbox::accountChangedSince((int) $message->customer_id, $message->edited_at)) {
            return 'Not sent: the account changed after the wording was edited. Edit it again, or send that text on its own.';
        }

        return null;
    }

    /** A receipt or collections text no longer true with today's figures (rebuilt with them otherwise). */
    private function collectionsTextOutOfDate(SmsMessage $message, ?Customer $customer, string $from): ?string
    {
        // A paused receipt or reminder is only worth sending soon after it was written.
        // (Not the age rule for a failed collections text sent again: the still-due checks below decide, and it is
        // rebuilt and re-dated. Refused as "out of date", it turned SKIPPED and the field countdown was lost.)
        // (Nor for one that may already have reached the customer, sent again on purpose: its countdown stands from
        // the first send, and skipped as out of date it stopped counting at all.)
        // ("May have reached" is a send the gateway took, sent_at set: a failed send has none. And only while the
        // warning still stands: a month-old one parked by a long pause went out beside the new one.)
        $failedCollections = in_array($message->kind, ['overdue_reminder', 'disconnection_warning', 'instalment_reminder'], true)
            && ($from === SmsMessage::FAILED || (in_array($from, [SmsMessage::QUEUED, SmsMessage::PAUSED], true) && $message->sent_at !== null
                && $message->created_at !== null && $message->created_at->greaterThanOrEqualTo(CollectionsWorklist::standingSince())));
        if ($from !== SmsMessage::HELD && in_array($message->kind, ['payment_received', 'overdue_reminder', 'disconnection_warning', 'instalment_reminder', 'arrangement_agreed'], true)) {
            if (! $failedCollections && $message->created_at !== null && $message->created_at->lt(now()->subDays(2))) {
                return 'Not sent: out of date, it waited more than 2 days.';
            }
            if ($customer !== null && in_array($message->kind, ['overdue_reminder', 'disconnection_warning', 'instalment_reminder'], true)
                && Decimal::compare(app(AccountService::class)->accountBalance($customer), '0') <= 0) {
                return 'Not sent: the customer no longer owes anything.';
            }
            // Still true now, with today's figures: a customer who paid the overdue part, or agreed a plan, while
            // the text waited was still warned "to avoid disconnection" with the old amount.
            // Another warning already on its way or out within the re-warn period (two waited paused while the debt's
            // date moved, and both went out).
            if ($customer !== null && $message->kind === 'disconnection_warning' && SmsMessage::query()->where('customer_id', $customer->id)->whereNull('copy_of_id')->where('kind', 'disconnection_warning')
                ->where('id', '!=', $message->id)->where(fn ($q) => $q->whereIn('status', [SmsMessage::SENDING, SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::DELIVERED])
                    // (an earlier one queued: of two waiting, the first goes)
                ->orWhere(fn ($q) => $q->where('status', SmsMessage::QUEUED)->where('id', '<', $message->id)))
                ->where('created_at', '>=', CollectionsWorklist::standingSince())
                // ... about this debt (one about an earlier debt, paid since, held this one back for weeks)
                // ... and since collections last resumed (a plan ended, a hold ended): that customer is warned again.
                ->when(($resumed = DB::table('customers')->where('customers.id', $customer->id)->selectRaw(CollectionsWorklist::RESUMED_SQL.' AS r', CollectionsWorklist::resumedBindings())->value('r')) !== null,
                    fn ($q) => $q->where('created_at', '>=', $resumed))
                ->when(($dueNow = app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->where('customers.id', $customer->id)->first()) !== null,
                    fn ($q) => $q->where('created_at', '>=', CollectionsWorklist::warnableFrom((string) $dueNow->since)))
                ->exists()) {
                return 'Not sent: the customer was already warned recently.';
            }
            if ($customer !== null && $message->kind === 'disconnection_warning') {
                $due = app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->where('customers.id', $customer->id)->first();
                if ($due === null) {
                    return 'Not sent: the customer is no longer due for disconnection (paid, on a plan or on hold).';
                }
                $this->freshBodies[$message->id] = app(CustomerNotifications::class)->warningBody($customer, (string) $due->overdue, CarbonImmutable::parse($due->since)->format('j M Y'));
            }
            // A reminder waiting while the customer became due for disconnection: the warning says it (a reminder
            // and a warning for different amounts went out together after a paused weekend).
            // (Only while still due for disconnection: one who paid the warned amount was never reminded again.)
            if ($customer !== null && $message->kind === 'overdue_reminder' && (SmsMessage::query()->where('customer_id', $customer->id)->whereNull('copy_of_id')->where('kind', 'disconnection_warning')
                ->whereIn('status', [SmsMessage::QUEUED, SmsMessage::SENDING, SmsMessage::PAUSED, SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::DELIVERED])
                ->where('created_at', '>=', now()->subDays((int) config('billing.collections.rewarn_after_days', 30)))->exists())
                && app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->where('customers.id', $customer->id)->exists()) {
                return 'Not sent: the customer has a disconnection warning, which says what is owed.';
            }
            if ($customer !== null && $message->kind === 'overdue_reminder') {
                $bill = preg_match('/\Abill:(\d+)\z/', (string) $message->subject, $match) === 1 ? Bill::query()->find((int) $match[1]) : null;
                $owed = $bill === null ? '0.00' : Decimal::subtract((string) $bill->total_charges, (string) $bill->paymentAllocations()->sum('amount'));
                $water = app(AccountService::class)->overdueWaterArrears($customer);
                $owed = Decimal::compare($owed, $water) > 0 ? $water : $owed;
                if ($bill === null || ! in_array($bill->status, Bill::OPEN_STATUSES, true)
                    || Decimal::compare($owed, (string) config('billing.collections.reminder_min_amount', '100.00')) < 0
                    || app(CollectionsWorklist::class)->protectedCustomers()->contains('id', $customer->id)) {
                    return 'Not sent: the bill is paid, or the customer is on a plan or hold.';
                }
                $this->freshBodies[$message->id] = app(CustomerNotifications::class)->reminderBody($bill, $owed);
            }
        }

        return null;
    }

    private function paymentOf(SmsMessage $message): ?Payment
    {
        return $message->kind === 'payment_received' && preg_match('/\Apayment:(\d+)\z/', (string) $message->subject, $match) === 1
            ? Payment::query()->find((int) $match[1]) : null;
    }

    /** Whether the last refreshHeldBillText dropped an edit the account had moved on from (say so on screen). */
    public bool $editReset = false;

    /**
     * A held bill text not edited yet, rebuilt with today's figures and stored, as it would be when sent: an edit starts
     * from it (started from the figures of the day the bill was issued, a customer who had paid in full was told to
     * pay the whole bill, and the "account changed since the edit" check could not see it). Returns the body.
     */
    public function refreshHeldBillText(SmsMessage $message): string
    {
        $this->editReset = false;
        // Edited before the account changed: reopened with today's figures (the old ones were what went out, from
        // either screen: re-edited on the billing run after a payment, a customer who had paid was told to pay).
        if ($message->edited_at !== null && $message->customer_id !== null && BillTextInbox::accountChangedSince((int) $message->customer_id, $message->edited_at)) {
            $this->editReset = SmsMessage::query()->whereKey($message->id)->where('body', (string) $message->body)->update(['edited_at' => null]) === 1;
            $message->refresh();
        }
        if ($message->edited_at !== null || ($bill = $this->billOf($message)) === null) {
            return (string) $message->body;
        }
        $notifications = app(CustomerNotifications::class);
        $fresh = self::plain(str_contains((string) $message->subject, ':corrected:') ? $notifications->correctedBillBody($bill) : $notifications->billBody($bill));
        if ($fresh !== $message->body) {
            SmsMessage::query()->whereKey($message->id)->whereNull('edited_at')->where('body', (string) $message->body)->update(['body' => $fresh, 'updated_at' => now()]);
        }

        return (string) SmsMessage::query()->whereKey($message->id)->value('body');
    }

    private function campaignOf(SmsMessage $message): ?SmsCampaign
    {
        return $message->kind === 'announcement' && preg_match('/\Acampaign:(\d+):\d+\z/', (string) $message->subject, $match) === 1
            ? SmsCampaign::query()->find((int) $match[1]) : null;
    }

    private function billOf(SmsMessage $message): ?Bill
    {
        return $message->kind === 'bill_issued' && preg_match('/\Abill:(\d+)(?::corrected:\d+)?\z/', (string) $message->subject, $match) === 1
            ? Bill::query()->find((int) $match[1]) : null;
    }
}
