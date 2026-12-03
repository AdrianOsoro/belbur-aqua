<?php

use App\Models\Customer;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Mpesa\StatementReconciliation;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// A statement held against what is recorded, both ways (StatementReconciliation, Payments → Check a statement).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => 'REC-1', 'name' => 'Recon Customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $this->pay = fn (string $amount, string $code, string $at, string $method = 'MPESA') => app(PaymentService::class)
        ->recordAndAllocate($this->customer, null, $amount, $method, Carbon::parse($at, 'Africa/Nairobi'), $this->admin, $code);
    $this->statement = function (array $rows): UploadedFile {
        $csv = "Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Other Party Info,A/C No.\n".implode("\n", $rows)."\n";

        return UploadedFile::fake()->createWithContent('statement.csv', $csv);
    };
});

it('finds what the statement shows but nobody recorded, and what was recorded but the statement never received', function () {
    ($this->pay)('600.00', 'QK00000001', '2026-11-02 08:15');   // on the statement: fine
    ($this->pay)('1000.00', 'QK00000002', '2026-11-03 09:00');  // statement says 900
    ($this->pay)('250.00', 'QK0000000Z', '2026-11-04 10:00');   // a code the statement never received
    ($this->pay)('300.00', 'QK00000005', '2026-11-05 11:00');   // M-Pesa reversed it
    ($this->pay)('70.00', 'QK00000099', '2026-10-20 10:00');    // before the statement's days: not judged
    ($this->pay)('40.00', 'CASH-1', '2026-11-04 12:00', 'CASH'); // cash: not on any M-Pesa statement
    ($this->pay)('55.00', 'QK00000007', '2026-11-04 12:30');
    DB::table('payments')->where('transaction_reference', 'QK00000007')->update(['transaction_reference' => null]); // older data
    MpesaTransaction::query()->create(['trans_id' => 'QK00000004', 'source' => 'STATEMENT', 'amount' => '80.00', 'paid_at' => '2026-11-04 07:30:00+00', 'status' => MpesaTransaction::IGNORED]);

    $report = app(StatementReconciliation::class)->reconcile(($this->statement)([
        'QK00000001,02-11-2026 08:15:00,Pay Bill Online,Completed,600.00,,2547****678 - A,REC-1',
        'QK00000002,03-11-2026 09:00:00,Pay Bill Online,Completed,900.00,,2547****678 - A,REC-1',
        'QK00000003,04-11-2026 10:00:00,Pay Bill Online,Completed,250.00,,2547****111 - NOBODY,9999',
        'QK00000004,04-11-2026 10:30:00,Pay Bill Online,Completed,80.00,,2547****222 - NOT OURS,',
        'QK00000005,05-11-2026 11:00:00,Pay Bill Online,Completed,300.00,,2547****678 - A,REC-1',
        'QK00000020,06-11-2026 12:00:00,Reversal for QK00000005,Completed,,-300.00,,',
    ]), $this->admin);

    expect($report)->toMatchArray(['from' => '2026-11-02', 'to' => '2026-11-05', 'statement_total' => '2130.00', 'statement_count' => 5])
        ->and(collect($report['not_on_statement'])->pluck('reference')->all())->toBe(['QK0000000Z'])
        ->and(collect($report['not_recorded'])->pluck('receipt')->all())->toBe(['QK00000003']) // QK00000004 was set aside
        ->and($report['amounts_differ'])->toHaveCount(1)
        ->and($report['amounts_differ'][0])->toMatchArray(['receipt' => 'QK00000002', 'statement' => '900.00', 'recorded' => '1000.00'])
        ->and(collect($report['reversed_but_recorded'])->pluck('receipt')->all())->toBe(['QK00000005'])
        ->and(collect($report['without_code'])->pluck('amount')->all())->toBe(['55.00'])
        // M-Pesa payments recorded on those days: 600 + 1000 + 250 + 300 + 55 (not the cash, not October's).
        ->and($report['recorded_total'])->toBe('2205.00');
    expect(Payment::query()->count())->toBe(7); // nothing changed
});

it('says when everything matches, adding up a receipt split between payments', function () {
    // One M-Pesa payment for two customers' meters, recorded as two payments.
    ($this->pay)('400.00', 'QK00000001', '2026-11-02 08:15');
    $neighbour = Customer::create(['customer_number' => 'REC-2', 'name' => 'Neighbour', 'status' => 'ACTIVE', 'phone' => '0712345679']);
    app(PaymentService::class)->recordAndAllocate($neighbour, null, '200.00', 'MPESA', Carbon::parse('2026-11-02 08:15', 'Africa/Nairobi'), $this->admin, 'QK00000001', allowRepeatedReference: true);

    $report = app(StatementReconciliation::class)->reconcile(($this->statement)([
        'QK00000001,02-11-2026 08:15:00,Pay Bill Online,Completed,600.00,,2547****678 - A,REC-1',
    ]), $this->admin);

    expect([$report['not_on_statement'], $report['not_recorded'], $report['amounts_differ'], $report['reversed_but_recorded']])->toBe([[], [], [], []]);
});

it('refuses a file that is not a statement, and anyone but an administrator', function () {
    expect(fn () => app(StatementReconciliation::class)->reconcile(UploadedFile::fake()->createWithContent('s.csv', "Name,Value\nA,1\n"), $this->admin))
        ->toThrow(ValidationException::class);
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    expect(fn () => app(StatementReconciliation::class)->reconcile(($this->statement)(['QK00000001,02-11-2026 08:15:00,x,Completed,1,,,']), $agent))
        ->toThrow(Exception::class);
    $this->actingAs($agent)->get(route('admin.payments.reconcile'))->assertForbidden();
});

it('shows the check on its page', function () {
    ($this->pay)('250.00', 'QK0000000Z', '2026-11-02 10:00');

    Livewire::actingAs($this->admin)->test('admin.payments.reconcile')
        ->set('statement', ($this->statement)(['QK00000001,02-11-2026 08:15:00,Pay Bill Online,Completed,600.00,,2547****678 - A,REC-1']))
        ->call('check')->assertHasNoErrors()
        ->assertSee('Recorded, but not on the statement (1)')
        ->assertSee('On the statement, not recorded (1)')
        ->assertSee('QK00000001');
});

it('uses the same report for every parser fixture in compare mode', function (string $path) {
    $binary = getenv('MPESA_RECONCILER_BINARY');
    if (! $binary || ! is_executable($binary)) {
        $this->markTestSkipped('Set MPESA_RECONCILER_BINARY to the built statement-reconciler.');
    }
    config(['mpesa.statement.reconciler_binary' => $binary]);
    $read = function (string $mode) use ($path) {
        config(['mpesa.statement.reconciliation' => $mode]);
        try {
            return app(StatementReconciliation::class)->reconcile(new UploadedFile($path, 'statement.csv', test: true), $this->admin);
        } catch (ValidationException $e) {
            return $e->errors();
        }
    };
    $php = $read('php');
    expect($read('compare'))->toBe($php)->and($read('rust'))->toBe($php);
    expect(DB::table('rust_comparisons')->where('tool', 'statement-reconciler')->pluck('agreed')->all())->toBe([true]);
})->with(fn () => glob(__DIR__.'/../Fixtures/mpesa-statements/*.csv'));

it('preserves the PHP report if the reconciler fails and records a comparison failure', function () {
    config(['mpesa.statement.reconciler_binary' => '/no-such-directory/statement-reconciler']);
    $file = ($this->statement)(['QK00000001,02-11-2026 08:15:00,x,Completed,0.05,,,']);
    $service = app(StatementReconciliation::class);
    $php = $service->reconcile($file, $this->admin);
    foreach (['compare', 'rust'] as $mode) {
        config(['mpesa.statement.reconciliation' => $mode]);
        expect($service->reconcile($file, $this->admin))->toBe($php);
    }
    expect(DB::table('rust_comparisons')->where('tool', 'statement-reconciler')->pluck('agreed')->all())->toBe([false]);
});

it('counts a shared credit once, keeps its source lines, and asks staff to check conflicting amounts and reversals', function () {
    $first = ($this->statement)([
        'QK00000001,02-11-2026 08:15:00,Pay Bill,Completed,10.50,,,',
        'QK00000002,02-11-2026 09:00:00,Pay Bill,Completed,20.30,,,',
        'QK00000003,02-11-2026 10:00:00,Pay Bill,Completed,4.00,,,',
    ]);
    $second = ($this->statement)([
        'QK00000002,02-11-2026 09:00:00,Pay Bill,Completed,20.31,,,',
        'QK00000001,02-11-2026 08:15:00,Pay Bill,Completed,10.50,,,',
        'QK00000020,03-11-2026 10:00:00,Reversal for QK00000003,Completed,,-4.00,,',
    ]);
    $service = app(StatementReconciliation::class);
    $result = $service->reconcilePair($first, $second, $this->admin);
    expect($result['statement_total'])->toBe('14.50')
        ->and($result['statement_count'])->toBe(2)
        ->and(array_column($result['overlaps'][0]['sources'], 'row'))->toBe([2, 3])
        ->and(array_column($result['review_receipts'], 'receipt'))->toBe(['QK00000002', 'QK00000003'])
        ->and($result['review_receipts'][0]['different_amounts'])->toBeTrue()
        ->and($result['review_receipts'][1]['reversal'])->toBeTrue();

    if (($binary = getenv('MPESA_RECONCILER_BINARY')) && is_executable($binary)) {
        config(['mpesa.statement.reconciliation' => 'compare', 'mpesa.statement.reconciler_binary' => $binary]);
        expect($service->reconcilePair($first, $second, $this->admin))->toBe($result);
        expect(DB::table('rust_comparisons')->where('tool', 'statement-reconciler')->value('agreed'))->toBeTrue();
    }
});

it('leaves payments from the gap between two statements outside the report', function () {
    ($this->pay)('50.00', 'QK00000002', '2026-11-05 10:00');
    $result = app(StatementReconciliation::class)->reconcilePair(
        ($this->statement)(['QK00000001,02-11-2026 08:15:00,Pay Bill,Completed,1.00,,,']),
        ($this->statement)(['QK00000003,10-11-2026 08:15:00,Pay Bill,Completed,3.00,,,']),
        $this->admin
    );
    expect($result['recorded_count'])->toBe(0)->and($result['not_on_statement'])->toBeEmpty();
});

it('agrees across all three modes for a mixed ledger, including payments matched outside the period or method', function () {
    $binary = getenv('MPESA_RECONCILER_BINARY');
    if (! $binary || ! is_executable($binary)) {
        $this->markTestSkipped('Set MPESA_RECONCILER_BINARY to the built statement-reconciler.');
    }
    config(['mpesa.statement.reconciler_binary' => $binary]);
    ($this->pay)('500.00', 'QK00000001', '2026-11-02 09:00');
    DB::table('payments')->where('transaction_reference', 'QK00000001')->update(['transaction_reference' => ' qk000 00001 ']);
    ($this->pay)('210.00', 'QK00000002', '2026-10-25 09:00'); // Matches by code, outside the total.
    ($this->pay)('88.00', 'QK00000003', '2026-11-02 10:00', 'BANK');
    ($this->pay)('19.75', 'QK00000004', '2026-11-03 10:00');
    ($this->pay)('51.00', 'QK00000005', '2026-11-03 11:00');
    ($this->pay)('15.00', 'QK00000006', '2026-11-03 12:00');
    DB::table('payments')->where('transaction_reference', 'QK00000006')->update(['transaction_reference' => 'manual note']);
    ($this->pay)('9.00', 'QK00000007', '2026-11-03 13:00');
    DB::table('payments')->where('transaction_reference', 'QK00000007')->update(['transaction_reference' => null]);
    ($this->pay)('60.00', 'QK00000008', '2026-10-15 11:00'); // Neither in period nor named.
    MpesaTransaction::query()->create(['trans_id' => 'QK00000009', 'source' => 'STATEMENT', 'amount' => '6.00', 'paid_at' => '2026-11-03 08:00:00+00', 'status' => MpesaTransaction::IGNORED]);
    $file = ($this->statement)([
        'QK00000001,02-11-2026 09:00:00,Pay Bill,Completed,500.00,,,',
        'QK00000002,02-11-2026 10:00:00,Pay Bill,Completed,210.00,,,',
        'QK00000003,02-11-2026 11:00:00,Pay Bill,Completed,88.00,,,',
        'QK00000004,03-11-2026 10:00:00,Pay Bill,Completed,19.74,,,',
        'QK00000005,03-11-2026 11:00:00,Pay Bill,Completed,51.00,,,',
        'QK00000009,03-11-2026 12:00:00,Pay Bill,Completed,6.00,,,',
        'QK0000000A,03-11-2026 13:00:00,Pay Bill,Completed,7.00,,,',
        'QK00000020,04-11-2026 09:00:00,Reversal for QK00000005,Completed,,-51.00,,',
    ]);
    $service = app(StatementReconciliation::class);
    config(['mpesa.statement.reconciliation' => 'php']);
    $php = $service->reconcile($file, $this->admin);
    expect($php['recorded_total'])->toBe('594.75')->and($php['recorded_count'])->toBe(5)
        ->and(array_column($php['not_on_statement'], 'reference'))->toBe(['MANUALNOTE'])
        ->and(array_column($php['not_recorded'], 'receipt'))->toBe(['QK0000000A'])
        ->and(array_column($php['amounts_differ'], 'receipt'))->toBe(['QK00000004'])
        ->and(array_column($php['reversed_but_recorded'], 'receipt'))->toBe(['QK00000005'])
        ->and(array_column($php['without_code'], 'amount'))->toBe(['9.00']);
    foreach (['compare', 'rust'] as $mode) {
        config(['mpesa.statement.reconciliation' => $mode]);
        expect($service->reconcile($file, $this->admin))->toBe($php);
    }
    expect(DB::table('rust_comparisons')->where('tool', 'statement-reconciler')->pluck('agreed')->all())->toBe([true]);
});

it('does not say everything matches when the only discrepancy is a payment without a code', function () {
    ($this->pay)('5.00', 'QK00000001', '2026-11-02 10:00');
    ($this->pay)('9.00', 'QK00000002', '2026-11-02 11:00');
    DB::table('payments')->where('transaction_reference', 'QK00000002')->update(['transaction_reference' => null]);
    Livewire::actingAs($this->admin)->test('admin.payments.reconcile')
        ->set('statement', ($this->statement)(['QK00000001,02-11-2026 10:00:00,Pay Bill,Completed,5.00,,,']))
        ->call('check')->assertHasNoErrors()->assertSee('M-Pesa payments without a code (1)')->assertDontSee('Everything matches');
});

it('shows both original rows for a shared receipt on the upload screen', function () {
    $line = 'QK00000001,02-11-2026 08:15:00,Pay Bill,Completed,5.00,,,';
    Livewire::actingAs($this->admin)->test('admin.payments.reconcile')
        ->set('statement', ($this->statement)([$line]))
        ->set('secondStatement', ($this->statement)(['QK00000002,03-11-2026 08:15:00,Pay Bill,Completed,4.00,,,', $line]))
        ->call('check')->assertHasNoErrors()->assertSee('Receipts counted once across both statements')
        ->assertSee('Statement 1, row 2')->assertSee('Statement 2, row 3');
});

it('shows every matching recorded payment beside the conflicting 900 and 901 on the upload screen', function () {
    $recorded = ($this->pay)('950.00', 'QK00000002', '2026-11-02 09:00');
    $neighbour = Customer::create(['customer_number' => 'REC-2', 'name' => 'Neighbour', 'status' => 'ACTIVE']);
    $other = app(PaymentService::class)->recordAndAllocate($neighbour, null, '2.50', 'BANK', Carbon::parse('2026-10-25 10:00', 'Africa/Nairobi'), $this->admin, 'QK00000002', allowRepeatedReference: true);
    $first = ($this->statement)(['QK00000002,02-11-2026 09:00:00,Pay Bill,Completed,900.00,,,']);
    $second = ($this->statement)(['QK00000002,02-11-2026 09:00:00,Pay Bill,Completed,901.00,,,']);
    $screen = Livewire::actingAs($this->admin)->test('admin.payments.reconcile')
        ->set('statement', $first)->set('secondStatement', $second)->call('check')->assertHasNoErrors()
        ->assertSeeHtmlInOrder(['Receipts to check', 'QK00000002', 'Statement 1, row 2 · money in', 'KES 900.00',
            'Statement 2, row 2 · money in', 'KES 901.00', 'Recorded payment', $recorded->payment_number, 'KES 950.00',
            $other->payment_number, 'KES 2.50']);
    $report = $screen->get('report');
    expect($report['statement_total'])->toBe('0.00')->and($report['recorded_total'])->toBe('950.00')
        ->and(array_column($report['review_receipts'][0]['recorded_payments'], 'payment_id'))->toBe([$recorded->id, $other->id])
        ->and($report['not_on_statement'])->toBe([])->and($report['not_recorded'])->toBe([]);
});

it('asks staff to check every copy when an identical shared credit occurs twice in one file', function () {
    $line = 'QK00000001,02-11-2026 08:15:00,Pay Bill,Completed,5.00,,,';
    $screen = Livewire::actingAs($this->admin)->test('admin.payments.reconcile')
        ->set('statement', ($this->statement)([$line, $line]))->set('secondStatement', ($this->statement)([$line]))
        ->call('check')->assertHasNoErrors()->assertSeeHtmlInOrder(['Receipts to check', 'Check the source rows',
            'Statement 1, row 2 · money in', 'Statement 1, row 3 · money in', 'Statement 2, row 2 · money in']);
    expect($screen->get('report.statement_total'))->toBe('5.00')->and($screen->get('report.statement_count'))->toBe(1);
});

it('checks both input files with the tool on a rejected pair and preserves the PHP validation message', function (string $position, bool $agree) {
    $message = $position === 'empty' ? 'The statement has no money received to check against.'
        : 'No table with a receipt number and an amount column was found. Export the Paybill statement as CSV from the M-Pesa portal.';
    $invalid = UploadedFile::fake()->createWithContent('invalid.csv', "Name,Value\nA,1\n");
    $valid = ($this->statement)(['QK00000001,02-11-2026 08:15:00,Pay Bill,Completed,5.00,,,']);
    [$first, $second] = match ($position) {
        'first' => [$invalid, $valid],
        'second' => [$valid, $invalid],
        default => [($this->statement)([]), ($this->statement)([])],
    };
    config(['mpesa.statement.reconciliation' => 'compare', 'mpesa.statement.reconciler_binary' => 'test-reconciler']);
    Process::fake(['*' => Process::result(errorOutput: ($agree ? $message : 'Different error')."\nusage:", exitCode: 2)]);
    expect(fn () => app(StatementReconciliation::class)->reconcilePair($first, $second, $this->admin))->toThrow(ValidationException::class, $message);
    Process::assertRan(fn ($process) => array_slice($process->command, 0, 5) === ['test-reconciler', '--json', '--pair', $first->getRealPath(), $second->getRealPath()]
        && json_decode($process->input, true)['format'] === 2);
    expect(DB::table('rust_comparisons')->where('tool', 'statement-reconciler')->pluck('agreed')->all())->toBe([$agree]);
})->with([['first', true], ['second', true], ['second', false], ['empty', true]]);

it('matches real file and row numbers across modes when both files have an unrecorded row three', function () {
    $binary = getenv('MPESA_RECONCILER_BINARY');
    if (! $binary || ! is_executable($binary)) {
        $this->markTestSkipped('Set MPESA_RECONCILER_BINARY to the built statement-reconciler.');
    }
    config(['mpesa.statement.reconciler_binary' => $binary, 'mpesa.statement.reconciliation' => 'php']);
    ($this->pay)('950.00', 'QK00000002', '2026-11-02 09:00');
    $first = ($this->statement)(['QK00000002,02-11-2026 09:00:00,x,Completed,900.00,,,',
        'QK00000003,02-11-2026 10:00:00,x,Completed,3.00,,Payer A,Account A']);
    $second = ($this->statement)(['QK00000002,02-11-2026 09:00:00,x,Completed,901.00,,,',
        'QK00000004,02-11-2026 11:00:00,x,Completed,4.00,,Payer B,Account B']);
    $service = app(StatementReconciliation::class);
    $php = $service->reconcilePair($first, $second, $this->admin);
    expect(array_column($php['not_recorded'], 'account', 'receipt'))->toBe(['QK00000003' => 'Account A', 'QK00000004' => 'Account B'])
        ->and(array_column($php['review_receipts'][0]['recorded_payments'], 'amount'))->toBe(['950.00']);
    foreach (['compare', 'rust'] as $mode) {
        config(['mpesa.statement.reconciliation' => $mode]);
        expect($service->reconcilePair($first, $second, $this->admin))->toBe($php);
    }
    expect(DB::table('rust_comparisons')->where('tool', 'statement-reconciler')->pluck('agreed')->all())->toBe([true]);
});
