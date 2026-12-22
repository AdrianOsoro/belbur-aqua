<?php

namespace App\Sms;

/**
 * What `php artisan sms:check` reports: whether texts will really go out, and through which Africa's Talking account,
 * without sending any. The username and API key are proved by reading the account's credit (the user data API).
 * The API key and the callback secret are never shown, unless asked for the callback addresses to paste into the
 * Africa's Talking dashboard.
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
            ? $from.($this->gateway->sandbox() ? ' (the sandbox accepts any; the live account only one registered to it)' : '')
            : 'None: texts go out under Africa\'s Talking\'s shared sender, and customers who blocked promotional texts are not reached. Set AFRICASTALKING_FROM to the registered sender ID.');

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
