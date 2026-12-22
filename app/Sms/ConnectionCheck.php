<?php

namespace App\Sms;

use App\Jobs\SendSms;
use App\Models\SmsMessage;
use App\Support\BusinessDate;
use Illuminate\Support\Str;

/**
 * What `php artisan sms:check` reports: whether texts will really go out, and through which Africa's Talking account,
 * without sending any. The username and API key are proved by reading the account's credit (the user data API).
 * The API key and the callback secret are never shown, unless asked for the callback addresses to paste into the
 * Africa's Talking dashboard. With --send-test it sends one text, to a staff test phone only.
 */
final class ConnectionCheck
{
    /** @var list<array{'ok'|'warn'|'fail', string, string}> each line: level, what it is, what was found */
    public array $lines = [];

    public function __construct(private readonly SmsGateway $gateway) {}

    /** @return bool texts can go out through Africa's Talking (warnings aside) */
    public function run(bool $showCallbacks = false): bool
    {
        $this->lines = [];
        $username = (string) config('sms.africastalking.username');
        $from = (string) config('sms.africastalking.from');
        if (! $this->gateway instanceof AfricasTalkingGateway) {
            $this->line('fail', 'Sending', filled(config('sms.africastalking.api_key'))
                ? 'Texts are only logged: SMS_DRIVER is "'.config('sms.driver').'", not "africastalking".'
                : 'Texts are only logged: AFRICASTALKING_API_KEY is not set.');
            $this->controls();

            return false;
        }

        $ok = true;
        $this->line('ok', 'Sending', 'Through Africa\'s Talking, '.($this->gateway->sandbox() ? 'SANDBOX (no real texts: see them in the sandbox simulator)' : 'LIVE (real texts, charged)').' at '.$this->gateway->host().'.');
        // The sandbox only answers to the username "sandbox"; a live account never has it.
        if ($this->gateway->sandbox() !== ($username === 'sandbox')) {
            $ok = false;
            $this->line('fail', 'Username', $this->gateway->sandbox()
                ? 'The sandbox needs the username "sandbox", not "'.$username.'": set AFRICASTALKING_USERNAME=sandbox, or AFRICASTALKING_SANDBOX=false for the live account.'
                : 'The username "sandbox" works only in the sandbox: set the live app\'s username in AFRICASTALKING_USERNAME, or AFRICASTALKING_SANDBOX=true.');
        } else {
            $this->line('ok', 'Username', $username);
        }
        $this->line('ok', 'API key', 'Set (not shown).');
        $this->line($from === '' && ! $this->gateway->sandbox() ? 'warn' : 'ok', 'Sender ID', $from !== ''
            // The sandbox refuses a sender ID registered only on the live account (InvalidSenderId).
            ? $from.($this->gateway->sandbox() ? ' (the sandbox accepts only a sender ID created in the sandbox: if a test text fails with InvalidSenderId, leave AFRICASTALKING_FROM empty there)' : '')
            : ($this->gateway->sandbox()
                ? 'None: right for the sandbox. On the live account, set AFRICASTALKING_FROM to the registered sender ID.'
                : 'None: texts go out under Africa\'s Talking\'s shared sender, and customers who blocked promotional texts are not reached. Set AFRICASTALKING_FROM to the registered sender ID.'));

        $account = $this->gateway->account();
        if ($account['ok']) {
            $low = (string) config('sms.low_balance', '500');
            $below = is_numeric($low) && ! $this->gateway->sandbox() && (float) $account['balance'] < (float) $low;
            $this->line($below ? 'warn' : 'ok', 'Account', 'The username and API key work. Credit: '.$account['currency'].' '.$account['balance']
                .($below ? ', below the low-credit warning of '.$low.' (SMS_LOW_BALANCE): top up before a billing run.' : '.'));
        } else {
            $ok = false;
            $this->line('fail', 'Account', $account['error']);
        }

        $this->controls();
        $this->callbacks($showCallbacks);

        return $ok;
    }

    /**
     * One short text to a staff test phone, through the same steps as every text (recorded on Messages, test mode,
     * pause, daily limit, delivery report), to see the account really sends. Only to a phone on the test list
     * (SMS_TEST_NUMBERS, Settings → Text messages), and only once the account check passed.
     *
     * @return bool it was handed to Africa's Talking
     */
    public function sendTest(string $typed): bool
    {
        $phone = PhoneNumber::kenyan($typed);
        if ($phone === null) {
            $this->line('fail', 'Test text', 'Not sent: "'.$typed.'" is not a Kenyan mobile number (07…, 01… or +254…).');

            return false;
        }
        if (! in_array($phone, SendingControls::testNumbers(), true)) {
            $this->line('fail', 'Test text', 'Not sent: '.self::masked($phone).' is not a staff test phone. Add it to SMS_TEST_NUMBERS (or Settings → Text messages) first.');

            return false;
        }
        $now = BusinessDate::now();
        $message = SmsMessage::query()->create([
            'kind' => 'test', 'subject' => 'check:'.$now->format('YmdHis').':'.$phone, 'phone' => $phone, 'status' => SmsMessage::QUEUED,
            'body' => Messenger::plain('Belbur Aqua test text, '.$now->format('j M Y H:i').'. The text messages work. No action needed.'),
        ]);
        SendSms::dispatchSync($message->id);
        $message->refresh();
        // A temporary fault: run here, nothing tries again later, so it is not left saying it will.
        if ($message->status === SmsMessage::QUEUED) {
            $message->update(['status' => SmsMessage::FAILED, 'error' => Str::replaceEnd(' Trying again shortly.', '', (string) $message->error).' Run sms:check --send-test again.']);
        }

        $to = self::masked($phone);
        [$level, $found] = match ($message->status) {
            SmsMessage::SENT => ['ok', 'Sent to '.$to.': Africa\'s Talking took it ('.$message->provider_message_id.'). '
                .($this->gateway instanceof AfricasTalkingGateway && $this->gateway->sandbox() ? 'It shows in the sandbox simulator for that number.' : 'It should arrive in a moment.')
                .' Messages shows it as Delivered once the delivery report comes back.'],
            SmsMessage::LOGGED => ['warn', 'Not sent to '.$to.', only recorded: '.($message->error ?? 'texts are only logged.')],
            SmsMessage::PAUSED => ['warn', 'Not sent to '.$to.': '.$message->error],
            SmsMessage::UNCONFIRMED => ['warn', 'Maybe sent to '.$to.': '.$message->error],
            default => ['fail', 'Not sent to '.$to.': '.($message->error ?? $message->status)],
        };
        $this->line($level, 'Test text', $found);

        return $message->status === SmsMessage::SENT;
    }

    /** The safety switches as they stand (Settings → Text messages or .env). */
    private function controls(): void
    {
        $this->line(config('sms.paused') ? 'warn' : 'ok', 'Paused', config('sms.paused') ? 'Yes: nothing goes out until it is turned off.' : 'No.');
        $numbers = SendingControls::testNumbers();
        if (config('sms.test_mode')) {
            $this->line($numbers === [] ? 'warn' : 'ok', 'Test mode', $numbers === []
                ? 'On, with no staff phones listed: no customer or staff phone gets a real text.'
                : 'On: real texts only to '.implode(', ', array_map(self::masked(...), $numbers)).'; customers\' texts are logged.');
        } else {
            $this->line('warn', 'Test mode', 'Off: customers get real texts.');
        }
        $limit = (int) config('sms.daily_limit', 0);
        $this->line($limit > 0 ? 'ok' : 'warn', 'Daily limit', $limit > 0
            ? $limit.' texts a day ('.SendingControls::sentToday().' handed over today).'
            : 'None (SMS_DAILY_LIMIT=0): set it a little above a billing run, so a mistake cannot text everyone twice.');
    }

    /** Delivery reports and incoming texts reach the app only at addresses with the secret in them. */
    private function callbacks(bool $show): void
    {
        $token = (string) config('sms.inbound_token');
        if (strlen($token) < 32) {
            $this->line('warn', 'Callbacks', 'SMS_INBOUND_TOKEN is not set (at least 32 characters): delivery reports and incoming texts are refused, so texts stay "Sent" and never show "Delivered".');

            return;
        }
        $delivery = route('sms.delivery', $token);
        $inbound = route('sms.inbound', $token);
        $this->line('ok', 'Delivery reports', $show ? $delivery : self::hidden($delivery, $token).' (sms:check --show-callbacks to paste it into the dashboard)');
        $this->line('ok', 'Incoming texts', ($show ? $inbound : self::hidden($inbound, $token)).' (needs a shortcode or keyword on the account)');
        if (! str_starts_with($delivery, 'https://')) {
            $this->line('warn', 'Callbacks', 'The addresses are not https (APP_URL): Africa\'s Talking cannot reach a local or plain-http address.');
        }
    }

    /** @param 'ok'|'warn'|'fail' $level */
    private function line(string $level, string $what, string $found): void
    {
        $this->lines[] = [$level, $what, $found];
    }

    private static function hidden(string $url, string $token): string
    {
        return str_replace($token, '[SMS_INBOUND_TOKEN]', $url);
    }

    /** +254712345678 → +254712•••678: enough to recognise a staff phone, not to copy it. */
    private static function masked(string $phone): string
    {
        return strlen($phone) > 9 ? substr($phone, 0, -6).'•••'.substr($phone, -3) : $phone;
    }
}
