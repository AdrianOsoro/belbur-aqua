<?php

use App\Health\Checks\Integrity\CreditNotApplied;
use App\Health\DataHealthScanner;
use App\Imports\Customers\AppSnapshot;
use App\Imports\Customers\GoLivePreparation;
use App\Imports\Customers\SheetComparison;
use App\Imports\Customers\SheetHistoryImport;
use App\Imports\Customers\SheetRecordsImport;
use App\Jobs\QueueHeartbeat;
use App\Jobs\RunCustomerImport;
use App\Jobs\RunDataHealthScan;
use App\Jobs\SendInterruptionNotice;
use App\Jobs\SendSms;
use App\Kcb\KcbSignature;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CustomerImportTask;
use App\Models\DataHealthRun;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\MpesaPrompt;
use App\Models\ServiceInterruption;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Mpesa\DarajaClient;
use App\Mpesa\PayPrompts;
use App\Queries\AllocationCheckExport;
use App\Queries\BillCheckExport;
use App\Queries\BillingRun;
use App\Queries\CollectionsWorklist;
use App\Queries\EstimateCheckExport;
use App\Queries\MeterHealthExport;
use App\Queries\MeterHistoryExport;
use App\Queries\StaffActionsExport;
use App\Queries\TodayChecklist;
use App\Services\AllocationCheckService;
use App\Services\AuditPatternService;
use App\Services\BillCheckService;
use App\Services\BillingPeriodService;
use App\Services\BillReviewService;
use App\Services\CollectionAgreementService;
use App\Services\CollectionPriorityService;
use App\Services\EstimateCheckService;
use App\Services\EstimationService;
use App\Services\FuzzyMatchService;
use App\Services\LedgerSealService;
use App\Services\MeterHealthService;
use App\Services\MeterPatternService;
use App\Services\PaymentService;
use App\Services\ReconnectionService;
use App\Services\RecurringJobService;
use App\Services\StatementLinks;
use App\Services\UrgentJobs;
use App\Services\WorkOrderService;
use App\Sms\ConnectionCheck;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use App\Sms\PhoneNumber;
use App\Sms\SendingControls;
use App\Support\ActivityLog;
use App\Support\Automation;
use App\Support\BusinessDate;
use App\Support\Csv;
use App\Support\CustomerNumber;
use App\Support\Decimal;
use App\Support\ReadingRound;
use App\Support\ReceiptSignature;
use App\Support\Staff;
use App\Support\SystemHealth;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

// Go-live: the live billing workbook in, the customer import file and a reconciliation report out (both in private
// storage: they hold names and balances). The workbook itself is only read. See CUSTOMER-IMPORT.md.
Artisan::command('go-live:prepare {workbook : The live billing workbook (.xlsx)} {--out= : Folder for the two files (default: storage/app/private/go-live/<time>)}', function (GoLivePreparation $preparation) {
    $workbook = $this->argument('workbook');
    if (! is_string($workbook) || ! is_file($workbook) || ! is_readable($workbook)) {
        $this->error('No readable workbook at '.(is_string($workbook) ? $workbook : '(none)').'.');

        return 1;
    }
    try {
        $result = $preparation->fromWorkbook($workbook);
    } catch (Throwable $e) {
        $this->error('Could not read the workbook: '.$e->getMessage());

        return 1;
    }
    $out = $this->option('out');
    $folder = is_string($out) && $out !== '' ? $out : storage_path('app/private/go-live/'.BusinessDate::now()->format('Ymd-His'));
    if (! is_dir($folder) && ! mkdir($folder, 0700, true)) {
        $this->error('Could not create '.$folder.'.');

        return 1;
    }
    $write = function (string $file, array $headers, array $rows, bool $forExcel): void {
        $handle = fopen($file, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Could not write '.$file.'.');
        }
        try {
            fputcsv($handle, $headers, ',', '"', '');
            // The report opens in Excel, so a cell starting "=" is written as text; the import file is read by the app.
            foreach ($rows as $row) {
                $forExcel ? Csv::row($handle, array_values($row)) : fputcsv($handle, array_values($row), ',', '"', '');
            }
        } finally {
            fclose($handle);
        }
        chmod($file, 0600);
    };
    $write($folder.'/customers-for-import.csv', GoLivePreparation::IMPORT_HEADERS, $result['import'], false);
    $write($folder.'/go-live-reconciliation.csv', GoLivePreparation::REPORT_HEADERS, $result['report'], true);

    $s = $result['summary'];
    $this->table(['', 'Customers'], [
        ['In the workbook', $s['customers']],
        ['Opening reading moved to the latest bill\'s reading', $s['readings_moved']],
        ['  of which not read in '.$s['newest_month'], $s['not_read_in_newest_month']],
        ['Never billed in the sheet (reading kept, check on the meter)', $s['never_billed']],
        ['Opening balance agreed (sheet = bills − payments, within KES '.GoLivePreparation::BALANCE_TOLERANCE.')', $s['balances_agreed']],
        ['Opening balance left blank to decide on the checklist', $s['balances_to_decide']],
        ['With something to check (listed first in the report)', $s['to_check']],
    ]);
    $this->line('Agreed opening balances total KES '.Decimal::format((string) $s['arrears_total']).': type it as the control total on the go-live checklist.');
    if ($s['placeholder_addresses'] > 0) {
        $this->line($s['placeholder_addresses'].' addresses were "0" and are left blank.');
    }
    if ($s['rows_for_unknown_customers'] > 0) {
        $this->warn($s['rows_for_unknown_customers'].' bill or payment rows name a CustomerID not on the Customers sheet; they are left out.');
    }
    $this->info('Written to '.$folder.': customers-for-import.csv (upload on Import customers) and go-live-reconciliation.csv.');

    return 0;
})->purpose('Prepare the go-live customer import from the live billing workbook: latest readings, reconciled balances');

// The Google Sheet's bills and payments from before the app (DEPLOYMENT.md §17, "History from the Sheet"), to look back on:
// history:prepare on the computer holding the workbook, history:import on the server. No balance is touched.
Artisan::command('history:prepare {workbook : The live billing workbook (.xlsx)} {output : File to write (amounts by CustomerID, no names)}', function (SheetHistoryImport $import) {
    $workbook = $this->argument('workbook');
    $output = $this->argument('output');
    if (! is_string($workbook) || ! is_string($output)) {
        return 1;
    }
    if (! is_file($workbook) || ! is_readable($workbook)) {
        $this->error('No readable workbook at '.$workbook.'.');

        return 1;
    }
    try {
        $history = $import->read($workbook);
    } catch (Throwable $e) {
        $this->error('Could not read the workbook: '.$e->getMessage());

        return 1;
    }
    if (file_put_contents($output, json_encode($history, JSON_THROW_ON_ERROR)) === false) {
        $this->error('Could not write '.$output.'.');

        return 1;
    }
    chmod($output, 0600);
    $this->info(count($history['bills']).' bills and '.count($history['payments']).' payments written to '.$output.'. Next, on the server: php artisan history:import <file>');
    if ($history['skipped'] > 0) {
        $this->warn($history['skipped'].' rows had an amount but no customer, month or date, and were left out.');
    }

    return 0;
})->purpose('Take the bills and payments from before the app out of the live billing workbook');

Artisan::command('history:import {file : The file history:prepare wrote, or - for standard input} {--until=2026-12-24 : The app\'s first day; later payments, and bills from that month on, are the app\'s own} {--save : Save it (default: only show what would be saved)}', function (SheetHistoryImport $import) {
    $file = $this->argument('file');
    $until = $this->option('until');
    if (! is_string($file) || ! is_string($until)) {
        return 1;
    }
    try {
        $until = CarbonImmutable::createFromFormat('!Y-m-d', $until);
        $history = json_decode((string) file_get_contents($file === '-' ? 'php://stdin' : $file), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($history) || ! isset($history['bills'], $history['payments'])) {
            throw new RuntimeException('it was not written by history:prepare.');
        }
        $matched = $import->match($history, $until);
    } catch (Throwable $e) {
        $this->error('Could not read the file: '.$e->getMessage());

        return 1;
    }
    $total = fn (array $rows, string $column): string => 'KES '.Decimal::format(array_reduce($rows, fn (string $sum, array $row): string => Decimal::add($sum, $row[$column]), '0.00'));
    $this->table(['', 'Rows', 'Total'], [
        ['Bills', count($matched['bills']), $total($matched['bills'], 'total_charges')],
        ['  still owed when the app took over', count(array_filter($matched['bills'], fn (array $row): bool => $row['unpaid'] !== '0.00')), $total($matched['bills'], 'unpaid')],
        ['Payments', count($matched['payments']), $total($matched['payments'], 'amount')],
        ['  with a wrong year put right', $matched['corrected'], ''],
        ['Left out: already in the app', $matched['inApp'], ''],
        ['Left out: after the app started', $matched['later'], ''],
    ]);
    foreach ($matched['problems'] as $problem) {
        $this->warn($problem);
    }
    if ($matched['problems'] !== []) {
        $this->error('Nothing saved: put these right first.');

        return 1;
    }
    if (! $this->option('save')) {
        $this->info('Nothing saved yet. Run it again with --save.');

        return 0;
    }
    $import->save($matched);
    $this->info('Saved, in place of any history saved before. No balance changed.');

    return 0;
})->purpose('Save the bills and payments from before the app, to look back on (no balance changes)');

// The rest of the workbook (connection fees, texts sent, water off and on, meters changed), the same two steps. The
// file has names: some connection fees are of people who are not customers in the app.
Artisan::command('history:prepare-records {workbook : The live billing workbook (.xlsx)} {output : File to write; delete it when done}', function (SheetRecordsImport $import) {
    $workbook = $this->argument('workbook');
    $output = $this->argument('output');
    if (! is_string($workbook) || ! is_string($output) || ! is_file($workbook)) {
        $this->error('No readable workbook there.');

        return 1;
    }
    try {
        $records = $import->read($workbook);
        touch($output);
        chmod($output, 0600);
        file_put_contents($output, json_encode($records, JSON_THROW_ON_ERROR));
    } catch (Throwable $e) {
        $this->error('Could not read the workbook: '.$e->getMessage());

        return 1;
    }
    $this->info(count($records['fees']).' connection fees, '.count($records['messages']).' texts and '.count($records['events']).' events written to '.$output.'.');

    return 0;
})->purpose('Take the connection fees, texts and events from before the app out of the live billing workbook');

Artisan::command('history:import-records {file : The file history:prepare-records wrote, or - for standard input} {--save : Save it (default: only show what would be saved)}', function (SheetRecordsImport $import) {
    $file = $this->argument('file');
    if (! is_string($file)) {
        return 1;
    }
    try {
        $matched = $import->match($import->decode((string) file_get_contents($file === '-' ? 'php://stdin' : $file)));
    } catch (Throwable $e) {
        $this->error('Could not read the file: '.$e->getMessage());

        return 1;
    }
    $payments = array_merge(...array_column($matched['fees'], 'payments'));
    $this->table(['', 'Rows'], [
        ['Connection fees', count($matched['fees'])],
        ['  payments towards them', count($payments).' (KES '.Decimal::format(array_reduce($payments, fn (string $sum, array $row): string => Decimal::add($sum, $row['amount']), '0.00')).')'],
        ['Texts', count($matched['messages'])],
        ['Water off and on, meters changed', count($matched['events'])],
        ['Saved bills given their arrears, total due and paid', count($matched['bills'])],
    ]);
    array_map(fn (string $note) => $this->line($note), $matched['notes']);
    array_map(fn (string $problem) => $this->warn($problem), $matched['problems']);
    if ($matched['problems'] !== []) {
        $this->error('Nothing saved: put these right first.');

        return 1;
    }
    if (! $this->option('save')) {
        $this->info('Nothing saved yet. Run it again with --save.');

        return 0;
    }
    $import->save($matched);
    $this->info('Saved. No balance changed.');

    return 0;
})->purpose('Save the connection fees, texts and events from before the app, to look back on (no balance changes)');

// The app beside the Google Sheet while the two run side by side (DEPLOYMENT.md §17, "Running beside the Sheet"):
// customers:snapshot on the server, sheet:compare on the computer holding the workbook (it never goes to the server).
Artisan::command('customers:snapshot {--output= : File to write (default: standard output)}', function (AppSnapshot $snapshot) {
    $path = $this->option('output');
    $path = is_string($path) && $path !== '' ? $path : null;
    $stream = $path === null ? STDOUT : @fopen($path, 'wb');
    if ($stream === false) {
        $this->error('Cannot write to '.$path.'.');

        return 1;
    }
    $snapshot->write($stream);
    if ($path !== null) {
        fclose($stream);
        chmod($path, 0600);
        $this->info('Wrote the app\'s figures for each customer to '.$path.'. Compare them with: php artisan sheet:compare <workbook> --app='.$path);
    }

    return 0;
})->purpose('Each customer\'s balance, latest reading, meter, phone and status in the app, for sheet:compare');

Artisan::command('sheet:compare {workbook : The live billing workbook (.xlsx)} {--app= : An app snapshot from the server (customers:snapshot); default: this copy of the app} {--out= : Folder for the report (default: storage/app/private/sheet-compare/<time>)}', function (GoLivePreparation $preparation, SheetComparison $comparison, AppSnapshot $snapshot) {
    $workbook = $this->argument('workbook');
    if (! is_string($workbook) || ! is_file($workbook) || ! is_readable($workbook)) {
        $this->error('No readable workbook at '.(is_string($workbook) ? $workbook : '(none)').'.');

        return 1;
    }
    $appFile = $this->option('app');
    try {
        $sheet = $preparation->fromWorkbook($workbook);
        $app = is_string($appFile) && $appFile !== '' ? AppSnapshot::read($appFile) : $snapshot->rows();
    } catch (Throwable $e) {
        $this->error('Could not compare: '.$e->getMessage());

        return 1;
    }
    $result = $comparison->compare($sheet, $app);
    $out = $this->option('out');
    $folder = is_string($out) && $out !== '' ? $out : storage_path('app/private/sheet-compare/'.BusinessDate::now()->format('Ymd-His'));
    if (! is_dir($folder) && ! mkdir($folder, 0700, true)) {
        $this->error('Could not create '.$folder.'.');

        return 1;
    }
    $file = $folder.'/sheet-vs-app.csv';
    $handle = fopen($file, 'wb');
    if ($handle === false) {
        $this->error('Could not write '.$file.'.');

        return 1;
    }
    try {
        fputcsv($handle, SheetComparison::HEADERS, ',', '"', '');
        foreach ($result['differences'] as $row) {
            Csv::row($handle, array_values($row)); // opened in Excel: a cell starting "=" stays text
        }
    } finally {
        fclose($handle);
    }
    chmod($file, 0600);

    $s = $result['summary'];
    $this->table(['', 'Customers'], [
        ['In the Sheet', $s['customers_in_sheet']],
        ['In the app', $s['customers_in_app']],
        ['The same in both', $s['matching']],
        ...array_map(fn (string $kind, int $n): array => ['  '.$kind, $n], array_keys($s['by_kind']), array_values($s['by_kind'])),
    ]);
    $gap = Decimal::subtract($s['app_total'], $s['sheet_total']);
    $this->line('Owed in total: Sheet KES '.Decimal::format($s['sheet_total']).', app KES '.Decimal::format($s['app_total']).' (difference '.Decimal::format($gap).').');
    $result['differences'] === []
        ? $this->info('The Sheet and the app agree for every customer.')
        : $this->info('Each difference, with what to check: '.$file.' (it holds names and balances: keep it private).');

    return 0;
})->purpose('Compare the live billing workbook with the app customer by customer: balances, readings, meters, phones');

// Patterns across meters' months (swapped digits, sustained drops, steady climbs) with meter-patterns from
// belbur-aqua-rust, kept for the data health page. Runs before the nightly scan; optional (see config/data-health.php).
Artisan::command('meters:find-patterns', function (MeterPatternService $patterns) {
    if (! $patterns->installed()) {
        $this->info('meter-patterns is not installed at '.$patterns->binary().': nothing to do.');

        return 0;
    }
    Automation::run('meters:find-patterns', function () use ($patterns) {
        $kept = $patterns->run();
        $this->info($summary = 'Meter patterns: '.$kept.' '.($kept === 1 ? 'finding' : 'findings').'.');

        return $summary;
    });

    return 0;
})->purpose('Look through meters\' billing histories for swapped digits, sustained drops and steady climbs');

// Staff actions worth a look (readings lowered, credits, amounts under the approval limit, quick reversals, night
// changes) with audit-patterns from belbur-aqua-rust, kept for the data health page (administrators only). Runs before
// the nightly scan; optional (see config/data-health.php).
Artisan::command('audit:find-patterns', function (AuditPatternService $patterns) {
    if (! $patterns->installed()) {
        $this->info('audit-patterns is not installed at '.$patterns->binary().': nothing to do.');

        return 0;
    }
    Automation::run('audit:find-patterns', function () use ($patterns) {
        $kept = $patterns->run();
        $this->info($summary = 'Staff actions: '.$kept.' worth a look.');

        return $summary;
    });

    return 0;
})->purpose('Look across staff actions for patterns worth a look, for administrators');

// What staff did in the app over the last 90 days (user ids and roles only), for audit-patterns.
Artisan::command('audit:export-actions {--output= : File to write (default: standard output)}', function (StaffActionsExport $export) {
    $path = $this->option('output');
    $path = is_string($path) && $path !== '' ? $path : null;
    $stream = $path === null ? STDOUT : @fopen($path, 'wb');
    if ($stream === false) {
        $this->error('Cannot write to '.$path.'.');

        return 1;
    }
    $count = $export->write($stream);
    if ($path !== null) {
        fclose($stream);
        $this->info('Wrote the actions of '.$count.' staff to '.$path.'. Look through them with: audit-patterns '.$path);
    }

    return 0;
})->purpose('Export what staff did in the app over the last 90 days as JSON for audit-patterns');
Artisan::command('ledger:seal', function (LedgerSealService $ledger) {
    if (! $ledger->installed()) {
        $this->info('ledger-seal is not installed at '.$ledger->binary().': nothing sealed.');

        return 0;
    }
    Automation::run('ledger:seal', function () use ($ledger) {
        $day = $ledger->seal();
        $summary = $day === null ? 'Already sealed tonight.'
            : 'Ledger sealed: '.$day['fingerprint'].($day['chain_ok'] ? '' : ', the chain was REWRITTEN').', '.$day['findings'].' changed outside the app, texted to '.$day['texted'].'.';
        $this->info($summary);

        return $summary;
    });

    return 0;
})->purpose('Seal the money records (tamper-evident) and text tonight\'s fingerprint to staff');

// The customers each unmatched M-Pesa payment most likely belongs to (suggestions on the M-Pesa page) and customer
// records that are probably one person (data health), with fuzzy-match from belbur-aqua-rust. Hourly in office hours
// and once before the nightly scan; optional (see config/mpesa.php). Suggests only: nothing is assigned or merged.
Artisan::command('mpesa:find-likely-matches', function (FuzzyMatchService $fuzzy) {
    if (! $fuzzy->installed()) {
        $this->info('fuzzy-match is not installed at '.$fuzzy->binary().': nothing to do.');

        return 0;
    }
    Automation::run('mpesa:find-likely-matches', function () use ($fuzzy) {
        ['suggestions' => $payments, 'many_fit' => $crowded, 'duplicates' => $pairs] = $fuzzy->run() ?? ['suggestions' => 0, 'many_fit' => 0, 'duplicates' => 0];
        $this->info($summary = 'Likely matches: suggestions for '.$payments.' unmatched '.Str::plural('payment', $payments)
            .($crowded > 0 ? ' ('.$crowded.' more with too many customers to choose from)' : '')
            .', '.$pairs.' likely duplicate customer '.Str::plural('pair', $pairs).'.');

        return $summary;
    });

    return 0;
})->purpose('Suggest whose unmatched M-Pesa payments are, and find customer records that are probably one person');

// Bills and meter histories for belbur-aqua-rust's tools, from the command line.
Artisan::command('meters:export-history {--output= : File to write (default: standard output)}', function (MeterHistoryExport $export) {
    $path = $this->option('output');
    $path = is_string($path) && $path !== '' ? $path : null;
    $stream = $path === null ? STDOUT : @fopen($path, 'wb');
    if ($stream === false) {
        $this->error('Cannot write to '.$path.'.');

        return 1;
    }
    $count = $export->write($stream);
    if ($path !== null) {
        fclose($stream);
        $this->info('Wrote '.$count.' meters to '.$path.'. Look through them with: meter-patterns '.$path);
    }

    return 0;
})->purpose('Export every active meter\'s billing history as JSON for meter-patterns');

// A health score for every installed meter and the ones to replace first, with meter-health from belbur-aqua-rust,
// for Water network → Meters to replace first. Nightly; optional (see config/data-health.php).
Artisan::command('meters:health', function (MeterHealthService $health) {
    if (! $health->installed()) {
        $this->info('meter-health is not installed at '.$health->binary().': nothing to do.');

        return 0;
    }
    Automation::run('meters:health', function () use ($health) {
        $kept = $health->run() ?? ['scored' => 0, 'replace_first' => 0];
        $this->info($summary = 'Meter health: '.$kept['scored'].' '.Str::plural('meter', $kept['scored']).' scored, '.$kept['replace_first'].' to replace first.');

        return $summary;
    });

    return 0;
})->purpose('Look for signs of a fault in every installed meter (meter-health), for Meter health');

Artisan::command('meters:export-health {--output= : File to write (default: standard output)}', function (MeterHealthExport $export) {
    $path = $this->option('output');
    $path = is_string($path) && $path !== '' ? $path : null;
    $stream = $path === null ? STDOUT : @fopen($path, 'wb');
    if ($stream === false) {
        $this->error('Cannot write to '.$path.'.');

        return 1;
    }
    $count = $export->write($stream);
    if ($path !== null) {
        fclose($stream);
        $this->info('Wrote '.$count.' meters to '.$path.'. Score them with: meter-health '.$path);
    }

    return 0;
})->purpose('Export what the app knows about each installed meter\'s health as JSON for meter-health');

// Every bill worked out again by bill-checker from belbur-aqua-rust (months covered, due dates, tariffs and
// charges), kept for the data health page. Runs before the nightly scan; optional (see config/billing.php).
Artisan::command('billing:check', function (BillCheckService $checker) {
    if (! $checker->installed()) {
        $this->info('bill-checker is not installed at '.$checker->binary().': nothing to do.');

        return 0;
    }
    Automation::run('billing:check', function () use ($checker) {
        $kept = $checker->run();
        $this->info($summary = 'Bill check: '.$kept.' '.($kept === 1 ? 'finding' : 'findings').'.');

        return $summary;
    });

    return 0;
})->purpose('Have bill-checker work every bill out again and keep what it finds for the data health page');

// Every estimated reading worked out again by estimate-checker from belbur-aqua-rust (the premises, runs of
// estimates, days the water was off, the zone's month), kept for the data health page. Only reads; optional.
Artisan::command('billing:check-estimates', function (EstimateCheckService $checker) {
    if (! $checker->installed()) {
        $this->info('estimate-checker is not installed at '.$checker->binary().': nothing to do.');

        return 0;
    }
    Automation::run('billing:check-estimates', function () use ($checker) {
        $result = $checker->run() ?? ['checked' => 0, 'found' => 0, 'skipped' => 0];
        $this->info($summary = 'Estimate check: '.$result['checked'].' checked, '.$result['found'].' to look at, '.$result['skipped'].' changed since and not checked.');

        return $summary;
    });

    return 0;
})->purpose('Have estimate-checker work every estimated reading out again and keep what it finds for the data health page');

// Every customer's payments replayed by allocation-checker from belbur-aqua-rust: allocations whose history does not
// add up, anything that held more than it should, oldest-first steps the order would not have made. Only reads.
Artisan::command('billing:check-allocations', function (AllocationCheckService $checker) {
    if (! $checker->installed()) {
        $this->info('allocation-checker is not installed at '.$checker->binary().': nothing to do.');

        return 0;
    }
    Automation::run('billing:check-allocations', function () use ($checker) {
        $result = $checker->run() ?? ['customers' => 0, 'steps' => 0, 'found' => 0, 'skipped' => 0];
        $this->info($summary = 'Allocation check: '.$result['customers'].' customers, '.$result['steps'].' oldest-first steps, '.$result['found'].' to look at, '.$result['skipped'].' customers not checked.');

        return $summary;
    });

    return 0;
})->purpose('Have allocation-checker replay every customer\'s payments and keep what it finds for the data health page');

// The payments and allocations allocation-checker reads, to run it by hand: php artisan billing:export-allocations > allocations.json
Artisan::command('billing:export-allocations', function (AllocationCheckExport $export) {
    $stream = fopen('php://stdout', 'wb');
    if ($stream === false) {
        $this->error('Could not write to standard output.');

        return 1;
    }
    $export->write($stream);

    return 0;
})->purpose('Write the payments and allocations allocation-checker reads (ids and amounts, no names) to standard output');

// The history estimate-checker reads, to run it by hand: php artisan billing:export-estimates > estimates.json
Artisan::command('billing:export-estimates', function (EstimateCheckExport $export) {
    $stream = fopen('php://stdout', 'wb');
    if ($stream === false) {
        $this->error('Could not write to standard output.');

        return 1;
    }
    $export->write($stream);

    return 0;
})->purpose('Write the meter history estimate-checker reads (ids and readings, no names) to standard output');

// Data for a load test (belbur-aqua-rust, crates/load-test): meter agents with a known password and customers
// LT-0001… with a fitted meter, on a throwaway copy of the app. Refuses to run in production.
Artisan::command('loadtest:prepare {--agents=20 : Meter agents to make} {--customers=400 : Customers, each with a connection and a meter} {--password= : The agents\' password (12 characters or more)}', function () {
    if (app()->environment('production')) {
        $this->error('Not in production: a load test writes readings, bills and payments. Use a throwaway copy of the app.');

        return 1;
    }
    $password = $this->option('password');
    $agents = (int) $this->option('agents');
    $customers = (int) $this->option('customers');
    if (! is_string($password) || mb_strlen($password) < 12 || $agents < 1 || $agents > 99 || $customers < 1 || $customers > 9999) {
        $this->error('Give --password (12 characters or more); --agents 1–99 and --customers 1–9999.');

        return 1;
    }
    $admin = Staff::automatic();
    DB::transaction(function () use ($password, $agents, $customers, $admin) {
        for ($n = 1; $n <= $agents; $n++) {
            User::query()->updateOrCreate(['email' => sprintf('loadtest-agent-%02d@belbur.invalid', $n)], [
                'name' => sprintf('Load test agent %02d', $n), 'password' => Hash::make($password), 'role' => 'METER_AGENT', 'active' => true,
            ]);
        }
        if (TariffSchedule::query()->where('category', 'DOMESTIC')->whereNull('effective_to')->doesntExist()) {
            $tariff = TariffSchedule::query()->create(['name' => 'Load test', 'category' => 'DOMESTIC', 'effective_from' => '2020-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $admin->id]);
            $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
        }
        for ($n = 1; $n <= $customers; $n++) {
            // Payments name them LT-0001…: kept as their previous number, which M-Pesa matching still knows.
            $old = sprintf('LT-%04d', $n);
            if (Customer::query()->where('previous_customer_number', $old)->exists()) {
                continue;
            }
            // (previous_customer_number is not mass-assignable: set on purpose.)
            $customer = (new Customer)->forceFill(['customer_number' => CustomerNumber::next(), 'previous_customer_number' => $old,
                'name' => 'Load test customer '.$n, 'status' => 'ACTIVE', 'phone' => '0700000000']);
            $customer->save();
            $connection = Connection::query()->create(['connection_number' => 'LT-CON-'.$n, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2020-01-01']);
            MeterInstallation::query()->create(['connection_id' => $connection->id,
                'meter_id' => Meter::query()->create(['meter_number' => 'LT-M-'.$n, 'status' => 'INSTALLED'])->id,
                'installed_at' => '2020-01-01', 'initial_reading' => '0.0000', 'created_by' => $admin->id]);
        }
    });
    $this->info("Ready: {$agents} agents (loadtest-agent-01@belbur.invalid …) and {$customers} customers (LT-0001 …).");
    $this->line('For payments, the app needs MPESA_C2B_ENABLED=true, MPESA_CALLBACK_TOKEN (32+ characters) and MPESA_ALLOWED_IPS empty or including the load tester.');
    $this->line('Then: BELBUR_LOADTEST_PASSWORD=… BELBUR_MPESA_TOKEN=… load-test --host '.config('app.url').' --users '.($agents + 2).' --hatch-rate 4 --run-time 5m --report-file report.html');

    return 0;
})->purpose('Make meter agents and customers for a load test (never in production)');

// Who to call first among the customers due for disconnection, with the reasons (collection-priority from
// belbur-aqua-rust), before the morning's collections work. Optional (see config/billing.php).
Artisan::command('collections:prioritise', function (CollectionPriorityService $priorities) {
    if (! $priorities->installed()) {
        $this->info('collection-priority is not installed at '.$priorities->binary().': nothing to do.');

        return 0;
    }
    Automation::run('collections:prioritise', function () use ($priorities) {
        $scored = $priorities->run();
        $this->info($summary = 'Who to call first: '.$scored.' '.($scored === 1 ? 'customer' : 'customers').' ordered.');

        return $summary;
    });

    return 0;
})->purpose('Order the customers due for disconnection by who to call first, with the reasons');

// The month's bills ranked by what is at stake if they are wrong, with the reasons (bill-review from
// belbur-aqua-rust), for the billing run and Bill texts to approve: the office checks the riskiest texts first.
// Each morning, after month-end's estimates; also after Estimate all and from the billing run. Optional (see
// config/billing.php): without the binary, nothing changes.
Artisan::command('billing:review-bills {--month= : Billing month as YYYY-MM (default: the open month, and the one before while not closed)}', function (BillReviewService $reviews) {
    $month = $this->option('month');
    if (is_string($month) && $month !== '' && preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
        $this->error('--month must be a billing month such as 2026-10.');

        return 1;
    }
    if (! $reviews->installed()) {
        $this->info('bill-review is not installed at '.$reviews->binary().': nothing to do.');

        return 0;
    }
    $months = is_string($month) && $month !== '' ? [CarbonImmutable::parse($month.'-01')] : $reviews->openMonths();
    try {
        Automation::run('billing:review-bills', function () use ($reviews, $months) {
            $said = [];
            foreach ($months as $period) {
                $result = $reviews->run($period);
                $said[] = $period->format('F Y').': '.($result['reviewed'] ?? 0).' bills reviewed, '.($result['flagged'] ?? 0).' worth checking first';
            }
            $this->info($summary = 'Bill review: '.($said === [] ? 'no open month.' : implode('; ', $said).'.'));

            return $summary;
        });
    } catch (Throwable $failed) {
        // (Logged as a failed run for System health; the month's last good review stays on the pages.)
        report($failed);
        $this->error($failed->getMessage());

        return 1;
    }

    return 0;
})->purpose('Rank the month\'s bills by what is at stake if they are wrong, so the riskiest are checked before their texts go out');

Artisan::command('data-health:scan', function (DataHealthScanner $scanner) {
    $run = $scanner->request();
    if ($run->status !== 'QUEUED') {
        $this->warn('A data health scan is already running.');

        return 1;
    }
    Automation::run('data-health:scan', function () use ($scanner, $run) {
        $scanner->run($run);
        app(UrgentJobs::class)->sync($run->refresh());
        $this->info($summary = 'Data health scan finished: '.$run->results()->sum('finding_count').' findings.');

        return $summary;
    });

    return 0;
})->purpose('Run every data health check and store the results for the report');

// Bills and tariffs for the bill checker (belbur-aqua-rust, crates/bill-checker), which works every bill out again
// on its own and lists any whose charges BillingService would not have made. Identifiers only: no customer data.
Artisan::command('billing:export-for-check {period? : A billing month, such as 2026-11 (default: every bill)} {--output= : File to write (default: standard output)}', function (BillCheckExport $export) {
    $month = $this->argument('period');
    $period = null;
    if ($month !== null) {
        if (! is_string($month) || preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            $this->error('The period is a month written as YYYY-MM, such as 2026-11.');

            return 1;
        }
        $period = CarbonImmutable::createFromFormat('!Y-m', $month) ?: null;
    }
    $path = $this->option('output');
    $path = is_string($path) && $path !== '' ? $path : null;
    $stream = $path === null ? STDOUT : @fopen($path, 'wb');
    if ($stream === false) {
        $this->error('Cannot write to '.$path.'.');

        return 1;
    }
    $count = $export->write($stream, $period);
    if ($path !== null) {
        fclose($stream);
        $this->info('Wrote '.$count.' bills to '.$path.'. Check them with: bill-checker '.$path);
    }

    return 0;
})->purpose('Export bills and tariffs as JSON for the Rust bill checker');

// Settles unused payment credit against unpaid charges for accounts left unsettled by older
// versions of the app (see the "Credit not applied" integrity check). Lists them unless --apply.
Artisan::command('payments:apply-credit {--apply : Apply the credit; without it, only list the accounts}', function (CreditNotApplied $check, PaymentService $payments) {
    $accounts = DB::query()->fromSub($check->query(), 'f')->orderBy('record_id')->get();
    if ($accounts->isEmpty()) {
        $this->info('Every account already uses its credit.');

        return 0;
    }
    $this->table(['Customer', 'Credit and unpaid'], $accounts->map(fn ($row) => [$row->reference, $row->actual])->all());
    if (! $this->option('apply')) {
        $this->comment('Dry run: nothing changed. Re-run with --apply to settle these accounts oldest charge first.');

        return 0;
    }
    foreach ($accounts as $row) {
        // Same FIFO settlement and audit trail as a new payment; one transaction per customer.
        $payments->applyCustomerCredit(Customer::query()->whereKey($row->customer_id)->firstOrFail());
    }
    $this->info('Settled '.$accounts->count().' '.Str::plural('account', $accounts->count()).'.');

    return 0;
})->purpose('Apply unused payment credit to unpaid charges for accounts that missed it');

// Daily collection messages: one reminder per overdue bill, and a monthly warning to customers who
// meet the disconnection rule (config/billing.php → collections). Messages are only logged until an
// SMS provider is configured (config/sms.php).
Artisan::command('sms:collections', function (CollectionsWorklist $worklist, CustomerNotifications $notify) {
    Automation::run('sms:collections', function () use ($worklist, $notify) {
        $warnings = 0;
        $warned = [];
        foreach ($worklist->dueForDisconnection()->get() as $row) {
            $notify->disconnectionWarning(Customer::query()->whereKey($row->id)->firstOrFail(), (string) $row->overdue, CarbonImmutable::parse($row->since)->format('j M Y'));
            // (Only when warnings are on: switched off, these customers had no text at all before the field visit.)
            if (config('sms.send.disconnection_warning', true)) {
                $warned[(int) $row->id] = true;
                $warnings++;
            }
        }
        // A customer due for disconnection gets the warning only: a reminder the same morning for a different
        // amount ("KES 1,480.97 unpaid" beside "KES 1,248.00 overdue") contradicted it.
        $reminders = 0;
        foreach ($worklist->dueForReminder() as $row) {
            $bill = Bill::query()->with('connection:id,customer_id')->whereKey(data_get($row, 'id'))->firstOrFail();
            if (isset($warned[(int) $bill->connection->customer_id])) {
                continue;
            }
            if (config('sms.send.overdue_reminder', true)) {
                $notify->overdueReminder($bill, (string) data_get($row, 'outstanding'));
                $reminders++;
            }
        }
        $this->info($summary = "Queued {$reminders} overdue reminders and checked {$warnings} customers due for disconnection.");

        return $summary;
    });

    return 0;
})->purpose('Queue overdue reminders and disconnection warnings');

// Payment plans: mark completed or broken plans, and remind customers of instalments due in two days.
// Runs before the collection texts so a broken plan's customer is reminded the same morning.
Artisan::command('collections:review-plans', function (CollectionAgreementService $agreements, CollectionsWorklist $worklist) {
    Automation::run('collections:review-plans', function () use ($agreements, $worklist) {
        $result = $agreements->reviewAll();
        $reminded = $agreements->remindUpcoming();
        $this->info("Plans completed: {$result['completed']}, broken: {$result['broken']}. Instalment reminders: {$reminded}.");

        // Jobs for customers who paid or agreed a plan since being sent to the field are closed every morning too.
        $stale = $worklist->cancelStaleDisconnectionJobs();
        $this->info("Field-list disconnections no longer due: {$stale}.");

        // An approved reconnection can stop qualifying (a bill falls due, a charge is added): withdraw it
        // before a crew turns the water on for something the app will then refuse to record.
        $withdrawn = app(ReconnectionService::class)->withdrawAllIneligible(Staff::automatic());
        $this->info('Reconnection approvals withdrawn: '.$withdrawn.'.');

        return "Plans completed {$result['completed']}, broken {$result['broken']}; instalment reminders {$reminded}; field jobs closed {$stale}; approvals withdrawn {$withdrawn}.";
    });

    return 0;
})->purpose('Review payment plans, remind instalments and tidy disconnection jobs and approvals');

// Month-end on its own (Settings → Automation): estimate the meters still unread, then close the month once it is
// complete. Each step waits its own number of days after the reading day; 0 leaves it to the administrator.
Artisan::command('billing:month-end', function (EstimationService $estimates, BillingPeriodService $periods, BillingRun $run) {
    if (! Automation::enabled('billing:month-end')) {
        return 0;
    }
    Automation::run('billing:month-end', function () use ($estimates, $periods, $run) {
        $done = [];
        // The latest month whose reading round is done (from the reading day of the month after it).
        $month = BusinessDate::today()->startOfMonth()->subMonth();
        if (! ReadingRound::isDone($month)) {
            $month = $month->subMonth();
        }
        if ($periods->isClosed($month)) {
            $this->info($month->format('F Y').' is closed.');

            return $month->format('F Y').' is already closed.';
        }
        $since = (int) ReadingRound::doneFrom($month)->diffInDays(BusinessDate::today());
        $system = Staff::automatic();
        $estimateAfter = (int) config('billing.estimation.auto_after_days', 0);
        if ($estimateAfter > 0 && $since >= $estimateAfter && $run->summary($month, includeDisconnected: false)['missing_readings'] > 0) {
            $result = $estimates->estimateMissing($month, $system);
            $count = count($result['estimated']);
            // A meter that could not be estimated (the estimate limit, no history) must be read: a job each, so it is not
            // forgotten. One a meter while it is open (not another each month), and once a month at most: closed by
            // hand, it came back the next morning.
            // Not one meter read for the month and most of them waiting: the round was not done in the app, which is
            // one job, not one a meter (149 of them would have been raised on 28 January 2027).
            $roundDone = MeterReading::query()->where('reading_purpose', 'BILLING')->where('is_estimated', false)->whereDate('billing_period', $month->toDateString())->exists();
            $unread = count($result['skipped']);
            $wholeRound = ! $roundDone && $unread > 1 && $unread * 2 > Connection::query()->where('status', 'ACTIVE')->count();
            // A month that was over before the customers were imported was billed in the Sheet: only a meter unread for
            // months is asked for (on 28 December 2026 staff would have been told to read the meters for November).
            $imported = DB::table('customer_import_results')->min('created_at');
            $beforeApp = $imported !== null && CarbonImmutable::parse($month->addMonth()->toDateString(), BusinessDate::timezone())->lte(CarbonImmutable::parse((string) $imported, 'UTC'));
            $source = 'read-round:'.$month->format('Y-m');
            if ($wholeRound && ! $beforeApp && WorkOrder::query()->where('source', $source)->doesntExist()) {
                app(WorkOrderService::class)->raise($source, [
                    'type' => 'METER_CHECK', 'title' => 'Read the meters for '.$month->format('F'),
                    'description' => 'No meter was read in the app for '.$month->format('F Y').', and '.$unread.' could not be billed on estimates. Record the readings on the reading page. If that month was billed outside the app, close this job.',
                ], $system);
            }
            foreach ($wholeRound && ! $beforeApp ? [] : $result['skipped'] as $number => $why) {
                if (($connection = Connection::query()->where('connection_number', $number)->first()) === null) {
                    continue;
                }
                $source = 'read-required:'.$connection->id.':'.$month->format('Y-m');
                $lastRead = UrgentJobs::lastRead($connection->id);
                if ($beforeApp && ! UrgentJobs::longUnread($lastRead)) {
                    continue;
                }
                if (WorkOrder::query()->where('source', $source)->where(fn ($q) => $q->whereNull('outcome')->orWhere('outcome', '!=', UrgentJobs::READ))->exists() || WorkOrder::query()->open()->where('source', 'like', 'read-required:'.$connection->id.':%')->exists()) {
                    continue;
                }
                app(WorkOrderService::class)->raise($source, [
                    'type' => 'METER_CHECK', 'connection_id' => $connection->id,
                    'title' => 'Read this meter'.($lastRead !== null ? ': last read '.$lastRead->format('j M Y') : ' for '.$month->format('F')),
                    'description' => $month->format('F Y').' could not be billed on an estimate: '.$why.' Record a reading on the reading page; that closes this job.',
                ], $system);
            }
            ActivityLog::record('estimated automatically', null, [], $month->format('F Y').': '.$count.' '.Str::plural('meter', $count).' billed on estimates automatically'
                .($result['skipped'] ? '; '.count($result['skipped']).' left for a real reading' : '').'.');
            $this->info($done[] = "Estimated {$count}; skipped ".count($result['skipped']).'.');
        }
        $closeAfter = (int) config('billing.auto_close_after_days', 0);
        if ($closeAfter > 0 && $since >= $closeAfter) {
            $missing = $run->summary($month)['missing_readings'];
            $heldTexts = SmsMessage::query()->where('kind', 'bill_issued')->where('status', SmsMessage::HELD)
                ->where('subject_type', 'bill')->whereIn('subject_id', DB::table('bills')->whereDate('billing_period', $month->toDateString())->select('id'))->count();
            if ($missing === 0 && $heldTexts === 0) {
                $periods->close($month, $system);
                ActivityLog::record('closed automatically', null, [], $month->format('F Y').' closed automatically: every meter billed and every bill text sent.');
                $this->info($done[] = $month->format('F Y').' closed.');
            } else {
                $this->info($done[] = $month->format('F Y')." not closed: {$missing} unbilled, {$heldTexts} bill texts waiting.");
            }
        }

        return $done === [] ? 'Nothing due yet for '.$month->format('F Y').'.' : implode(' ', $done);
    });

    return 0;
})->purpose('Estimate unread meters and close the finished month, when switched on in Settings');

// Texts whose sending job was never created or was lost (the server stopped between saving the text and queueing
// it, a queue table restored from backup): still QUEUED a while later, they are queued again. Safe to repeat: the job
// claims the text QUEUED → SENDING in one update, so it is sent at most once. At most once every 6 hours per text,
// so a stopped worker does not pile up copies.
Artisan::command('sms:recover', function () {
    Automation::run('sms:recover', function () {
        $requeued = 0;
        SmsMessage::query()->where('status', SmsMessage::QUEUED)->whereNotNull('phone')->where('updated_at', '<', now()->subMinutes(15))
            ->orderBy('id')->limit(500)->pluck('id')->each(function ($id) use (&$requeued) {
                if (Cache::add('sms-requeued:'.$id, true, now()->addHours(6))) {
                    SendSms::dispatch((int) $id);
                    $requeued++;
                }
            });
        // Interruption notices whose job was lost after the interruption was saved (review item 11): only while the
        // notice still makes sense (not ended, begun under 12 hours ago, as Messenger checks too). Each customer's
        // notice is unique, so one already sent is never sent twice.
        $notices = 0;
        ServiceInterruption::query()->where('notify', true)->whereNull('notice_sent_at')->whereNull('ended_at')
            ->where('created_at', '<', now()->subMinutes(20))->where('starts_at', '>', now()->subHours(12))
            ->pluck('id')->each(function ($id) use (&$notices) {
                if (Cache::add('interruption-requeued:'.$id, true, now()->addHours(12))) {
                    SendInterruptionNotice::dispatch((int) $id, 'notice');
                    $notices++;
                }
            });
        // ... and "supply restored" notices, when staff chose to send one (kept on ending), within 12 hours.
        ServiceInterruption::query()->where('notify_restored', true)->whereNull('restored_sent_at')->whereNotNull('ended_at')
            ->where('updated_at', '<', now()->subMinutes(20))->whereRaw('COALESCE(called_off_at, ended_at) > ?', [now()->subHours(12)->format('Y-m-d H:i:sP')])
            ->pluck('id')->each(function ($id) use (&$notices) {
                if (Cache::add('restored-requeued:'.$id, true, now()->addHours(12))) {
                    SendInterruptionNotice::dispatch((int) $id, ServiceInterruption::query()->whereKey($id)->whereNotNull('called_off_at')->exists() ? 'called_off' : 'restored');
                    $notices++;
                }
            });
        // Data health scans and customer imports waiting with no job in the queue at all (the job was lost before it
        // was stored): queued again. One waiting behind a long import still has its job, so it is left alone; and
        // each claims its work in one conditional update, so a second copy never runs it twice.
        $other = 0;
        if (config('queue.default') === 'database') {
            $jobs = DB::table((string) config('queue.connections.database.table', 'jobs'));
            foreach ([[RunDataHealthScan::class, DataHealthRun::query()->where('status', DataHealthRun::QUEUED)],
                [RunCustomerImport::class, CustomerImportTask::query()->where('status', CustomerImportTask::QUEUED)]] as [$job, $waiting]) {
                if ((clone $jobs)->where('payload', 'like', '%'.class_basename($job).'%')->exists()) {
                    continue;
                }
                $waiting->where('created_at', '<', now()->subMinutes(30))->pluck('id')->each(function ($id) use ($job, &$other) {
                    if (Cache::add('requeued:'.class_basename($job).':'.$id, true, now()->addHours(6))) {
                        $job::dispatch(is_int($id) ? $id : (string) $id);
                        $other++;
                    }
                });
            }
        }
        $this->info($summary = "Stuck texts queued again: {$requeued}".($notices > 0 ? "; interruption notices: {$notices}" : '').($other > 0 ? "; scans and imports: {$other}" : '').'.');

        return $summary;
    });

    return 0;
})->purpose('Queue again texts whose sending job was lost');

// Texts that failed for a reason worth trying again (no SMS credit, a gateway fault): tried again each morning, before
// the reminders, by the same rules as Messages → "Try failed texts again" (never a number refused for good, nor one
// that may already have reached the customer; each is checked again before it goes).
// Whether texts really go out, and through which Africa's Talking account, without sending any (--send-test sends one
// to a staff test phone): run it after setting the account in .env (DEPLOYMENT.md, text messages). Exit 1 when texts
// cannot go out, or the test text did not.
Artisan::command('sms:check {--show-callbacks : Show the delivery-report and incoming-text addresses in full, secret included, to paste into the Africa\'s Talking dashboard} {--send-test= : Also send one short text to this staff test phone (one listed in SMS_TEST_NUMBERS)}', function (ConnectionCheck $check) {
    $ok = $check->run((bool) $this->option('show-callbacks'));
    $test = $this->option('send-test');
    $sent = null;
    if (is_string($test) && $test !== '') {
        // Only through an account that answered: otherwise the text could only fail, and say less than the check.
        $sent = $ok && $check->sendTest($test);
    }
    foreach ($check->lines as [$level, $what, $found]) {
        $this->line(sprintf('%s %-17s %s', ['ok' => '<info>✓</info>', 'warn' => '<comment>!</comment>', 'fail' => '<error>✗</error>'][$level], $what, OutputFormatter::escape($found)));
    }
    $this->newLine();
    match (true) {
        ! $ok => $this->error('Texts cannot go out through Africa\'s Talking yet. Nothing was sent.'),
        $sent === null => $this->info('Texts can go out. Nothing was sent.'),
        $sent => $this->info('Texts can go out. One test text was sent.'),
        default => $this->error('The account answers, but the test text did not go out (above).'),
    };

    return $ok && $sent !== false ? 0 : 1;
})->purpose('Check the Africa\'s Talking account and text-message settings without sending anything');

Artisan::command('sms:retry-failed', function (Messenger $messenger) {
    Automation::run('sms:retry-failed', function () use ($messenger) {
        // Not while sending is paused or the day's limit is reached: as the button, they would only be parked.
        if (($held = SendingControls::holdReason()) !== null) {
            return 'Not tried: '.$held;
        }
        $queued = $messenger->retryFailed();
        $this->info($summary = "Failed texts tried again: {$queued}".($messenger->skipped ? "; {$messenger->skipped} out of date, not sent" : '').'.');

        return $summary;
    });

    return 0;
})->purpose('Try again texts that failed for a reason worth retrying');

// Repeating maintenance (Jobs → Repeating jobs): each is raised as a job on its due date.
Artisan::command('jobs:recurring', function (RecurringJobService $recurring) {
    Automation::run('jobs:recurring', function () use ($recurring) {
        $this->info($summary = 'Repeating jobs raised: '.$recurring->raiseDue().'.');

        return $summary;
    });

    return 0;
})->purpose('Raise repeating maintenance jobs that are due');

// The morning summary: what the Today list holds, texted to the staff phones set in Settings → Automation, so the
// admin knows what is waiting without opening every page. Once a day per phone (the subject is unique).
Artisan::command('admin:digest', function (TodayChecklist $today) {
    $phones = PhoneNumber::list((string) config('monitoring.digest_phones', ''));
    if ($phones === []) {
        return 0;
    }
    Automation::run('admin:digest', function () use ($today, $phones) {
        $items = $today->items();
        $lines = array_map(fn (array $item) => '- '.Str::limit(rtrim(Str::before($item['text'], '. '), '.:'), 90), array_slice($items, 0, 8));
        $body = Messenger::plain($items === []
            ? 'Belbur Aqua, '.BusinessDate::today()->format('j M').': nothing needs your attention today.'
            // The link first: a long summary is cut from the end.
            : 'Belbur Aqua, '.BusinessDate::today()->format('j M').', needs attention ('.route('dashboard').'):'."\n".implode("\n", $lines)
                .(count($items) > 8 ? "\n".'and '.(count($items) - 8).' more' : ''));
        $queued = 0;
        foreach ($phones as $phone) {
            try {
                // (In its own savepoint: a duplicate aborts only that, not the work around it.)
                $message = DB::transaction(fn () => SmsMessage::query()->create(['kind' => 'system_alert', 'subject' => 'digest:'.BusinessDate::today()->toDateString().':'.$phone,
                    'phone' => $phone, 'body' => $body, 'status' => SmsMessage::QUEUED]));
            } catch (UniqueConstraintViolationException) {
                continue; // already sent today
            }
            SendSms::dispatch($message->id);
            $queued++;
        }
        $this->info($summary = 'Summary of '.count($items).' '.Str::plural('item', count($items)).' texted to '.$queued.' '.Str::plural('phone', $queued).'.');

        return $summary;
    });

    return 0;
})->purpose('Text staff a morning summary of what needs attention');

// Reconnections the system runs (billing.reconnection_automatic): catches any a payment's own run missed
// (a queue hiccup, a credit applied later, a fee paid off by an adjustment).
Artisan::command('reconnections:advance', function (ReconnectionService $reconnections) {
    if (! Automation::enabled('reconnections:advance')) {
        return 0;
    }
    Automation::run('reconnections:advance', function () use ($reconnections) {
        $requested = $approved = 0;
        foreach ($reconnections->automaticCandidates() as $customerId) {
            if (($customer = Customer::query()->find($customerId)) !== null) {
                $done = $reconnections->advanceAutomatically($customer);
                $requested += $done['requested'];
                $approved += $done['approved'];
            }
        }
        $this->info($summary = "Reconnections requested: {$requested}, approved: {$approved}.");

        return $summary;
    });

    return 0;
})->purpose('Move paid-up reconnections on: request, approve and raise the field job');

// Customers still due for disconnection some days after their warning go onto the field list. Being on it does not mean
// they were notified (owner, 26 Dec 2026): a phone that is off, no number, or warning texts switched off keep nobody
// off it, and the job says so. A command of
// its own, after the 09:00 warnings: run before them, a "7 days after the warning" job came on day 8; and the
// plan review must run before the warnings, or a broken plan's customer was warned a day late.
Artisan::command('collections:field-list', function (CollectionsWorklist $worklist) {
    $days = (int) config('billing.collections.auto_field_after_days', 0);
    if ($days > 0) {
        Automation::run('collections:field-list', function () use ($worklist, $days) {
            $system = Staff::automatic();
            $sent = 0;
            foreach ($worklist->dueForDisconnection()->get() as $row) {
                // Counted from the warning text; with warning texts switched off, from when the debt became due.
                $from = $row->warned_at ?? (config('sms.send.disconnection_warning', true) ? $row->unreachable_at : $row->since);
                // By business day, like the warning itself (to the minute, one sent in the evening came a day late).
                $fromDay = $from ? CarbonImmutable::parse((string) $from, (string) config('app.timezone'))->setTimezone(BusinessDate::timezone())->toDateString() : null;
                if ($row->connection_id && $fromDay !== null && $fromDay <= BusinessDate::today()->subDays($days)->toDateString()) {
                    $job = app(WorkOrderService::class)->raise('disconnection:'.$row->connection_id, [
                        'type' => 'DISCONNECTION', 'connection_id' => (int) $row->connection_id,
                        'title' => 'Disconnect for arrears ('.($row->warned_at ? 'warned '.CarbonImmutable::parse((string) $row->warned_at, (string) config('app.timezone'))->setTimezone(BusinessDate::timezone())->format('j M') : ($row->unreachable_at ? 'the warning text could not reach them' : 'no warning text sent').', overdue since '.CarbonImmutable::parse($row->since)->format('j M')).')',
                        'description' => 'Added automatically: KES '.Decimal::format((string) $row->overdue).' overdue since '.CarbonImmutable::parse($row->since)->format('j M Y').'. Record the disconnection once the water is off.',
                    ], $system);
                    $job->wasRecentlyCreated && $sent++;
                }
            }
            $this->info($summary = "Sent to the field list: {$sent}.");

            return $summary;
        });
    }

    return 0;
})->purpose('Put customers still due some days after their warning on the field list');

// The account automatic M-Pesa payments are recorded as. It cannot be signed in to (unknown password,
// undeliverable address) and is shown as "Automatic (system)" on payments and in the activity log.
Artisan::command('mpesa:system-user', function () {
    $user = Staff::automatic();
    $this->info('Automatic work is recorded as "'.$user->name.'" ('.$user->email.'). It is created on first use, so this command is optional.');

    return 0;
})->purpose('Create the account automatic M-Pesa payments are recorded as');

// Send a test email, to check the mail settings password-reset emails use (DEPLOYMENT.md, section 16).
Artisan::command('mail:test {to : The address to send the test email to}', function (string $to) {
    if (in_array(config('mail.default'), ['log', 'array'], true)) {
        $this->error('MAIL_MAILER is "'.config('mail.default').'": emails are only written to the log, never sent. Set the SMTP settings first.');

        return 1;
    }
    try {
        Mail::raw('This is a test email from '.config('app.name').'. Password reset emails will arrive the same way.', function ($message) use ($to) {
            $message->to($to)->subject(config('app.name').' test email');
        });
    } catch (Throwable $exception) {
        $this->error('Not sent: '.$exception->getMessage());

        return 1;
    }
    $this->info('Sent to '.$to.' through '.config('mail.default').'. Check the inbox (and the spam folder).');

    return 0;
})->purpose('Send a test email to check the mail settings');

// Register this server's payment notification URLs with Safaricom (needs the Daraja app credentials).
Artisan::command('mpesa:register-urls', function (DarajaClient $daraja) {
    $token = (string) config('mpesa.c2b.callback_token');
    if (strlen($token) < 32) {
        $this->error('Set MPESA_CALLBACK_TOKEN to a random secret of at least 32 characters first.');

        return 1;
    }
    $confirmation = route('mpesa.c2b.confirmation', ['token' => $token]);
    $validation = route('mpesa.c2b.validation', ['token' => $token]);
    $this->line('Registering '.$confirmation);
    $this->info(json_encode($daraja->registerC2bUrls($confirmation, $validation), JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Register the M-Pesa C2B callback URLs with Safaricom');

// What is ready and what is missing for KCB's automatic payments, and the address to give KCB. Changes nothing.
Artisan::command('kcb:check', function () {
    $problem = KcbSignature::problem();
    $this->line('Switched on (KCB_IPN_ENABLED): '.(config('kcb.enabled') ? 'yes' : 'no'));
    $this->line('Tills and accounts (KCB_ACCOUNTS): '.(implode(', ', (array) config('kcb.accounts', [])) ?: 'none'));
    $this->line('Matched payments: '.(config('mpesa.c2b.auto_record') ? 'recorded straight away' : 'wait for an administrator'));
    if (strlen((string) config('kcb.callback_token')) >= 32) {
        $this->line('Address to give KCB (keep it private): '.route('kcb.ipn', ['token' => config('kcb.callback_token')]));
    }
    if ($problem !== null) {
        $this->error('Not ready: '.$problem.'.');

        return 1;
    }
    $this->info('Ready to receive.');

    return 0;
})->purpose('Check the set-up for automatic payments through KCB');

// M-Pesa prompts with no result a few minutes after they were sent: ask Safaricom where each stands (the callback
// can be lost). Does nothing while prompts are off or none are waiting; only a run with prompts to ask about is logged.
Artisan::command('mpesa:check-prompts', function (PayPrompts $prompts) {
    if (! PayPrompts::available() || ! MpesaPrompt::query()->where('status', MpesaPrompt::PENDING)->exists()) {
        $this->info('No M-Pesa prompts waiting.');

        return 0;
    }
    $this->info(Automation::asSystem(fn () => 'Asked M-Pesa about '.$prompts->checkWaiting().' waiting prompt(s).'));

    return 0;
})->purpose('Ask M-Pesa about payment prompts that have had no answer');

Artisan::command('staff:reset-two-factor {email : The staff member\'s sign-in email}', function (string $email) {
    // For a lost phone with no recovery codes: they sign in with their password and set it up again.
    $user = User::query()->where('email', $email)->first();
    if ($user === null) {
        $this->error('No staff member signs in with '.$email.'.');

        return 1;
    }
    $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    $user->passkeys()->delete();
    ActivityLog::record('updated', $user, [], 'Two-factor sign-in and passkeys removed from the server (lost phone).');
    $this->info('Two-factor sign-in and passkeys removed for '.$user->name.'. They must set it up again at their next sign-in.');

    return 0;
})->purpose('Remove a staff member\'s two-factor sign-in and passkeys (lost phone, no recovery codes)');

Artisan::command('system:alert', function () {
    $problems = SystemHealth::problems();
    if ($problems === []) {
        $this->info('Nothing needs attention.');

        return 0;
    }
    $phones = PhoneNumber::list((string) config('monitoring.alert_phones', ''));
    if ($phones === []) {
        $this->warn('Problems found, but no staff phones for system alerts are set (Settings, Text messages).');

        return 0;
    }
    // Once a day for the same problems: a new problem texts again, the same one does not every hour.
    $keys = array_keys($problems);
    sort($keys);
    $batch = BusinessDate::today()->toDateString().':'.substr(md5(implode(',', $keys)), 0, 8);
    $body = Messenger::plain('Belbur Aqua needs attention, see '.route('admin.system.index').' - '.implode(' ', $problems));
    $sent = 0;
    $failed = [];
    foreach ($phones as $phone) {
        try {
            $message = DB::transaction(fn () => SmsMessage::query()->create(['kind' => 'system_alert', 'subject' => 'alert:'.$batch.':'.$phone,
                'phone' => $phone, 'body' => $body, 'status' => SmsMessage::QUEUED]));
        } catch (UniqueConstraintViolationException) {
            continue; // Already texted about these problems today.
        }
        // Sent right here, not through the queue: the queue worker may be the thing that stopped.
        SendSms::dispatchSync($message->id);
        $message->refresh();
        if (in_array($message->status, [SmsMessage::SENT, SmsMessage::UNCONFIRMED], true)) {
            $sent++;

            continue;
        }
        // Not sent (a gateway error, a retry that cannot wait here): free today's slot so the next hourly
        // check tries again, instead of reporting success and staying quiet for the rest of the day.
        SmsMessage::query()->whereKey($message->id)->update([
            'subject' => null, 'status' => $message->status === SmsMessage::QUEUED ? SmsMessage::FAILED : $message->status, 'updated_at' => now(),
        ]);
        $failed[] = $phone.': '.($message->error ?? $message->status);
    }
    $this->info($sent.' alert '.Str::plural('text', $sent).' sent.');
    foreach ($failed as $line) {
        $this->warn('Not sent to '.$line);
    }

    return 0;
})->purpose('Text the staff alert phones when something needs attention (errors, failed tasks, stopped worker)');

// Needs the Laravel scheduler on the server: * * * * * php artisan schedule:run
// Each overlap lock expires (minutes) in case a task is killed outright (out of memory): otherwise the lock
// lasts a day and the next run of that task is skipped.
Schedule::command('audit:find-patterns')->dailyAt('01:40')->timezone(BusinessDate::timezone())->withoutOverlapping(60);
// The day's money records sealed late, after the day's payments; before the 02:00 data health scan shows findings.
Schedule::command('ledger:seal')->dailyAt('23:30')->timezone(BusinessDate::timezone())->withoutOverlapping(60);

// Likely matches: hourly while the office works through today's payments (07:00-19:00; about 100 ms a run, and each
// run replaces the last in one transaction), and once before the 02:00 scan so its duplicate pairs are current.
// (Nightly only, today's payments never had suggestions: lead's decision, review of #65.)
Schedule::command('mpesa:find-likely-matches')->hourly()->between('07:00', '19:00')->timezone(BusinessDate::timezone())->withoutOverlapping(30);
Schedule::command('mpesa:find-likely-matches')->dailyAt('01:40')->timezone(BusinessDate::timezone())->withoutOverlapping(30);
Schedule::command('meters:health')->dailyAt('01:35')->timezone(BusinessDate::timezone())->withoutOverlapping(60);
Schedule::command('meters:find-patterns')->dailyAt('01:45')->timezone(BusinessDate::timezone())->withoutOverlapping(60);
Schedule::command('billing:check')->dailyAt('01:50')->timezone(BusinessDate::timezone())->withoutOverlapping(60);
Schedule::command('billing:check-estimates')->dailyAt('01:55')->timezone(BusinessDate::timezone())->withoutOverlapping(60);
Schedule::command('billing:check-allocations')->dailyAt('01:57')->timezone(BusinessDate::timezone())->withoutOverlapping(60);
Schedule::command('data-health:scan')->dailyAt('02:00')->timezone(BusinessDate::timezone())->withoutOverlapping(180);
// Plans first (a broken plan's customer is reminded the same morning), then the 09:00 texts, then the field
// list (counted from the warning: before the texts, a "7 days after the warning" job came on day 8).
Schedule::command('collections:prioritise')->dailyAt('08:15')->timezone(BusinessDate::timezone())->withoutOverlapping(60);
Schedule::command('collections:review-plans')->dailyAt('08:30')->timezone(BusinessDate::timezone())->withoutOverlapping(180);
Schedule::command('sms:retry-failed')->dailyAt('08:45')->timezone(BusinessDate::timezone())->withoutOverlapping(180);
Schedule::command('sms:recover')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('sms:collections')->dailyAt('09:00')->timezone(BusinessDate::timezone())->withoutOverlapping(180);
Schedule::command('jobs:recurring')->dailyAt('06:30')->timezone(BusinessDate::timezone())->withoutOverlapping(180);
Schedule::command('admin:digest')->dailyAt('07:30')->timezone(BusinessDate::timezone())->withoutOverlapping(180);
Schedule::command('billing:month-end')->dailyAt('06:00')->timezone(BusinessDate::timezone())->withoutOverlapping(180);
Schedule::command('billing:review-bills')->dailyAt('06:20')->timezone(BusinessDate::timezone())->withoutOverlapping(60);
Schedule::command('reconnections:advance')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('collections:field-list')->dailyAt('09:30')->timezone(BusinessDate::timezone())->withoutOverlapping(180);

// Knowing when something breaks (App\Support\SystemHealth): heartbeats from the scheduler and the queue
// worker, and a text to the staff alert phones (at most once a day for the same problems).
// Even in maintenance mode: a long deploy (backup, npm build) otherwise left the scheduler looking stopped and
// made deploy.sh's /up check fail after the site came back.
Schedule::call(fn () => SystemHealth::beat('scheduler'))->everyFiveMinutes()->name('scheduler-heartbeat')->evenInMaintenanceMode();
Schedule::job(new QueueHeartbeat)->everyFiveMinutes();
Schedule::command('system:alert')->hourly()->between('7:00', '21:00')->timezone(BusinessDate::timezone())->withoutOverlapping(50);

// Housekeeping: rows nothing else removes. The database cache deletes an expired key only when it is read
// again, and many keys never are (inbound text limits, early delivery reports, abandoned import plans).
Schedule::call(function () {
    DB::table((string) (config('cache.stores.database.table') ?: 'cache'))->where('expiration', '<', now()->getTimestamp())->delete();
    DB::table((string) (config('cache.stores.database.lock_table') ?: 'cache_locks'))->where('expiration', '<', now()->getTimestamp())->delete();
})->dailyAt('03:00')->timezone(BusinessDate::timezone())->name('prune-expired-cache')->withoutOverlapping(60);
Schedule::command('queue:prune-failed --hours=720')->dailyAt('03:10')->timezone(BusinessDate::timezone());
Schedule::command('auth:clear-resets')->dailyAt('03:15')->timezone(BusinessDate::timezone());
// Statement link openings older than 12 months (StatementLinks::VIEWS_KEPT_MONTHS): two rows for every opening otherwise.
Schedule::call(fn () => app(StatementLinks::class)->pruneViews())->dailyAt('03:20')->timezone(BusinessDate::timezone())
    ->name('prune-statement-link-views')->withoutOverlapping(60);

// Receipts anyone can check (App\Support\ReceiptSignature): a new signing key, printed for .env and never
// written anywhere by this command, so the secret only lives where the owner puts it.
Artisan::command('receipts:make-key', function () {
    $key = ReceiptSignature::makeKey();
    $current = ReceiptSignature::publicKey();
    $retired = array_values(array_filter(array_map('trim', explode(',', (string) config('billing.receipt_signing.retired_public_keys')))));
    $this->line('Put these lines in .env (keep RECEIPT_SIGNING_KEY secret: whoever has it can make receipts that check as genuine):');
    $this->newLine();
    $this->line('RECEIPT_SIGNING_KEY='.$key['secret']);
    if ($current !== null) {
        // Receipts already printed were signed with the current key: keep accepting it, or they all show "cannot confirm".
        $this->line('RECEIPT_RETIRED_PUBLIC_KEYS='.implode(',', array_unique([...$retired, $current])));
    }
    $this->newLine();
    $this->line('Then run php artisan config:cache (if the config is cached). The public key, shown on /verify and in System health:');
    $this->line($key['public'].' (key id '.ReceiptSignature::keyId($key['public']).')');
    if ($current !== null) {
        $this->warn('This replaces the key in use ('.ReceiptSignature::keyId($current).'). Only change it if the old one may have leaked or the owner asked.');
    }

    return 0;
})->purpose('Make a key for signing receipts (prints the .env lines; changes nothing)');
Schedule::command('mpesa:check-prompts')->everyTwoMinutes()->withoutOverlapping(10);
