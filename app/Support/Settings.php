<?php

namespace App\Support;

use App\Models\User;
use App\Rules\KnownPlaceholders;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * Settings an administrator changes on Administration → Settings, without a redeploy.
 *
 * Each setting is a config key (config/billing.php, config/sms.php). A saved value overrides the config
 * value for every request; a setting never saved keeps its config (.env) value. Values are read once per
 * request from a cache that every save clears.
 */
final class Settings
{
    private const CACHE_KEY = 'app-settings';

    /** Placeholders every customer text can use, in addition to its own. */
    public const COMMON_PLACEHOLDERS = ['{name}', '{customer_number}', '{balance}', '{balance_text}', '{pay}', '{phone}'];

    /**
     * Every setting: config key => how it is shown and checked.
     *
     * @var array<string, array{group: string, label: string, type: string, rules: list<string>, help?: string, placeholders?: list<string>}>
     */
    public const DEFINITIONS = [
        'billing.business.name' => ['group' => 'business', 'label' => 'Business name', 'type' => 'text', 'rules' => ['required', 'string', 'max:150']],
        'billing.business.address' => ['group' => 'business', 'label' => 'Address', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:255']],
        'billing.business.phone' => ['group' => 'business', 'label' => 'Phone for customer queries', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:40'], 'help' => 'Shown on bills and as {phone} in texts.'],
        'billing.business.email' => ['group' => 'business', 'label' => 'Email', 'type' => 'text', 'rules' => ['nullable', 'email', 'max:150']],
        'billing.business.kra_pin' => ['group' => 'business', 'label' => 'KRA PIN', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:20']],
        'billing.business.slogan' => ['group' => 'business', 'label' => 'Slogan', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:150']],
        'billing.business.mpesa_paybill' => ['group' => 'business', 'label' => 'M-Pesa Paybill', 'type' => 'text', 'rules' => ['nullable', 'regex:/^[0-9]{5,7}$/'], 'help' => 'Printed on bills and used as {pay} in texts.'],
        'billing.business.mpesa_account' => ['group' => 'business', 'label' => 'M-Pesa account number', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:30'], 'help' => 'Leave empty when customers pay with their own customer number as the account.'],
        'billing.business.mpesa_own_paybill' => ['group' => 'business', 'label' => 'Second Paybill (Belbur\'s own, optional)', 'type' => 'text', 'rules' => ['nullable', 'regex:/^[0-9]{5,7}$/'],
            'help' => 'Customers can then pay to either Paybill, and bills show both. The account number there is the customer number. Enter it only once Safaricom has approved it and a test payment has arrived.'],
        'billing.business.mpesa_own_first' => ['group' => 'business', 'label' => 'Recommend the second Paybill', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'Bills list it first, marked as recommended, and texts name it instead of the other one. Only matters while a second Paybill is entered.'],

        'billing.collections.reminder_after_days' => ['group' => 'collections', 'label' => 'Send a reminder when a bill is overdue by (days)', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:1', 'max:90']],
        'billing.collections.disconnect_after_days' => ['group' => 'collections', 'label' => 'Due for disconnection when arrears are overdue by (days)', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:7', 'max:365']],
        'billing.collections.disconnect_min_arrears' => ['group' => 'collections', 'label' => 'Minimum overdue amount for disconnection (KES)', 'type' => 'money', 'rules' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/', 'numeric', 'min:0', 'max:1000000']],
        'billing.reconnection_fee' => ['group' => 'collections', 'label' => 'Reconnection fee (KES)', 'type' => 'money', 'rules' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/', 'numeric', 'min:0', 'max:1000000']],
        'billing.reading_cutoff_day' => ['group' => 'collections', 'label' => 'Reading round is done from this day of the month', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:1', 'max:28'],
            'help' => 'From this day, Billing run can estimate all missing readings and close the month. Before it, only single meters can be estimated.'],
        'billing.approval_threshold' => ['group' => 'collections', 'label' => 'Write-offs, refunds and payment reversals of at least this much need the other administrator\'s approval (KES, 0 for never)', 'type' => 'money', 'rules' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/', 'numeric', 'min:0', 'max:1000000']],
        'billing.reread_flagged' => ['group' => 'collections', 'label' => 'Send a reading that looks wrong back to the meter agent to read again', 'type' => 'boolean', 'rules' => ['boolean']],
        'billing.estimation.history_bills' => ['group' => 'collections', 'label' => 'Estimates use the average of the last (bills)', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:1', 'max:12']],
        'billing.estimation.max_consecutive' => ['group' => 'collections', 'label' => 'Most estimates in a row before a meter must be read', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:1', 'max:6']],

        'mpesa.c2b.auto_record' => ['group' => 'automation', 'label' => 'Record M-Pesa and KCB payments automatically when they match a customer', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'Recorded as "Automatic (system)", with the receipt text. Payments that match nobody, or look wrong, still wait on M-Pesa payments for you. Only works once the server limits M-Pesa callbacks to Safaricom\'s addresses (MPESA_ALLOWED_IPS), or KCB sends payments here (each is signed by KCB); until then every payment waits for you.'],
        'billing.reconnection_automatic' => ['group' => 'automation', 'label' => 'Run reconnections automatically', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'When a disconnected customer pays and owes no overdue water, the reconnection is requested and the fee charged; once the fee is paid it is approved and an urgent job raised. You only confirm the water is back on, from the job.'],
        'sms.bill_review' => ['group' => 'automation', 'label' => 'Hold bill texts for review before sending', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.bill_review_flagged_only' => ['group' => 'automation', 'label' => 'Hold only bill texts worth checking; send normal ones straight away', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'Held: estimated readings; use 1.5 times the usual or more, under half of it, or none; a meter agent\'s reading with no photo; a meter\'s first bill; and corrected bills. Applies while the setting above is on.'],
        'billing.collections.auto_field_after_days' => ['group' => 'automation', 'label' => 'Put customers on the field list this many days after their disconnection warning (0 = never, do it by hand)', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:0', 'max:60'],
            'help' => 'A customer the warning text could not reach still goes on the list. While warning texts are off, customers go on the list without one.'],
        'billing.estimation.auto_after_days' => ['group' => 'automation', 'label' => 'Estimate meters still unread this many days after the reading day (0 = never, do it by hand)', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:0', 'max:20'],
            'help' => 'Estimated bills are marked as estimated and their texts wait for your review. A meter estimated too many times in a row is left for a real reading.'],
        'billing.auto_close_after_days' => ['group' => 'automation', 'label' => 'Close the month this many days after the reading day (0 = never, do it by hand)', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:0', 'max:25'],
            'help' => 'Only once every meter is billed and no bill text waits for review; otherwise it waits for you.'],
        'monitoring.digest_phones' => ['group' => 'automation', 'label' => 'Staff phones for the morning summary text', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:500', 'regex:/^[0-9+\s,;]*$/'],
            'help' => 'Each morning at 7:30 these phones get a short list of what needs attention today, so nobody has to open every page. Separate with commas. Empty: no summary.'],
        'sms.paused' => ['group' => 'messages', 'label' => 'Pause all texts', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'Nothing is sent while this is on; texts wait as "Paused". Turn it off, then send them from Messages.'],
        'sms.daily_limit' => ['group' => 'messages', 'label' => 'Most texts to send in one day (0 = no limit)', 'type' => 'integer', 'rules' => ['required', 'integer', 'min:0', 'max:100000'],
            'help' => 'A safety ceiling against a mistake texting everyone. Texts over the limit wait as "Paused".'],
        'sms.test_mode' => ['group' => 'messages', 'label' => 'Test mode: send real texts only to the staff phones below', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'Every other text is recorded as "Logged" and not sent. Use it when first connecting Africa\'s Talking.'],
        'sms.test_numbers' => ['group' => 'messages', 'label' => 'Staff phones for test mode', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:500', 'regex:/^[0-9+\s,;]*$/'],
            'help' => 'Separate with commas, e.g. 0712 345 678, 0722 000 111.'],
        'monitoring.alert_phones' => ['group' => 'messages', 'label' => 'Staff phones for system alerts', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:500', 'regex:/^[0-9+\s,;]*$/'],
            'help' => 'Texted when something breaks: server errors, failed background tasks, or the queue worker or scheduler stopping. At most once a day for the same problems.'],
        'sms.announcements_once_per_phone' => ['group' => 'messages', 'label' => 'Shared phone numbers get each announcement once', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'For customers who share a phone. A message that includes the customer\'s name or balance still goes to each of them.'],
        'sms.low_balance' => ['group' => 'messages', 'label' => 'Warn when SMS credit falls below (KES)', 'type' => 'money', 'rules' => ['required', 'regex:/^\d{1,7}(\.\d{1,2})?$/', 'numeric', 'min:0', 'max:1000000']],
        'sms.send.bill_issued' => ['group' => 'messages', 'label' => 'Text each customer their bill', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.send.payment_received' => ['group' => 'messages', 'label' => 'Text a receipt when a payment is recorded', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.send.overdue_reminder' => ['group' => 'messages', 'label' => 'Text overdue reminders', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.send.disconnection_warning' => ['group' => 'messages', 'label' => 'Text disconnection warnings', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'Also switched on the Disconnections page.'],
        'sms.send.arrangement_agreed' => ['group' => 'messages', 'label' => 'Text the customer when a payment plan is agreed', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.send.instalment_reminder' => ['group' => 'messages', 'label' => 'Remind customers two days before a plan instalment', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.send.leak_alert' => ['group' => 'messages', 'label' => 'Tell administrators about possible leaks and prepare a text to the customer', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'The text waits on Possible leaks. It is never sent until an administrator approves it.'],
        'sms.send.missed_reading' => ['group' => 'messages', 'label' => 'Ask for access when an agent could not reach a meter', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.send.interruption_notice' => ['group' => 'messages', 'label' => 'Text affected customers about supply interruptions', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.send.interruption_called_off' => ['group' => 'messages', 'label' => 'Text them when planned work is called off', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.send.supply_restored' => ['group' => 'messages', 'label' => 'Text them again when supply is restored', 'type' => 'boolean', 'rules' => ['boolean']],
        'sms.statement_links.enabled' => ['group' => 'messages', 'label' => 'Add each customer\'s statement link to the bill and receipt texts', 'type' => 'boolean', 'rules' => ['boolean'],
            'help' => 'Where the text has {statement}. Anyone the text is forwarded to can open the link and see that customer\'s balance, bills and payments (no phone number, no other customers). Left out of any text it would make cost an extra SMS part. Off: the words before {statement} are left out too.'],
        'sms.templates.bill_issued' => ['group' => 'messages', 'label' => 'Bill text', 'type' => 'template', 'rules' => ['required', 'string', 'max:640'],
            'placeholders' => ['{month}', '{estimated}', '{reading}', '{meter}', '{prev}', '{curr}', '{used}', '{charge}', '{standing}', '{bill}', '{paid}', '{balance}', '{arrears}', '{total}', '{due}', '{statement}']],
        'sms.templates.payment_received' => ['group' => 'messages', 'label' => 'Payment receipt text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{amount}', '{ref}', '{date}', '{statement}']],
        'sms.templates.overdue_reminder' => ['group' => 'messages', 'label' => 'Overdue reminder text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{month}', '{outstanding}', '{due}']],
        'sms.templates.disconnection_warning' => ['group' => 'messages', 'label' => 'Disconnection warning text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{arrears}', '{since}', '{by}', '{fee}']],
        'sms.templates.arrangement_agreed' => ['group' => 'messages', 'label' => 'Payment plan agreed text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{total}', '{count}', '{amount}', '{first_due}']],
        'sms.templates.interruption_notice' => ['group' => 'messages', 'label' => 'Interruption notice text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{zones}', '{start}', '{until}', '{cause}']],
        'sms.templates.interruption_called_off' => ['group' => 'messages', 'label' => 'Planned work called off text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{zones}']],
        'sms.templates.supply_restored' => ['group' => 'messages', 'label' => 'Supply restored text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{zones}']],
        'sms.templates.leak_alert' => ['group' => 'messages', 'label' => 'Possible leak text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{used}', '{usual}', '{month}']],
        'sms.templates.missed_reading' => ['group' => 'messages', 'label' => 'Meter not reached text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{reason}']],
        'sms.templates.instalment_reminder' => ['group' => 'messages', 'label' => 'Plan instalment reminder text', 'type' => 'template', 'rules' => ['required', 'string', 'max:480'],
            'placeholders' => ['{amount}', '{due}']],
    ];

    /** @var array<string, mixed> the config value each overridden key had before its saved value was applied */
    private static array $originals = [];

    /**
     * Apply saved settings on top of config. Called at boot and before every queued job, so a long-running
     * queue worker picks up a change, or a setting returned to its default, without restarting. Keys that
     * were never saved are left exactly as config has them.
     */
    public static function apply(): void
    {
        $saved = array_intersect_key(self::saved(), self::DEFINITIONS);
        foreach (self::$originals as $key => $original) {
            if (! array_key_exists($key, $saved)) {
                config([$key => $original]);
                unset(self::$originals[$key]);
            }
        }
        foreach ($saved as $key => $value) {
            if (! array_key_exists($key, self::$originals)) {
                self::$originals[$key] = config($key);
            }
            config([$key => $value]);
        }
    }

    /**
     * What a setting goes back to when its saved value is removed: the value config had before the saved one was
     * applied. Not the config file run again: with cached config (php artisan optimize) .env is not loaded, so the
     * file's env() calls return only their fallbacks, and the reset dialog promised a default that did not come back.
     */
    public static function default(string $key): mixed
    {
        return array_key_exists($key, self::$originals) ? self::$originals[$key] : config($key);
    }

    /** Forget what was overridden (a fresh application in tests). */
    public static function flushDefaults(): void
    {
        self::$originals = [];
    }

    /** @return array<string, mixed> saved values by key */
    public static function saved(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('settings')->pluck('value', 'key')
                ->map(fn ($value) => json_decode((string) $value, true))->all());
        } catch (QueryException|PDOException) {
            // Before the settings table exists (first migration) config values apply.
            return [];
        }
    }

    /** @return array<string, array{group: string, label: string, type: string, rules: list<string>, help?: string, placeholders?: list<string>}> */
    public static function group(string $group): array
    {
        return array_filter(self::DEFINITIONS, fn (array $definition) => $definition['group'] === $group);
    }

    /**
     * Validate and save values; only keys that changed are written. Returns the keys changed.
     *
     * @param  array<string, mixed>  $values  config key => new value
     * @return list<string>
     */
    public static function save(array $values, User $actor): array
    {
        $values = array_intersect_key($values, self::DEFINITIONS);
        $rules = [];
        $data = [];
        foreach ($values as $key => $value) {
            $field = self::field($key);
            $rules[$field] = self::DEFINITIONS[$key]['rules'];
            if (self::DEFINITIONS[$key]['type'] === 'template') {
                $rules[$field][] = new KnownPlaceholders(array_merge(self::COMMON_PLACEHOLDERS, self::DEFINITIONS[$key]['placeholders']));
                // Plain letters only: one emoji made every text use the costly alphabet, and the bill text then
                // lost its amounts and due date to fit.
                $rules[$field][] = function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && ! MessageTemplate::gsm(Messenger::plain($value, false))) {
                        $fail('Use plain letters and punctuation only (no emoji or special symbols): one makes every text cost twice as much, and long texts lose their last lines.');
                    }
                };
            }
            $data[$field] = is_string($value) ? trim($value) : $value;
        }
        $attributes = collect($values)->mapWithKeys(fn ($v, $key) => [self::field($key) => self::DEFINITIONS[$key]['label']])->all();
        $validated = Validator::make($data, $rules, [], $attributes)->validate();

        $changed = DB::transaction(function () use ($validated, $actor) {
            Staff::admin($actor);
            $changed = [];
            foreach ($validated as $field => $value) {
                $key = self::key($field);
                $value = self::cast($key, $value);
                $before = config($key);
                // Compare in the setting's own form: config may hold '500' where the form saves '500.00'.
                if ($before !== null && self::cast($key, $before) === $value) {
                    continue;
                }
                DB::table('settings')->updateOrInsert(['key' => $key], [
                    'value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_by' => $actor->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                ActivityLog::record('setting changed', null, [$key => [$before, $value]], 'Setting changed: '.self::DEFINITIONS[$key]['label']);
                $changed[] = $key;
            }

            return $changed;
        });

        Cache::forget(self::CACHE_KEY);
        self::apply();
        foreach ($changed as $key) {
            config([$key => self::cast($key, $validated[self::field($key)])]);
        }

        return $changed;
    }

    /** Return a setting to its config (.env) value. */
    public static function reset(string $key, User $actor): void
    {
        if (! array_key_exists($key, self::DEFINITIONS)) {
            throw ValidationException::withMessages(['settings' => 'Unknown setting.']);
        }
        DB::transaction(function () use ($key, $actor) {
            Staff::admin($actor);
            DB::table('settings')->where('key', $key)->delete();
            ActivityLog::record('setting reset', null, [], 'Setting returned to default: '.self::DEFINITIONS[$key]['label']);
        });
        Cache::forget(self::CACHE_KEY);
        self::apply();
    }

    /** Livewire-safe field name for a config key (dots would nest). */
    public static function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    public static function key(string $field): string
    {
        return str_replace('__', '.', $field);
    }

    private static function cast(string $key, mixed $value): mixed
    {
        return match (self::DEFINITIONS[$key]['type']) {
            'integer' => (int) $value,
            'boolean' => (bool) $value,
            'money' => Decimal::normalize((string) $value),
            default => $value === null ? '' : (string) $value,
        };
    }
}
