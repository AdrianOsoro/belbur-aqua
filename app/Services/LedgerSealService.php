<?php

namespace App\Services;

use App\Jobs\SendSms;
use App\Models\SmsMessage;
use App\Queries\LedgerExport;
use App\Sms\Messenger;
use App\Sms\PhoneNumber;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Tamper-evident money records (owner's choice, 3 Dec 2026). Each night ledger-seal (belbur-aqua-rust) checks the
 * fingerprint chain and every bill, payment and adjustment against its sealed version, and seals tonight; the
 * night is kept in ledger_seal_days and its fingerprint texted to the staff phones for system alerts (Settings),
 * outside the database: a rewrite that keeps the chain consistent no longer matches the texts already sent.
 *
 * Optional: without the binary (config data-health.ledger_seal_binary) nothing is sealed, and it says so.
 */
final class LedgerSealService
{
    public function __construct(private readonly LedgerExport $export) {}

    public function binary(): string
    {
        return (string) config('data-health.ledger_seal_binary');
    }

    public function installed(): bool
    {
        return is_file($this->binary()) && is_executable($this->binary());
    }

    /** @return array{fingerprint: string, findings: int, chain_ok: bool, texted: int}|null null: already sealed tonight */
    public function seal(): ?array
    {
        $tonight = LedgerExport::tonight();
        if (DB::table('ledger_seal_days')->where('sealed_on', $tonight)->exists()) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'ledger-');
        try {
            $stream = $path === false ? false : fopen($path, 'wb');
            if ($stream === false) {
                throw new RuntimeException('Could not write the ledger export.');
            }
            $this->export->write($stream, $tonight);
            fclose($stream);
            $result = Process::timeout(600)->run([$this->binary(), '--json', $path]);
        } finally {
            if ($path !== false) {
                @unlink($path);
            }
        }
        $report = json_decode($result->output(), true);
        if (! in_array($result->exitCode(), [0, 1], true) || ! is_array($report)) {
            throw new RuntimeException('ledger-seal failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }
        $day = $this->validated($report, $tonight);
        DB::table('ledger_seal_days')->insert([
            'sealed_on' => $tonight, 'root' => $day['root'], 'fingerprint' => $day['fingerprint'],
            'changes' => json_encode((object) $day['changes'], JSON_THROW_ON_ERROR), 'findings' => json_encode($day['findings'], JSON_THROW_ON_ERROR),
            'records' => $day['records'], 'chain_ok' => $day['chain_ok'], 'broken_on' => $day['broken_on'],
            'created_at' => BusinessDate::instant(BusinessDate::now()),
        ]);

        return ['fingerprint' => $day['fingerprint'], 'findings' => count($day['findings']), 'chain_ok' => $day['chain_ok'], 'texted' => $this->text($day, $tonight)];
    }

    /**
     * Everything the tool said, checked before anything is kept: a malformed seal would break tomorrow's chain.
     *
     * @param  array<mixed>  $report
     * @return array{root: string, fingerprint: string, changes: array<string, string>, findings: list<array{key: string, kind: string, sealed_on: string}>, records: int, chain_ok: bool, broken_on: string|null}
     */
    private function validated(array $report, string $tonight): array
    {
        $fail = fn (string $what) => throw new RuntimeException('ledger-seal gave a report this app cannot keep: '.$what.'.');
        ($report['sealed_on'] ?? null) === $tonight || $fail('wrong night');
        is_string($report['root'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $report['root']) === 1 || $fail('root');
        is_string($report['fingerprint'] ?? null) && preg_match('/\A[0-9A-F]{4}-[0-9A-F]{4}\z/', $report['fingerprint']) === 1 || $fail('fingerprint');
        is_bool($report['chain_ok'] ?? null) || $fail('chain_ok');
        ($report['broken_on'] ?? null) === null || (is_string($report['broken_on']) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $report['broken_on']) === 1) || $fail('broken_on');
        is_int($report['records'] ?? null) || $fail('records');
        is_array($report['changes'] ?? null) || $fail('changes');
        $changes = [];
        foreach ($report['changes'] as $key => $hash) {
            (is_string($key) && preg_match('/\A(bill|payment|adjustment):\d+\z/', $key) === 1
                && is_string($hash) && ($hash === '-' || preg_match('/\A[0-9a-f]{64}\z/', $hash) === 1)) || $fail('a change');
            $changes[$key] = $hash;
        }
        is_array($report['findings'] ?? null) || $fail('findings');
        $findings = [];
        foreach ($report['findings'] as $finding) {
            (is_array($finding) && is_string($finding['key'] ?? null) && in_array($finding['kind'] ?? null, ['changed', 'deleted'], true)
                && is_string($finding['sealed_on'] ?? null)) || $fail('a finding');
            $findings[] = ['key' => $finding['key'], 'kind' => $finding['kind'], 'sealed_on' => $finding['sealed_on']];
        }

        return ['root' => $report['root'], 'fingerprint' => $report['fingerprint'], 'changes' => $changes, 'findings' => $findings,
            'records' => $report['records'], 'chain_ok' => $report['chain_ok'], 'broken_on' => $report['broken_on'] ?? null];
    }

    /**
     * Tonight's fingerprint to the staff phones for system alerts, once a night each.
     *
     * @param  array{fingerprint: string, findings: list<mixed>, chain_ok: bool, broken_on: string|null}  $day
     */
    private function text(array $day, string $tonight): int
    {
        $phones = PhoneNumber::list((string) config('monitoring.alert_phones', ''));
        $date = CarbonImmutable::parse($tonight)->format('j M Y');
        $body = Messenger::plain('Belbur ledger '.$date.': '.$day['fingerprint'].'. '.match (true) {
            ! $day['chain_ok'] => 'WARNING: earlier records were rewritten from '.CarbonImmutable::parse((string) $day['broken_on'])->format('j M Y').'. Check System health now.',
            $day['findings'] !== [] => 'Changed outside the app: '.count($day['findings']).'. See System health.',
            default => 'Changed outside the app: none.',
        });
        $texted = 0;
        foreach ($phones as $phone) {
            try {
                $message = SmsMessage::query()->create(['kind' => 'system_alert', 'subject' => 'ledger:'.$tonight.':'.$phone, 'phone' => $phone,
                    'body' => $body, 'status' => SmsMessage::QUEUED]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }
            SendSms::dispatch($message->id);
            $texted++;
        }

        return $texted;
    }
}
