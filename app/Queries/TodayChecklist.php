<?php

namespace App\Queries;

use App\Models\Customer;
use App\Models\MissedReading;
use App\Models\MpesaTransaction;
use App\Models\OfflineReading;
use App\Models\PaymentArrangement;
use App\Models\ReconnectionRequest;
use App\Models\ServiceInterruption;
use App\Models\SmsMessage;
use App\Models\WorkOrder;
use App\Services\AccountService;
use App\Services\BillReviewService;
use App\Services\ReconnectionService;
use App\Services\RecurringJobService;
use App\Sms\SmsGateway;
use App\Support\BackupStatus;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\PaymentInstructions;
use App\Support\ReadingRound;
use App\Support\SystemHealth;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything waiting on the administrator, most urgent first, each with a count and where to act.
 * One admin runs the business: this list replaces visiting every menu to look for work.
 */
final class TodayChecklist
{
    /** @var list<int>|null disconnected customers with no water bills owed, once worked out */
    private ?array $paidUpCustomerIds = null;

    public function __construct(private BillingRun $billingRun, private CollectionsWorklist $collections, private AccountService $accounts) {}

    /** How many records each alert lists on the dashboard, most urgent first. */
    public const ROWS = 10;

    /**
     * Items the overview leaves out (administrators, 19 Nov 2026: a shorter list of the day's business): the
     * website's own health, backups, SMS account notices and cash not yet banked. They stay on their own pages
     * (System health, Backups, Messages, Cash-up), and the menu counts the system and backup ones.
     */
    public const NOT_ON_OVERVIEW = ['backup', 'restore-check', 'cash', 'sms-credit', 'sms-unconfirmed'];

    /**
     * How the overview says an item beside its count ("9 | Customers over 30 days late | Review"): for one, for
     * several, and the word on the link. Outages and missing business details have no count, and name themselves.
     */
    private const SHORT = [
        'jobs' => ['Urgent or late job', 'Urgent or late jobs', 'Open'],
        'opening-balances' => ['Opening balance to confirm', 'Opening balances to confirm', 'Confirm'],
        'meters-to-add' => ['Customer with no meter', 'Customers with no meter', 'Add'],
        'tariff' => ['Connection with no tariff', 'Connections with no tariff', 'Set'],
        'sms-failed' => ['Text not delivered', 'Texts not delivered', 'See who'],
        'sms-paused' => ['Text paused', 'Texts paused', 'Open'],
        'offline-readings' => ['Reading from a phone to check', 'Readings from phones to check', 'Check'],
        'unusual-bills' => ['Bill that looks unusual', 'Bills that look unusual', 'Check'],
        'mpesa' => ['M-Pesa payment to match', 'M-Pesa payments to match', 'Match'],
        'mpesa-matched' => ['M-Pesa payment to record', 'M-Pesa payments to record', 'Record'],
        'held' => ['Bill text to approve', 'Bill texts to approve', 'Approve'],
        'leaks' => ['Possible leak', 'Possible leaks', 'Check'],
        'reconnect' => ['Customer to reconnect', 'Customers to reconnect', 'Open'],
        'reconnect-paid' => ['Reconnection to approve', 'Reconnections to approve', 'Approve'],
        'approved' => ['Reconnection to finish', 'Reconnections to finish', 'Open'],
        'disconnect' => ['Customer over :days days late', 'Customers over :days days late', 'Review'],
        'plans' => ['Broken payment plan', 'Broken payment plans', 'Open'],
        'readings' => ['Meter still to read', 'Meters still to read', 'Read'],
        'close' => ['Month to close', 'Months to close', 'Close'],
        'bad-phones' => ['Phone number not working', 'Phone numbers not working', 'Fix'],
        'repeat-faults' => ['Connection with repeat faults', 'Connections with repeat faults', 'See'],
    ];

    /**
     * The overview's list: the day's business, without the items in NOT_ON_OVERVIEW or the website's health.
     *
     * @return list<array{key: string, tone: string, icon: string, text: string, action: string, url: string, count: int|null, short: string, verb: string, rows: list<array{label: string, detail: string, url: string, dismiss?: string}>}>
     */
    public function forOverview(?int $missingReadings = null): array
    {
        return array_values(array_filter($this->items($missingReadings, overview: true),
            fn (array $item): bool => ! in_array($item['key'], self::NOT_ON_OVERVIEW, true) && ! str_starts_with($item['key'], 'system-')));
    }

    /**
     * @param  int|null  $missingReadings  this month's unread meters, when the caller already has the billing-run summary
     * @param  bool  $overview  for the overview, which leaves out NOT_ON_OVERVIEW: the SMS credit (a call to Africa's
     *                          Talking, over a second) and the cash sums are then not worked out at all
     * @return list<array{key: string, tone: string, icon: string, text: string, action: string, url: string, count: int|null, short: string, verb: string, rows: list<array{label: string, detail: string, url: string, dismiss?: string}>}>
     */
    public function items(?int $missingReadings = null, bool $overview = false): array
    {
        $today = BusinessDate::today();
        $month = $today->startOfMonth();
        $items = [];
        $add = function (string $key, bool $when, string $tone, string $icon, string $text, string $action, string $url, ?callable $rows = null, ?int $count = null, ?string $short = null) use (&$items, $overview): void {
            if ($when) {
                [$one, $many, $verb] = self::SHORT[$key] ?? [$text, $text, $action];
                $items[] = compact('key', 'tone', 'icon', 'text', 'action', 'url', 'count') + [
                    'short' => $short ?? str_replace(':days', (string) (int) config('billing.collections.disconnect_after_days', 30), $count === 1 ? $one : $many),
                    'verb' => $verb,
                    // The overview's lines open the page itself; only failed texts are dealt with there (Dismiss).
                    'rows' => $rows && (! $overview || $key === 'sms-failed') ? array_values($rows()) : [],
                ];
            }
        };
        $money = fn ($amount) => 'KES '.Decimal::format((string) $amount);

        $tz = BusinessDate::timezone();
        foreach (ServiceInterruption::query()->unresolved()->where('starts_at', '<=', BusinessDate::instant(now()->addDays(2)))->orderBy('starts_at')->get() as $interruption) {
            $started = $interruption->hasStarted();
            $add('outage-'.$interruption->id, true, $started ? 'red' : 'amber', 'bolt-slash',
                ($started ? 'No water in ' : 'Planned interruption for ').$interruption->zonesLabel().' from '.$interruption->starts_at->timezone($tz)->format('j M g:ia').': '.$interruption->cause.'.',
                $started ? 'Mark restored' : 'View', route('admin.interruptions.index'), short: ($started ? 'No water in ' : 'Planned: no water in ').$interruption->zonesLabel());
        }

        $urgentJobs = WorkOrder::query()->open()->where(fn ($q) => $q->where('priority', 'URGENT')->orWhere('due_on', '<', $today->toDateString()))->count();
        $add('jobs', $urgentJobs > 0, 'red', 'wrench', $urgentJobs.' urgent or late '.($urgentJobs > 1 ? 'jobs' : 'job').'.', 'Work through them', route('admin.jobs.index', ['show' => 'urgent', 'start' => 1]),
            fn () => WorkOrder::query()->open()->with('customer:id,name')->where(fn ($q) => $q->where('priority', 'URGENT')->orWhere('due_on', '<', $today->toDateString()))
                ->orderByRaw("CASE priority WHEN 'URGENT' THEN 0 ELSE 1 END")->orderByRaw('due_on NULLS LAST')->limit(self::ROWS)->get()
                ->map(fn (WorkOrder $job) => ['label' => $job->title, 'detail' => trim($job->number().' · '.($job->customer->name ?? $job->zone ?? '').($job->due_on ? ' · by '.$job->due_on->format('j M') : '')), 'url' => route('admin.jobs.index', ['show' => 'urgent', 'job' => $job->id])])->all(), count: $urgentJobs);

        // Texts tell customers how to pay and whom to call: with these unset they read "please pay via M-Pesa  to
        // avoid disconnection" (Settings, Business details).
        $missing = array_keys(array_filter(['the M-Pesa Paybill' => PaymentInstructions::paybill(), 'the business phone' => config('billing.business.phone')], fn ($value) => blank($value)));
        $add('business-details', $missing !== [], 'red', 'exclamation-triangle', 'Bills and texts are missing '.implode(' and ', $missing).'. Customers would not know how to pay or whom to call.', 'Settings', route('admin.settings.index'), short: 'Bills and texts are missing '.implode(' and ', $missing));

        // Imported customers whose opening balance the go-live checklist never confirmed: the app has none, so their
        // balances are wrong (24 Dec 2026: nine for four days, seen only on Data health). Texts about money wait.
        $unconfirmed = UnconfirmedOpeningBalances::query()->count();
        $add('opening-balances', $unconfirmed > 0, 'red', 'exclamation-triangle',
            $unconfirmed.' imported '.($unconfirmed === 1 ? 'customer\'s opening balance is' : 'customers\' opening balances are').' not confirmed, so '
            .($unconfirmed === 1 ? 'its balance is' : 'their balances are').' wrong. Bills, reminders and receipts do not quote a balance to them until it is.',
            'Go-live checklist', route('admin.customers.cutover'),
            fn () => UnconfirmedOpeningBalances::query()->orderBy('name')->limit(self::ROWS)->get(['id', 'name', 'customer_number'])
                ->map(fn (Customer $c) => ['label' => $c->name, 'detail' => 'Customer '.$c->customer_number, 'url' => route('admin.billing.accounts.show', ['customer' => $c->id])])->all(), count: $unconfirmed);

        // Imported customers the import left without a meter (none in the Sheet, "00", or one meter on two rows):
        // nobody reads or bills them until it is added (24 Dec 2026: five, found only by comparing with the Sheet).
        $meterless = array_filter(app(CutoverChecklist::class)->withoutMeter(), fn (array $info): bool => $info['active']);
        $add('meters-to-add', $meterless !== [], 'amber', 'wrench',
            count($meterless).' imported '.(count($meterless) === 1 ? 'customer has' : 'customers have').' no meter yet, so '
            .(count($meterless) === 1 ? 'it is' : 'they are').' not read or billed. Add each on the go-live checklist.',
            'Add meters', route('admin.customers.cutover', ['show' => 'attention']),
            fn () => Customer::query()->whereKey(array_keys($meterless))->orderBy('name')->limit(self::ROWS)->get(['id', 'name', 'customer_number'])
                ->map(fn (Customer $c) => ['label' => $c->name, 'detail' => 'Customer '.$c->customer_number, 'url' => route('admin.billing.accounts.show', ['customer' => $c->id])])->all(), count: count($meterless));

        // Connections with no tariff for this month: every reading for them is refused, and before this the gap
        // showed only on Tariffs and the Billing run (19 Nov 2026: a database left with no tariff at all).
        $gaps = app(TariffCoverage::class)->gaps($month);
        $uncovered = (int) $gaps->sum('connections');
        $add('tariff', $uncovered > 0, 'red', 'exclamation-triangle',
            'No '.$gaps->pluck('label')->map(fn (string $label) => mb_strtolower($label))->implode(' or ').' tariff for '.$month->format('F').': readings for '.$uncovered.' '.($uncovered === 1 ? 'connection' : 'connections').' cannot be billed.',
            'Set the tariff', route('admin.billing.tariffs'), count: $uncovered);

        // Backups: reported by the backup tool on the server (config/backup.php).
        $backup = BackupStatus::backupProblem();
        $add('backup', $backup !== null, 'red', 'circle-stack', (string) $backup, 'Backups', route('admin.backups.index'));
        $restoreCheck = BackupStatus::restoreCheckProblem();
        $add('restore-check', $restoreCheck !== null, 'amber', 'circle-stack', (string) $restoreCheck, 'Backups', route('admin.backups.index'));

        // The website itself: server errors, failed background tasks, a stopped queue worker or scheduler.
        // (Its backup problems are listed above, with their own page.)
        foreach (array_diff_key(SystemHealth::problems(), ['backup' => 1, 'restore-check' => 1]) as $key => $problem) {
            $add('system-'.$key, true, in_array($key, ['queue', 'scheduler'], true) ? 'red' : 'amber', 'exclamation-triangle', $problem, 'System health', route('admin.system.index'));
        }

        // Texts: credit running out, and texts that did not reach the customer this week.
        $credit = $overview ? null : self::smsCredit();
        $add('sms-credit', $credit !== null && Decimal::compare($credit, (string) config('sms.low_balance', '500')) < 0, 'red', 'exclamation-triangle',
            'SMS credit is low: KES '.Decimal::format((string) $credit).' left. Top up Africa\'s Talking before texts stop.', 'Messages', route('admin.messages.index'));
        // (Not one an administrator dismissed, unless it was tried again since and failed again: a new problem.)
        $undelivered = fn () => SmsMessage::query()->where('status', SmsMessage::FAILED)->where('updated_at', '>=', now()->subDays(7))
            ->where(fn ($q) => $q->whereNull('overview_dismissed_at')->orWhereColumn('overview_dismissed_at', '<', 'updated_at'));
        $failed = $undelivered()->count();
        $add('sms-failed', $failed > 0, 'amber', 'chat-bubble-left-right', $failed.' '.($failed > 1 ? 'texts' : 'text').' did not reach the customer this week.', 'See which', route('admin.messages.index', ['status' => 'FAILED']),
            fn () => $undelivered()->with('customer:id,name')->latest('updated_at')->limit(self::ROWS)->get()
                ->map(fn (SmsMessage $m) => ['label' => $m->customer->name ?? (string) $m->phone, 'detail' => trim((SmsMessage::KINDS[$m->kind] ?? str_replace('_', ' ', $m->kind)).' · '.$m->error), 'url' => $m->customer_id ? route('admin.billing.accounts.show', ['customer' => $m->customer_id, 'tab' => 'messages']) : route('admin.messages.index', ['status' => 'FAILED']), 'dismiss' => route('admin.messages.dismiss', $m)])->all(), count: $failed);

        $unconfirmed = SmsMessage::query()->where(fn ($q) => $q->where('status', SmsMessage::UNCONFIRMED)
            ->orWhere(fn ($q) => $q->where('status', SmsMessage::SENDING)->where('updated_at', '<', now()->subMinutes(SmsMessage::STALE_SENDING_MINUTES))))
            ->where('updated_at', '>=', now()->subDays(7))->count();
        $add('sms-unconfirmed', $unconfirmed > 0, 'amber', 'question-mark-circle', $unconfirmed.' '.($unconfirmed > 1 ? 'texts' : 'text').' may or may not have gone out. Check Africa\'s Talking before sending again.', 'See which', route('admin.messages.index', ['status' => SmsMessage::UNCONFIRMED]));

        $paused = SmsMessage::query()->where('status', SmsMessage::PAUSED)->count();
        $add('sms-paused', $paused > 0, 'amber', 'pause-circle', $paused.' '.($paused > 1 ? 'texts are' : 'text is').' paused and not yet sent.', 'Messages', route('admin.messages.index', ['status' => SmsMessage::PAUSED]), count: $paused);

        // Readings sent from phones after a walk with no signal, which could not be saved as they stood.
        $heldReadings = OfflineReading::query()->where('status', OfflineReading::HELD)->count();
        $add('offline-readings', $heldReadings > 0, 'amber', 'device-phone-mobile', $heldReadings.' '.($heldReadings > 1 ? 'readings' : 'reading').' sent from a phone '.($heldReadings > 1 ? 'wait' : 'waits').' for a check before '.($heldReadings > 1 ? 'they are' : 'it is').' billed.', 'Check them', route('admin.readings.offline'),
            fn () => OfflineReading::query()->with(['connection:id,connection_number,customer_id', 'connection.customer:id,name'])->where('status', OfflineReading::HELD)->orderBy('read_at')->limit(self::ROWS)->get()
                ->map(fn (OfflineReading $r) => ['label' => $r->connection->customer->name ?? $r->connection->connection_number, 'detail' => $r->connection->connection_number.' · '.Str::limit((string) $r->held_reason, 90), 'url' => route('admin.readings.offline')])->all(), count: $heldReadings);

        // Bills the nightly review would check first, while their texts still wait: once sent, there is nothing to hold.
        $reviews = app(BillReviewService::class);
        $unusual = $reviews->installed() ? collect($reviews->openMonths())->mapWithKeys(fn (CarbonImmutable $m) => [$m->format('Y-m') => $reviews->findings($m)->where('text_held', true)->count()])->filter() : collect();
        $add('unusual-bills', $unusual->isNotEmpty(), 'amber', 'magnifying-glass', $unusual->sum().' '.($unusual->sum() > 1 ? 'bills look' : 'bill looks').' unusual. Check the readings before the texts go out.', 'Check them',
            route('admin.billing.run', ['month' => $unusual->keys()->first()]).'#bills-to-check', count: (int) $unusual->sum());

        $mpesa = MpesaTransaction::query()->where('status', MpesaTransaction::NEEDS_REVIEW)->count();
        $add('mpesa', $mpesa > 0, 'amber', 'device-phone-mobile', $mpesa.' M-Pesa '.($mpesa > 1 ? 'payments' : 'payment').' could not be matched to a customer.', 'Work through them', route('admin.payments.mpesa', ['start' => 1]).'#queue-heading',
            fn () => MpesaTransaction::query()->where('status', MpesaTransaction::NEEDS_REVIEW)->orderByDesc('amount')->limit(self::ROWS)->get()
                ->map(fn (MpesaTransaction $t) => ['label' => $money($t->amount).' · '.$t->trans_id, 'detail' => trim(($t->payer ?? '').($t->account_reference ? ' · typed "'.$t->account_reference.'"' : '')), 'url' => route('admin.payments.mpesa', ['start' => 1]).'#queue-heading'])->all(), count: $mpesa);

        // Statement payments matched to a customer but not recorded yet: the customer still looks unpaid (and
        // can be warned) until someone presses Record.
        $matched = MpesaTransaction::query()->where('status', MpesaTransaction::MATCHED)->count();
        $add('mpesa-matched', $matched > 0, 'amber', 'banknotes', $matched.' M-Pesa '.($matched > 1 ? 'payments are' : 'payment is').' matched to a customer but not recorded yet.', 'Record them', route('admin.payments.mpesa').'#queue-heading', count: $matched);

        // Only texts that would still be sent: one for a bill past its due date is skipped when released.
        $held = SmsMessage::query()->where('status', SmsMessage::HELD)->where(fn ($q) => $q->where('subject_type', 'bill_correction')
            ->orWhere(fn ($q) => $q->where('subject_type', 'bill')->whereIn('subject_id', DB::table('bills')->where('due_date', '>=', $today->toDateString())->select('id'))))->count();
        $add('held', $held > 0, 'amber', 'chat-bubble-left-right', $held.' bill '.($held > 1 ? 'texts are' : 'text is').' waiting for you to approve. Check the readings, then send.', 'Approve texts', route('admin.messages.bills'), count: $held);

        // Use far above the meter's usual: the administrator hears of it first, and decides whether the customer is texted.
        $leaks = PossibleLeaks::waiting()->count();
        $add('leaks', $leaks > 0, 'amber', 'exclamation-triangle', $leaks.' '.($leaks > 1 ? 'customers' : 'customer').' may have a leak: far more water than usual. Check, then decide whether to text them.', 'See them', route('admin.messages.leaks'), count: $leaks);

        $ready = $this->readyToReconnect()->count();
        $add('reconnect', $ready > 0, 'green', 'arrow-path', $ready.' disconnected '.($ready > 1 ? 'customers have' : 'customer has').' paid up and can be reconnected.', 'Work through the list', route('admin.reconnections.index', ['show' => 'ready', 'start' => 1]),
            fn () => $this->readyToReconnect()->orderBy('customers.name')->limit(self::ROWS)->get()
                ->map(fn ($row) => ['label' => $row->name, 'detail' => $row->customer_number.' · '.$row->connection_number, 'url' => route('admin.reconnections.index', ['show' => 'ready', 'connection' => $row->id])])->all(), count: $ready);

        // Requests the customer has paid in full since asking: nothing tells anyone otherwise, and the water stays off.
        $reconnections = app(ReconnectionService::class);
        $paidUp = ReconnectionRequest::query()->with(['connection:id,connection_number', 'customer:id,name,customer_number'])->where('status', 'PENDING')->get()
            ->filter(fn ($request) => $request->customer !== null && $reconnections->feeOutstanding($request) === '0.00'
                && $this->accounts->overdueWaterArrears($request->customer) === '0.00');
        $add('reconnect-paid', $paidUp->isNotEmpty(), 'green', 'arrow-path', $paidUp->count().' reconnection '.($paidUp->count() > 1 ? 'requests are' : 'request is').' paid in full: approve '.($paidUp->count() > 1 ? 'them' : 'it').' so the water can go back on.', 'Approve', route('admin.reconnections.index', ['show' => 'started', 'start' => 1]),
            fn () => $paidUp->take(self::ROWS)->map(fn ($request) => ['label' => $request->customer->name, 'detail' => $request->customer->customer_number.' · '.$request->connection?->connection_number, 'url' => route('admin.reconnections.index', ['connection' => $request->connection_id])])->all(), count: $paidUp->count());

        $approved = DB::table('reconnection_requests')->where('status', 'APPROVED')->count();
        $add('approved', $approved > 0, 'blue', 'arrow-path', $approved.' approved '.($approved > 1 ? 'reconnections' : 'reconnection').' to record once the water is on.', 'Work through the jobs', route('admin.jobs.index', ['type' => 'RECONNECTION', 'start' => 1]),
            fn () => DB::table('reconnection_requests as r')->join('connections as c', 'c.id', '=', 'r.connection_id')->join('customers as cu', 'cu.id', '=', 'c.customer_id')
                ->where('r.status', 'APPROVED')->orderBy('r.updated_at')->limit(self::ROWS)->get(['c.id', 'c.connection_number', 'cu.name', 'cu.customer_number', 'r.updated_at'])
                ->map(fn ($row) => ['label' => $row->name, 'detail' => $row->customer_number.' · '.$row->connection_number.' · approved '.CarbonImmutable::parse($row->updated_at)->format('j M'), 'url' => route('admin.reconnections.index', ['connection' => $row->id])])->all(), count: $approved);

        [$notSent, $unsentRows] = $this->collections->unsentWithCount(self::ROWS);
        $add('disconnect', $notSent > 0, 'red', 'no-symbol', $notSent.' '.($notSent > 1 ? 'customers meet' : 'customer meets').' the disconnection rule and '.($notSent > 1 ? 'are' : 'is').' not on the field list yet. Most overdue first:', 'Work through the list', route('admin.disconnections.index', ['due' => 'unsent', 'start' => 1]),
            fn () => $unsentRows
                ->map(fn ($row) => ['label' => $row->name, 'detail' => $row->customer_number.' · '.$money($row->overdue).' overdue since '.CarbonImmutable::parse($row->since)->format('j M Y'), 'url' => $row->connection_id ? route('admin.disconnections.index', ['due' => 'unsent', 'connection' => $row->connection_id]) : route('admin.billing.accounts.show', $row->id)])->all(), count: $notSent);

        $broken = PaymentArrangement::query()->where('status', PaymentArrangement::BROKEN)->where('ended_at', '>=', now()->subDays(7))->count();
        $add('plans', $broken > 0, 'amber', 'calendar', $broken.' payment '.($broken > 1 ? 'plans' : 'plan').' broke this week: call the '.($broken > 1 ? 'customers' : 'customer').'.', 'Go through them', route('admin.customers.index', ['flag' => 'broken_plan']),
            fn () => PaymentArrangement::query()->with('customer:id,name,customer_number,phone')->where('status', PaymentArrangement::BROKEN)->where('ended_at', '>=', now()->subDays(7))
                ->orderByDesc('total_amount')->limit(self::ROWS)->get()
                ->map(fn (PaymentArrangement $plan) => ['label' => $plan->customer->name, 'detail' => trim($plan->customer->customer_number.' · '.($plan->customer->phone ?? '').' · '.$plan->end_reason), 'url' => route('admin.billing.accounts.show', ['customer' => $plan->customer_id, 'list' => ['flag' => 'broken_plan']])])->all(), count: $broken);

        // End of the round (the month being read): read or estimate the rest before closing.
        $readingMonth = ReadingRound::openMonth();
        $missing = $readingMonth->equalTo($month) && $missingReadings !== null ? $missingReadings : $this->billingRun->summary($readingMonth, includeDisconnected: false)['missing_readings'];
        $daysLeft = (int) $today->diffInDays(ReadingRound::doneFrom($readingMonth)->startOfDay());
        $add('readings', $missing > 0 && $daysLeft <= 5, 'amber', 'clipboard-document-check', $missing.' '.($missing > 1 ? 'meters' : 'meter').' still unread for '.$readingMonth->format('F').', with '.$daysLeft.' '.($daysLeft === 1 ? 'day' : 'days').' left in the round. Read or estimate them.', 'Start reading', route('readings.record', ['start' => 1]),
            fn () => $this->billingRun->firstMissingReadings($readingMonth, self::ROWS)
                ->map(fn ($row) => ['label' => $row->customer_name, 'detail' => $row->connection_number.($row->zone ? ' · '.$row->zone : '').($row->missed_reason ? ' · not read: '.MissedReading::label($row->missed_reason) : ''), 'url' => route('readings.record', ['connection' => $row->id])])->all(), count: $missing);

        // Every billed month whose reading round is over and that is still open: the same list Billing run shows
        // (BillingRun::readyToClose), oldest first. Only the month before the one being read used to be named,
        // so older months left open were missing here while Billing run listed them. A round still running is
        // not asked for (the calendar month before used to be, on the 3rd, while the agent was still reading it).
        $waiting = collect($this->billingRun->readyToClose());
        $oldest = $waiting->first();
        $add('close', $waiting->isNotEmpty(), 'blue', 'lock-closed',
            $waiting->count() === 1
                ? $oldest->format('F').' is billed but not closed. Close it so its bills cannot change.'
                : $waiting->count().' months are billed but not closed: '.$waiting->map(fn (CarbonImmutable $m) => $m->format($waiting->first()->year === $waiting->last()->year ? 'F' : 'F Y'))->join(', ', ' and ').'. Close each so its bills cannot change.',
            // Opens the oldest: Billing run then lists the others, each with a button to open it.
            'Billing run', route('admin.billing.run', ['month' => $oldest?->format('Y-m')]), count: $waiting->count());

        $cash = $overview ? '0' : Decimal::subtract(Decimal::subtract(
            (string) DB::table('payments')->whereNull('reversed_at')->where('method', 'CASH')->sum('amount'),
            (string) DB::table('cash_deposits')->sum('amount'),
        ), (string) DB::table('account_adjustments')->where('category', 'REFUND')->where('refund_method', 'CASH')->sum('amount'));
        $add('cash', ! $overview && Decimal::compare($cash, '5000') >= 0, 'blue', 'banknotes', 'KES '.Decimal::format($cash).' cash received is not recorded as banked.', 'Cash-up', route('admin.reports.finance', ['tab' => 'cashup']));

        // Numbers that do not work: reminders, warnings and receipts cannot reach these customers until corrected.
        $badPhones = DB::table('customers')->where('status', 'ACTIVE')->whereIn('id', CustomerDirectory::failedPhones())->count();
        $add('bad-phones', $badPhones > 0, 'amber', 'phone-x-mark', $badPhones.' '.($badPhones > 1 ? 'customers\' phone numbers do' : 'customer\'s phone number does').' not work: texts cannot reach them. Correct the numbers.',
            'Go through them', route('admin.customers.index', ['flag' => 'no_phone']), count: $badPhones);

        // The same trouble at one connection again and again: find the cause instead of sending another patch.
        $repeated = app(RecurringJobService::class)->repeatedFaults();
        $add('repeat-faults', $repeated->isNotEmpty(), 'amber', 'wrench-screwdriver', $repeated->count().' '.($repeated->count() > 1 ? 'connections have' : 'connection has').' had 3 or more fault jobs in 90 days: look for the cause.',
            'See them', route('admin.jobs.index', ['show' => 'closed']),
            fn () => $repeated->take(self::ROWS)->map(fn ($row) => ['label' => $row->name, 'detail' => $row->connection_number.' · '.$row->faults.' fault jobs in 90 days',
                'url' => route('admin.billing.accounts.show', ['customer' => $row->customer_id, 'tab' => 'connections'])])->all(), count: $repeated->count());

        $order = ['red' => 0, 'amber' => 1, 'green' => 2, 'blue' => 3];
        usort($items, fn ($a, $b) => $order[$a['tone']] <=> $order[$b['tone']]);

        return $items;
    }

    /**
     * The SMS credit, asked of Africa's Talking at most every 30 minutes. No answer (no provider, a refused key,
     * Africa's Talking not reached) is kept for 5 minutes: Cache::remember keeps no null, so a failing check was
     * asked again, and waited for, on every page that showed the list.
     */
    private static function smsCredit(): ?string
    {
        $cached = Cache::get('sms-credit:v2');
        if (is_array($cached)) {
            return $cached['balance'];
        }
        $balance = app(SmsGateway::class)->balance();
        Cache::put('sms-credit:v2', ['balance' => $balance], $balance === null ? 300 : 1800);

        return $balance;
    }

    /**
     * Disconnected connections whose customer now owes no water arrears and has no reconnection under way.
     */
    public function readyToReconnect(): Builder
    {
        // Paid up = no water bills owed, as on Reconnections ("Paid up, ready"): new-service and
        // reconnection fees are not water debt and do not stop a reconnection being started.
        // Worked out once per checklist: the dashboard counts and lists these from the same instance.
        $paidUp = $this->paidUpCustomerIds ??= array_values($this->accounts->overdueWaterArrearsFor(
            DB::table('connections')->where('status', 'DISCONNECTED')->distinct()->pluck('customer_id'),
        )->filter(fn (string $arrears) => Decimal::compare($arrears, '0') <= 0)->keys()->all());

        return DB::table('connections as c')
            ->join('customers', 'customers.id', '=', 'c.customer_id')
            ->where('c.status', 'DISCONNECTED')->where('customers.status', 'ACTIVE')
            ->whereIntegerInRaw('c.customer_id', $paidUp)
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('reconnection_requests as r')
                ->whereColumn('r.connection_id', 'c.id')->whereIn('r.status', ['PENDING', 'APPROVED']))
            ->select('c.id', 'c.connection_number', 'customers.id as customer_id', 'customers.name', 'customers.customer_number');
    }
}
