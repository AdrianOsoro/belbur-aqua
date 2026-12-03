<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What audit-patterns found in what staff did through the app (AuditPatternService, run nightly before the scan):
 * many readings lowered or credits given against colleagues, amounts bunched just under or split around the
 * approval limit, credits bunched at month end, one's own payments reversed soon after, changes to money at night.
 * Patterns worth a look, never proof of anything: each finding says what may explain it. The data health page is for
 * administrators only, and a finding about an administrator is marked as OK by the other one (where there is one).
 * The most money first.
 */
final class StaffPatterns extends Check
{
    public function key(): string
    {
        return 'staff_patterns';
    }

    public function label(): string
    {
        return 'Staff actions worth a look';
    }

    public function description(): string
    {
        return 'Patterns in what staff did in the app over the last 90 days, compared with colleagues: many meter readings lowered or credits given, write-offs or refunds just under the approval limit or split into parts, credits bunched at month end, payments reversed soon after the same person recorded them, changes to money late at night. Each says why it stands out and what may explain it. These are worth a look, not proof of anything. The most money first.';
    }

    public function guidance(): string
    {
        return 'Look at the records behind it (their activity, the reasons given, receipts and photos) and ask the person if something is unclear; most have an ordinary explanation, such as one person handling that work by arrangement. If it is fine, mark it as OK with why: it is looked at again next month if the pattern is still there.';
    }

    /** The most money first. */
    public function order(Builder $findings): Builder
    {
        return $findings->orderByRaw('money DESC')->orderBy('record_id');
    }

    public function ranked(): bool
    {
        return true;
    }

    /** The staff member a finding is about, from its record id ("<user id>:<kind>:<month>"). */
    public static function userOf(?string $recordId): ?int
    {
        return $recordId !== null && preg_match('/\A(\d+):/', $recordId, $m) === 1 ? (int) $m[1] : null;
    }

    public function link(object $finding): ?array
    {
        $user = self::userOf(isset($finding->record_id) ? (string) $finding->record_id : null);

        return $user === null ? null : ['label' => 'Their activity', 'url' => route('admin.activity.index', ['actor' => $user])];
    }

    public function query(): Builder
    {
        $query = DB::table('staff_pattern_findings as f')->join('users as u', 'u.id', '=', 'f.user_id');

        // (Staff are named here, in the app; audit-patterns only ever saw their user ids.)
        return $this->columns($query, "CONCAT(f.user_id, ':', f.kind, ':', to_char(f.month, 'YYYY-MM'))",
            "CONCAT(u.name, CASE u.role WHEN 'ADMIN' THEN ' (administrator)' WHEN 'METER_AGENT' THEN ' (meter agent)' ELSE '' END)", 'NULL',
            'Found in staff actions by audit-patterns. Worth a look, not proof of anything.',
            "CONCAT(CASE f.kind WHEN 'many_downward_corrections' THEN 'Many readings lowered' WHEN 'many_credits' THEN 'Many credits or write-offs'
                WHEN 'just_under_threshold' THEN 'Just under the approval limit' WHEN 'split_under_threshold' THEN 'Split under the approval limit'
                WHEN 'month_end_credits' THEN 'Credits bunched at month end' WHEN 'quick_reversals' THEN 'Own payments reversed soon after'
                WHEN 'after_hours' THEN 'Changes to money at night' END,
                CASE WHEN f.money > 0 THEN CONCAT(' · KES ', to_char(f.money, 'FM999,999,999,990.00'), ' involved') END)",
            "CONCAT(f.detail, ' ', (SELECT string_agg(r.reason, ' ') FROM jsonb_array_elements_text(f.reasons) AS r(reason)))",
            'NULL', 'NULL')->addSelect(DB::raw('f.money AS money'));
    }
}
