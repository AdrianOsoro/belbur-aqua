<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The Rust tools this app can use (from belbur-aqua-rust; deploy/fetch-rust-tools.sh installs them), and how each
 * stands: installed or not, at which version against the one pinned in deploy/rust-tools.versions, its mode, its
 * last run, and, for the two that can run beside their PHP original, how often they agreed. For System health.
 */
final class RustTools
{
    /** @var array<string, array{purpose: string, binary: string, mode: string|null, automation: string|null, compares: bool}> */
    private const TOOLS = [
        'statement-reconciler' => ['purpose' => 'Checks statements against recorded payments', 'binary' => 'mpesa.statement.reconciler_binary', 'mode' => 'mpesa.statement.reconciliation', 'automation' => null, 'compares' => true],
        'statement-reader' => ['purpose' => 'Reads M-Pesa and bank statements', 'binary' => 'mpesa.statement.rust_binary', 'mode' => 'mpesa.statement.reader', 'automation' => null, 'compares' => true],
        'customer-import-normalizer' => ['purpose' => 'Checks customer import rows', 'binary' => 'customer-imports.rust_normalizer_binary', 'mode' => 'customer-imports.normalizer', 'automation' => null, 'compares' => true],
        'bill-checker' => ['purpose' => 'Works every bill out again, nightly', 'binary' => 'billing.bill_checker_binary', 'mode' => null, 'automation' => 'billing:check', 'compares' => false],
        'allocation-checker' => ['purpose' => 'Replays every customer\'s payments, nightly', 'binary' => 'billing.allocation_checker_binary', 'mode' => null, 'automation' => 'billing:check-allocations', 'compares' => false],
        'estimate-checker' => ['purpose' => 'Works every estimated reading out again, nightly', 'binary' => 'billing.estimate_checker_binary', 'mode' => null, 'automation' => 'billing:check-estimates', 'compares' => false],
        'meter-patterns' => ['purpose' => 'Finds patterns in meter histories, nightly', 'binary' => 'data-health.meter_patterns_binary', 'mode' => null, 'automation' => 'meters:find-patterns', 'compares' => false],
        'fuzzy-match' => ['purpose' => 'Suggests whose unmatched payments are, and finds likely duplicate customers, hourly', 'binary' => 'mpesa.fuzzy_match_binary', 'mode' => null, 'automation' => 'mpesa:find-likely-matches', 'compares' => false],
        'meter-health' => ['purpose' => 'Looks for signs of meter faults, nightly', 'binary' => 'data-health.meter_health_binary', 'mode' => null, 'automation' => 'meters:health', 'compares' => false],
        'collection-priority' => ['purpose' => 'Orders who to call first, each morning', 'binary' => 'billing.collection_priority_binary', 'mode' => null, 'automation' => 'collections:prioritise', 'compares' => false],
        'audit-patterns' => ['purpose' => 'Finds staff actions worth a look, nightly', 'binary' => 'data-health.audit_patterns_binary', 'mode' => null, 'automation' => 'audit:find-patterns', 'compares' => false],
        'ledger-seal' => ['purpose' => 'Seals the money records nightly; texts the fingerprint', 'binary' => 'data-health.ledger_seal_binary', 'mode' => null, 'automation' => 'ledger:seal', 'compares' => false],
        'bill-review' => ['purpose' => 'Ranks the month\'s bills to check before texts go out, each morning', 'binary' => 'billing.bill_review_binary', 'mode' => null, 'automation' => 'billing:review-bills', 'compares' => false],
        'report-xlsx' => ['purpose' => 'Makes Excel workbooks of reports', 'binary' => 'billing.report_xlsx_binary', 'mode' => null, 'automation' => null, 'compares' => false],
        // Run by hand (the app signs receipts itself; the public page checks them in the browser).
        'receipt-verify' => ['purpose' => 'Checks a receipt\'s QR code, for staff and auditors', 'binary' => 'billing.receipt_signing.verify_binary', 'mode' => null, 'automation' => null, 'compares' => false],
    ];

    /** A comparison of a tool with its PHP original, for the agreement counts (kept 90 days). */
    public static function recordComparison(string $tool, bool $agreed): void
    {
        // Only a count for System health: it must never stop a statement upload or an import.
        try {
            DB::table('rust_comparisons')->insert(['tool' => $tool, 'agreed' => $agreed, 'compared_at' => BusinessDate::instant(BusinessDate::now())]);
            DB::table('rust_comparisons')->where('compared_at', '<', BusinessDate::instant(BusinessDate::now()->subDays(90)))->delete();
        } catch (\Throwable $failed) {
            Log::warning('Could not record a Rust comparison.', ['tool' => $tool, 'exception' => $failed->getMessage()]);
        }
    }

    /**
     * @return list<array{tool: string, purpose: string, installed: bool, version: string|null, pinned: string|null, mode: string|null, by_hand: bool,
     *     last_run: object{started_at: CarbonImmutable, finished_at: ?CarbonImmutable, failed: bool, summary: ?string}|null,
     *     agreed: int|null, disagreed: int|null}>
     */
    public static function all(): array
    {
        $pinned = self::pinned();
        $runs = Automation::lastRuns();
        $since = BusinessDate::instant(BusinessDate::now()->subDays(30));
        $counts = DB::table('rust_comparisons')->where('compared_at', '>=', $since)
            ->selectRaw('tool, COUNT(*) FILTER (WHERE agreed) AS agreed, COUNT(*) FILTER (WHERE NOT agreed) AS disagreed')->groupBy('tool')->get()->keyBy('tool');

        $tools = [];
        foreach (self::TOOLS as $tool => $about) {
            $binary = (string) config($about['binary']);
            $installed = is_file($binary) && is_executable($binary);
            $versionFile = $binary.'.version';
            $count = $counts->get($tool);
            $tools[] = [
                'tool' => $tool,
                'purpose' => $about['purpose'],
                'installed' => $installed,
                'version' => $installed && is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : null,
                'pinned' => $pinned[$tool] ?? null,
                'mode' => $about['mode'] !== null ? (string) config($about['mode']) : null,
                'by_hand' => $about['mode'] === null && $about['automation'] === null,
                'last_run' => $about['automation'] !== null ? ($runs[$about['automation']] ?? null) : null,
                'agreed' => $about['compares'] ? (int) ($count->agreed ?? 0) : null,
                'disagreed' => $about['compares'] ? (int) ($count->disagreed ?? 0) : null,
            ];
        }

        return $tools;
    }

    /** @return array<string, string> tool => version, from deploy/rust-tools.versions */
    public static function pinned(): array
    {
        $path = base_path('deploy/rust-tools.versions');
        $versions = [];
        foreach (is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (preg_match('/\A([a-z0-9-]+)\s+([0-9][0-9.]*)\s*\z/', $line, $m) === 1) {
                $versions[$m[1]] = $m[2];
            }
        }

        return $versions;
    }
}
