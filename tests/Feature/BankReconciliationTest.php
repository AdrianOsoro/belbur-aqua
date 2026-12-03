<?php

use App\Bank\BankReconciliation;
use App\Bank\BankStatementReader;
use App\Models\BankStatementLine;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Queries\ReportWorkbooks;
use App\Services\BankStatementService;
use App\Services\CashDepositService;
use App\Services\ExpenseService;
use App\Services\PaymentService;
use App\Support\Decimal;
use App\Support\ReportXlsx;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Bank statement reconciliation (Financial reports → Bank statement): statements read exactly, refused when their
// balances do not add up, kept once however often imported, and held against deposits and bank payments.

const BANK_FIXTURES = __DIR__.'/../Fixtures/bank-statements/';

/** The lines every fixture holds (the same November in each bank's layout), oldest first: date, amount, balance. */
const BANK_FIXTURE_LINES = [
    ['2026-11-02', '12500.00', '62500.00'], ['2026-11-02', '-150.00', '62350.00'], ['2026-11-03', '-22.50', '62327.50'],
    ['2026-11-05', '3450.00', '65777.50'], ['2026-11-06', '-18000.00', '47777.50'], ['2026-11-09', '125000.55', '172778.05'],
    ['2026-11-30', '41.10', '172819.15'], ['2026-11-30', '-6.17', '172812.98'],
];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-02 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Office Admin']);
    $this->actingAs($this->admin);
    $this->service = app(BankStatementService::class);
    $this->account = $this->service->addAccount('Equity current account', 'equity', null, $this->admin);
    $this->upload = fn (string $name, string $csv): UploadedFile => UploadedFile::fake()->createWithContent($name, $csv);
    $this->fixture = fn (string $name): UploadedFile => UploadedFile::fake()->createWithContent($name.'.csv', (string) file_get_contents(BANK_FIXTURES.$name.'.csv'));
    // A statement in NCBA's layout (one signed amount): rows of [date, description, reference, amount], balances worked out.
    $this->statement = function (array $rows, string $opening = '100000.00'): UploadedFile {
        $csv = "Transaction Date,Value Date,Description,Reference,Amount,Balance\n";
        $balance = $opening;
        foreach ($rows as [$date, $description, $reference, $amount]) {
            $balance = Decimal::add($balance, $amount);
            $csv .= "{$date},{$date},{$description},{$reference},{$amount},{$balance}\n";
        }

        return UploadedFile::fake()->createWithContent('statement.csv', $csv);
    };
});

it('reads each bank\'s layout exactly', function (string $file, string $format) {
    $statement = app(BankStatementReader::class)->read(BANK_FIXTURES.$file.'.csv');

    expect($statement['format'])->toBe($format)
        ->and(array_map(fn (array $l): array => [$l['posted_on'], $l['amount'], $l['balance']], $statement['lines']))->toBe(BANK_FIXTURE_LINES)
        ->and($statement['opening'])->toBe('50000.00')->and($statement['closing'])->toBe('172812.98')
        ->and([$statement['from'], $statement['to']])->toBe(['2026-11-02', '2026-11-30'])
        ->and($statement['lines'][0]['description'])->toBe('CASH DEPOSIT SLIP 004512 BELBUR AQUA')
        ->and($statement['lines'][0]['reference'])->toBe('DEP004512');
})->with([
    'Equity' => ['equity', 'equity'],
    'KCB (a wrapped description, a closing balance line)' => ['kcb', 'kcb'],
    'Co-operative (money out written negative, a totals row)' => ['coop', 'coop'],
    'NCBA (one signed amount, CR balances, times)' => ['ncba', 'ncba'],
    'Family (newest first, semicolons)' => ['family', 'family'],
]);

it('keeps a wrapped description with its line', function () {
    $lines = app(BankStatementReader::class)->read(BANK_FIXTURES.'kcb.csv')['lines'];

    expect($lines[3]['description'])->toBe('RTGS FROM JANE WANJIKU ACC 10042 ATTN BELBUR WATER BILL')
        ->and($lines[0]['value_date'])->toBe('2026-11-03');
});

it('asks for the columns of a layout it does not know, keeps them for the account, then reads it exactly', function () {
    expect(fn () => $this->service->import($this->account, ($this->fixture)('generic'), $this->admin))
        ->toThrow(ValidationException::class, 'Choose its columns below');
    expect(app(BankStatementReader::class)->headerCandidates(BANK_FIXTURES.'generic.csv'))->toBe(['Txn Date', 'Details', 'Ref', 'Amount KES', 'Closing Bal']);

    $this->service->saveMapping($this->account, ['date' => 'Txn Date', 'description' => 'Details', 'reference' => 'Ref', 'amount' => 'Amount KES', 'balance' => 'Closing Bal'], $this->admin);
    $import = $this->service->import($this->account->fresh(), ($this->fixture)('generic'), $this->admin);

    expect($import->format)->toBe('custom')->and($import->lines_new)->toBe(8)
        ->and(BankStatementLine::query()->orderBy('posted_on')->orderBy('position')->get()->map(fn ($l) => [$l->posted_on->toDateString(), (string) $l->amount, (string) $l->balance])->all())->toBe(BANK_FIXTURE_LINES)
        ->and(BankStatementLine::query()->pluck('kind', 'reference')->all())->toMatchArray(['CHG2611021' => 'CHARGE', 'CHG2611031' => 'CHARGE', 'INT261130' => 'INTEREST', 'WHT261130' => 'CHARGE', 'CHQ000231' => 'DEBIT', 'DEP004512' => 'CREDIT']);
});

it('refuses a statement whose running balance does not add up, naming the line, and imports nothing', function () {
    $csv = str_replace('"65,777.50"', '"65,877.50"', (string) file_get_contents(BANK_FIXTURES.'equity.csv'));

    expect(fn () => $this->service->import($this->account, ($this->upload)('equity.csv', $csv), $this->admin))
        ->toThrow(ValidationException::class, 'Line 11 (5 Nov 2026): the balance is 65,877.50, but 62,327.50 plus 3,450.00 is 65,777.50.');
    expect(BankStatementLine::query()->count())->toBe(0);

    // A closing balance line that disagrees with the last line, and a stated opening balance that does not lead in.
    $kcb = str_replace(',,Closing Balance,,,,"172,812.98"', ',,Closing Balance,,,,"172,000.00"', (string) file_get_contents(BANK_FIXTURES.'kcb.csv'));
    expect(fn () => $this->service->import($this->account, ($this->upload)('kcb.csv', $kcb), $this->admin))->toThrow(ValidationException::class, 'closes at 172,000.00');
    $equity = str_replace('Opening Balance,,,,"50,000.00"', 'Opening Balance,,,,"49,000.00"', (string) file_get_contents(BANK_FIXTURES.'equity.csv'));
    expect(fn () => $this->service->import($this->account, ($this->upload)('equity.csv', $equity), $this->admin))->toThrow(ValidationException::class, 'Line 8 (2 Nov 2026)');
});

it('never counts a line twice when the same or an overlapping statement is imported again', function () {
    $first = $this->service->import($this->account, ($this->fixture)('equity'), $this->admin);
    // The same statement again, saved with Windows line endings.
    $again = $this->service->import($this->account, ($this->upload)('equity.csv', str_replace("\n", "\r\n", (string) file_get_contents(BANK_FIXTURES.'equity.csv'))), $this->admin);
    // Another export of the same account from 5 to 30 November, in another layout.
    $overlap = implode("\n", array_merge(
        ['Transaction Date,Value Date,Description,Reference,Amount,Balance', '04-Nov-2026,04-Nov-2026,Opening Balance,,,"62,327.50"'],
        array_slice(explode("\n", trim((string) file_get_contents(BANK_FIXTURES.'ncba.csv'))), 7),
        ['01-Dec-2026,01-Dec-2026,CASH DEPOSIT,DEP004530,"2,000.00","174,812.98 CR"'],
    ));
    $third = $this->service->import($this->account, ($this->upload)('ncba.csv', $overlap), $this->admin);

    expect([$first->lines_new, $again->lines_new, $third->lines_read, $third->lines_new])->toBe([8, 0, 6, 1])
        ->and(BankStatementLine::query()->count())->toBe(9)
        ->and(app(BankReconciliation::class)->period('2026-11-01', '2026-11-30')['totals']['statement_in'])->toBe('140991.65');
});

it('keeps two same-day deposits of the same amount with no reference apart, by their running balance', function () {
    $this->service->import($this->account, ($this->statement)([
        ['02-11-2026', 'CASH DEPOSIT', '', '1000.00'], ['02-11-2026', 'CASH DEPOSIT', '', '1000.00'],
    ]), $this->admin);

    expect(BankStatementLine::query()->count())->toBe(2);
});

it('sorts every deposit and bank payment into matched, to confirm, not on the statement and not recorded', function () {
    $customer = Customer::create(['customer_number' => 'BK-1', 'name' => 'Bank Customer', 'status' => 'ACTIVE']);
    $deposit = fn (string $day, string $amount, string $slip) => app(CashDepositService::class)->record(Carbon::parse($day), $amount, $slip, $this->admin, null, true);
    $pay = fn (string $at, string $amount, string $reference) => app(PaymentService::class)
        ->recordAndAllocate($customer, null, $amount, 'BANK', Carbon::parse($at, 'Africa/Nairobi'), $this->admin, $reference);
    $byReference = $deposit('2026-11-02', '12500', '004512');
    $byAmount = $deposit('2026-11-05', '7000', 'SLIP-77');
    $short = $deposit('2026-11-10', '5000', 'SLIP-80');           // the bank shows 4,800
    $late = $deposit('2026-11-12', '3000', 'SLIP-81');            // the same amount, but 8 days later
    $split = $deposit('2026-11-15', '10000', 'SLIP-90');          // banked as 6,000 and 4,000
    $tieA = $deposit('2026-11-24', '2500', 'SLIP-G1');            // two deposits, one line
    $tieB = $deposit('2026-11-25', '2500', 'SLIP-G2');
    $uncovered = $deposit('2026-11-29', '900', 'SLIP-99');        // the statement ends the next day
    $paidByReference = $pay('2026-11-05 10:00', '3450', 'FT26309ABC12');
    $paidOtherReference = $pay('2026-11-18 10:00', '2000', 'TRX-1');
    $category = app(ExpenseService::class)->addCategory('Bank charges', $this->admin);
    app(ExpenseService::class)->record(Carbon::parse('2026-11-30'), $category->id, '150', 'BANK', [], $this->admin);

    $this->service->import($this->account, ($this->statement)([
        ['03-11-2026', 'CASH DEPOSIT SLIP 4512', '', '12500.00'],
        ['05-11-2026', 'RTGS JANE WANJIKU', 'FT26309ABC12', '3450.00'],
        ['06-11-2026', 'CASH DEPOSIT', '', '7000.00'],
        ['10-11-2026', 'CASH DEPOSIT', '', '4800.00'],
        ['15-11-2026', 'CASH DEPOSIT', '', '6000.00'],
        ['16-11-2026', 'CASH DEPOSIT', '', '4000.00'],
        ['18-11-2026', 'DIRECT DEPOSIT', 'ZZ99', '2000.00'],
        ['20-11-2026', 'CASH DEPOSIT', '', '3000.00'],
        ['22-11-2026', 'RTGS FROM PETER OTIENO', 'FT26326XYZ', '1500.00'],
        ['25-11-2026', 'CASH DEPOSIT', '', '2500.00'],
        ['25-11-2026', 'PAYMENT TO SUPPLIER', 'CHQ231', '-18000.00'],
        ['30-11-2026', 'LEDGER FEE', '', '-150.00'],
        ['30-11-2026', 'EXCISE DUTY', '', '-22.50'],
        ['30-11-2026', 'INTEREST CREDIT', '', '41.10'],
    ]), $this->admin);

    $report = app(BankReconciliation::class)->period('2026-11-01', '2026-11-30');
    $pairs = fn (string $key): array => collect($report[$key])->map(fn (array $p): array => [$p['item']['type'].':'.$p['item']['id'], $p['line']['amount'], $p['how']])->sortBy(0)->values()->all();
    $missing = collect($report['not_on_statement'])->keyBy('id');

    expect($pairs('matched'))->toBe(collect([
        ['deposit:'.$byReference, '12500.00', 'reference'], ['deposit:'.$byAmount, '7000.00', 'amount and date'], ['payment:'.$paidByReference->id, '3450.00', 'reference'],
    ])->sortBy(0)->values()->all())
        ->and($pairs('suggested'))->toBe(collect([['deposit:'.$tieB, '2500.00', 'suggested'], ['payment:'.$paidOtherReference->id, '2000.00', 'suggested']])->sortBy(0)->values()->all())
        // Near misses are never matched, only pointed to.
        ->and($missing->keys()->sort()->values()->all())->toBe(collect([$short, $late, $split, $tieA])->sort()->values()->all())
        ->and($missing[$short]['near']['note'])->toBe('A line KES 200.00 less on 10 Nov')
        ->and($missing[$late]['near']['note'])->toBe('A line of the same amount 8 days away (20 Nov)')
        ->and(collect($missing[$split]['split'])->pluck('amount')->all())->toBe(['6000.00', '4000.00'])
        ->and($missing[$tieA]['near'])->toBeNull()
        ->and(collect($report['not_covered'])->pluck('id')->all())->toBe([$uncovered])
        ->and(collect($report['not_recorded'])->pluck('amount')->all())->toBe(['4800.00', '6000.00', '4000.00', '3000.00', '1500.00'])
        ->and(collect($report['not_recorded'])->where('split_of', '!==', null)->pluck('amount')->all())->toBe(['6000.00', '4000.00'])
        ->and(collect($report['charges'])->map(fn (array $l) => [$l['amount'], $l['expense']['label'] ?? null])->all())->toBe([['-150.00', 'Bank charges'], ['-22.50', null]])
        ->and(collect($report['interest'])->pluck('amount')->all())->toBe(['41.10'])
        ->and(collect($report['other_out'])->pluck('amount')->all())->toBe(['-18000.00']);

    // The totals tie out, both sides.
    $t = $report['totals'];
    $sum = fn (string ...$keys): string => array_reduce($keys, fn (string $s, string $k): string => Decimal::add($s, $t[$k]), '0.00');
    expect($t['statement_in'])->toBe('46791.10')->and($sum('matched_in', 'suggested_in', 'not_recorded_in', 'interest_in'))->toBe($t['statement_in'])
        ->and($t['recorded'])->toBe('48850.00')->and($sum('matched_recorded', 'suggested_recorded', 'not_on_statement', 'not_covered'))->toBe($t['recorded'])
        ->and($report['accounts'][0])->toMatchArray(['opening' => '100000.00', 'closing' => '128618.60', 'money_in' => '46791.10', 'money_out' => '18172.50', 'gaps' => []]);

    // Staff confirm the suggestion; a different amount is never confirmed.
    $line = BankStatementLine::query()->where('reference', 'ZZ99')->sole();
    $this->service->confirm($line->id, 'payment', $paidOtherReference->id, $this->admin);
    $shortLine = BankStatementLine::query()->where('amount', '4800.00')->sole();
    expect(fn () => $this->service->confirm($shortLine->id, 'deposit', $short, $this->admin))->toThrow(ValidationException::class, 'only the same amount can be matched');
    $after = app(BankReconciliation::class)->period('2026-11-01', '2026-11-30');
    expect(collect($after['matched'])->firstWhere('line.id', $line->id)['how'])->toBe('confirmed');
});

it('records money nobody recorded as the customer\'s bank payment, through the payment service', function () {
    $customer = Customer::create(['customer_number' => 'BK-2', 'name' => 'Direct Payer', 'status' => 'ACTIVE']);
    $this->service->import($this->account, ($this->statement)([['22-11-2026', 'RTGS FROM PETER OTIENO', 'FT26326XYZ', '1500.00']]), $this->admin);
    $line = BankStatementLine::query()->sole();

    $payment = $this->service->recordPayment($line->id, $this->service->customer('bk-2'), 'FT26326XYZ', $this->admin);

    expect($payment->only(['method', 'transaction_reference', 'customer_id']))->toBe(['method' => 'BANK', 'transaction_reference' => 'FT26326XYZ', 'customer_id' => $customer->id])
        ->and((string) $payment->amount)->toBe('1500.00')
        ->and($payment->paid_at->timezone('Africa/Nairobi')->format('Y-m-d H:i'))->toBe('2026-11-22 12:00')
        ->and($line->fresh()->payment_id)->toBe($payment->id)
        ->and(collect(app(BankReconciliation::class)->period('2026-11-01', '2026-11-30')['matched'])->pluck('how')->all())->toBe(['confirmed']);
    // Once recorded, the line cannot be recorded again.
    expect(fn () => $this->service->recordPayment($line->id, $customer, 'FT26326XYZ', $this->admin))->toThrow(ValidationException::class, 'already matched');
    expect(Payment::query()->count())->toBe(1);
});

it('imports, shows the reconciliation and exports it from the finance page, for administrators only', function () {
    app(CashDepositService::class)->record(Carbon::parse('2026-11-02'), '12500', '004512', $this->admin, null, true);

    Livewire::test('admin.reports.bank-statement')
        ->set('statement', ($this->fixture)('equity'))->call('import')->assertHasNoErrors()
        ->assertSet('month', '2026-11')
        ->assertSee('Bank charges')->assertSee('INTEREST CREDIT')->assertSee('RTGS FROM JANE WANJIKU ACC 10042')
        ->call('exportCsv')->assertFileDownloaded('bank-reconciliation-2026-11.csv');

    Livewire::test('admin.reports.bank-statement')
        ->set('statement', ($this->fixture)('generic'))->call('import')->assertHasErrors('statement')
        ->assertSet('headers', ['Txn Date', 'Details', 'Ref', 'Amount KES', 'Closing Bal']);

    $this->get(route('admin.reports.finance', ['tab' => 'bank']))->assertOk()->assertSee('Bank statement');
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.reports.finance', ['tab' => 'bank']))->assertForbidden();
});

it('records an unknown credit from the page after asking to confirm', function () {
    Customer::create(['customer_number' => 'BK-3', 'name' => 'Page Payer', 'status' => 'ACTIVE']);
    $this->service->import($this->account, ($this->statement)([['22-11-2026', 'RTGS FROM PAGE PAYER', 'FT1', '800.00']]), $this->admin);
    $line = BankStatementLine::query()->sole();

    Livewire::test('admin.reports.bank-statement')->set('month', '2026-11')
        ->call('startRecording', $line->id)->set('customerNumber', 'NOPE')->call('reviewPayment')->assertHasErrors('customerNumber')
        ->set('customerNumber', 'BK-3')->call('reviewPayment')->assertHasNoErrors()
        ->assertSee('as a bank payment by BK-3 Page Payer')
        ->call('recordPayment')->assertHasNoErrors();

    expect($line->fresh()->payment_id)->not->toBeNull();
});

it('confirms a suggested match from the page and takes it back', function () {
    $customer = Customer::create(['customer_number' => 'BK-4', 'name' => 'Transfer Payer', 'status' => 'ACTIVE']);
    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '2000', 'BANK', Carbon::parse('2026-11-18 10:00', 'Africa/Nairobi'), $this->admin, 'TRX-9');
    $this->service->import($this->account, ($this->statement)([['18-11-2026', 'DIRECT DEPOSIT', 'ZZ99', '2000.00']]), $this->admin);
    $line = BankStatementLine::query()->sole();

    Livewire::test('admin.reports.bank-statement')->set('month', '2026-11')->assertSee('To confirm (1)')
        ->call('confirmMatch', $line->id, 'payment', $payment->id)->assertHasNoErrors()->assertDontSee('To confirm (1)')->assertSee('Take back')
        ->call('unconfirm', $line->id)->assertSee('To confirm (1)');

    expect($line->fresh()->payment_id)->toBeNull();
});

it('offers the CSV\'s rows as an Excel workbook', function () {
    app(CashDepositService::class)->record(Carbon::parse('2026-11-02'), '12500', '004512', $this->admin, null, true);
    app(CashDepositService::class)->record(Carbon::parse('2026-11-12'), '800', 'SLIP-5', $this->admin, null, true);
    $this->service->import($this->account, ($this->fixture)('equity'), $this->admin);
    $report = app(BankReconciliation::class)->period('2026-11-01', '2026-11-30');
    $spec = app(ReportWorkbooks::class)->bankReconciliation($report);
    $page = Livewire::test('admin.reports.bank-statement')->set('month', '2026-11');
    $content = base64_decode((string) data_get($page->call('exportCsv')->effects, 'download.content'));
    $csv = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), array_slice(array_values(array_filter(explode("\n", $content))), 1));

    expect(array_map(fn (array $row): array => array_map(fn ($v) => $v === '' ? null : $v, $row), $csv))->toBe($spec['sheets'][0]['rows'])
        ->and(count($spec['sheets'][0]['columns']))->toBe(count(BankReconciliation::EXPORT_COLUMNS))
        ->and(collect($spec['sheets'][0]['rows'])->pluck(0)->unique()->values()->all())->toBe(['Recorded, not on the statement', 'On the statement, not recorded', 'Matched', 'Bank charges', 'Interest', 'Other money out']);

    $binary = getenv('REPORT_XLSX_BINARY');
    if (! is_string($binary) || ! is_executable($binary)) {
        $this->markTestSkipped('REPORT_XLSX_BINARY is not set to a built report-xlsx.');
    }
    config(['billing.report_xlsx_binary' => $binary]);
    expect(ReportXlsx::workbook(ReportXlsx::spec($spec, $this->admin)))->toStartWith("PK\x03\x04");
    Livewire::test('admin.reports.bank-statement')->set('month', '2026-11')->assertSee('Download Excel')
        ->call('exportExcel')->assertFileDownloaded('bank-reconciliation-2026-11.xlsx');
});
