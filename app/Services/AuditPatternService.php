<?php

namespace App\Services;

use App\Queries\StaffActionsExport;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Looks across what staff did through the app with audit-patterns (belbur-aqua-rust) for patterns worth a look (many
 * readings lowered or credits given against colleagues, amounts just under or split around the approval limit,
 * month-end credits, quick reversals of one's own payments, changes made at night), and keeps what it found in
 * staff_pattern_findings for the data health page (App\Health\Checks\Issues\StaffPatterns). Only reads the records.
 *
 * Optional: without the binary (config data-health.audit_patterns_binary) it does nothing and says so.
 */
final class AuditPatternService
{
    public const KINDS = ['many_downward_corrections', 'many_credits', 'just_under_threshold', 'split_under_threshold', 'month_end_credits', 'quick_reversals', 'after_hours'];

    /** Bounds no real finding comes near: a report beyond them is not one to keep. */
    private const MAX_REASONS = 20;

    private const MAX_TEXT = 2000;

    private const MAX_CENTS = 99_999_999_999_99; // numeric(14, 2)

    public function __construct(private readonly StaffActionsExport $export) {}

    public function binary(): string
    {
        return (string) config('data-health.audit_patterns_binary');
    }

    public function installed(): bool
    {
        return is_file($this->binary()) && is_executable($this->binary());
    }

    /** @return int|null findings kept, or null when audit-patterns is not installed */
    public function run(): ?int
    {
        if (! $this->installed()) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'staff-actions-');
        try {
            $stream = $path === false ? false : fopen($path, 'wb');
            if ($stream === false) {
                throw new RuntimeException('Could not write the staff actions for audit-patterns to a temporary file.');
            }
            $this->export->write($stream);
            fclose($stream);
            $result = Process::timeout(300)->run([$this->binary(), '--json', $path]);
        } finally {
            if ($path !== false) {
                @unlink($path);
            }
        }
        // Exit 1 means findings, not failure.
        $report = json_decode($result->output(), true);
        if (! in_array($result->exitCode(), [0, 1], true) || ! is_array($report)) {
            throw new RuntimeException('audit-patterns failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }

        return $this->keep($report);
    }

    /**
     * Replace what was found with this report's findings. Every field is checked first: a report this app cannot
     * read is refused whole and the last good findings stay. Staff gone since the export are skipped.
     *
     * @param  array<mixed>  $report
     */
    public function keep(array $report): int
    {
        if (($report['format'] ?? null) !== StaffActionsExport::FORMAT || ! is_array($report['findings'] ?? null) || ! array_is_list($report['findings'])) {
            throw new RuntimeException('audit-patterns gave a report this app cannot read (format '.json_encode($report['format'] ?? null).').');
        }
        $rows = [];
        $seen = [];
        $now = BusinessDate::now();
        foreach ($report['findings'] as $i => $finding) {
            $why = $this->invalid($finding);
            if ($why !== null) {
                throw new RuntimeException('audit-patterns gave a finding this app cannot read (finding '.($i + 1).': '.$why.').');
            }
            /** @var array{user_id: int, kind: string, detail: string, reasons: list<string>, money_cents: int, events: int, evidence: array<mixed>} $finding */
            $key = $finding['user_id'].':'.$finding['kind'];
            if (isset($seen[$key])) {
                throw new RuntimeException('audit-patterns gave the same finding twice ('.$finding['kind'].').');
            }
            $seen[$key] = true;
            $rows[] = [
                'user_id' => $finding['user_id'], 'kind' => $finding['kind'], 'month' => $now->startOfMonth()->toDateString(),
                'detail' => $finding['detail'], 'reasons' => json_encode($finding['reasons'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                // Cents to a decimal string, exactly (never through a float).
                'money' => intdiv($finding['money_cents'], 100).'.'.str_pad((string) ($finding['money_cents'] % 100), 2, '0', STR_PAD_LEFT),
                'events' => $finding['events'], 'evidence' => json_encode($finding['evidence'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'found_at' => BusinessDate::instant($now),
            ];
        }

        return DB::transaction(function () use ($rows) {
            DB::table('staff_pattern_findings')->delete();
            $staff = DB::table('users')->where('is_system', false)->whereIn('id', array_column($rows, 'user_id'))->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $kept = array_values(array_filter($rows, fn (array $row): bool => in_array($row['user_id'], $staff, true)));
            if ($kept !== []) {
                DB::table('staff_pattern_findings')->insert($kept);
            }

            return count($kept);
        });
    }

    /** Why a finding cannot be kept, or null when it can. */
    private function invalid(mixed $finding): ?string
    {
        $text = fn (mixed $value): bool => is_string($value) && trim($value) !== '' && mb_strlen($value) <= self::MAX_TEXT;

        return match (true) {
            ! is_array($finding) => 'not an object',
            ! is_int($finding['user_id'] ?? null) || $finding['user_id'] <= 0 => 'no staff id',
            ! in_array($finding['kind'] ?? null, self::KINDS, true) => 'unknown kind '.json_encode($finding['kind'] ?? null),
            ! $text($finding['detail'] ?? null) => 'no detail',
            ! is_array($finding['reasons'] ?? null) || ! array_is_list($finding['reasons']) || $finding['reasons'] === []
                || count($finding['reasons']) > self::MAX_REASONS || array_filter($finding['reasons'], fn (mixed $r): bool => ! $text($r)) !== [] => 'reasons are not a list of sentences',
            ! is_int($finding['money_cents'] ?? null) || $finding['money_cents'] < 0 || $finding['money_cents'] > self::MAX_CENTS => 'money is not whole cents',
            ! is_int($finding['events'] ?? null) || $finding['events'] < 1 => 'no events',
            ! is_array($finding['evidence'] ?? null) => 'no evidence',
            default => null,
        };
    }
}
