<?php

use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PlantLogEntry;
use App\Models\User;
use App\Queries\MoneyFlow;
use App\Services\ExpenseService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\PlantLogService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-19 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Admin One']);
    $this->actingAs($this->admin);
    $this->expenses = app(ExpenseService::class);
    $this->electricity = ExpenseCategory::query()->where('plant_measure', 'POWER_COST')->sole();
});

it('starts with the plant log running-cost categories', function () {
    expect(ExpenseCategory::query()->orderBy('name')->pluck('name')->all())
        ->toBe(['Chlorine and chemicals', 'Electricity', 'Generator fuel', 'Repairs and parts']);
});

it('records an expense from one administrator, with no second approval', function () {
    $expense = $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '12,000', 'MPESA',
        ['payee' => ' KPLC tokens ', 'reference' => 'TKJ4XQ81LM', 'notes' => 'Borehole meter'], $this->admin);

    expect($expense->amount)->toBe('12000.00')->and($expense->paid_by)->toBe('MPESA')->and($expense->payee)->toBe('KPLC tokens')
        ->and($expense->recorded_by)->toBe($this->admin->id)->and($expense->cancelled_at)->toBeNull();
});

it('refuses an expense that cannot be right', function (array $input, string $field) {
    $input += ['date' => '2026-11-18', 'category' => null, 'amount' => '500', 'paidBy' => 'CASH'];
    $category = $input['category'] === 'hidden'
        ? ExpenseCategory::query()->create(['name' => 'Old thing', 'active' => false])->id
        : $this->electricity->id;

    try {
        $this->expenses->record(Carbon::parse($input['date']), $category, $input['amount'], $input['paidBy'], [], $this->admin);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
    }
    expect(Expense::query()->count())->toBe(0);
})->with([
    'zero' => [['amount' => '0'], 'amount'],
    'words' => [['amount' => 'twelve'], 'amount'],
    'tomorrow' => [['date' => '2026-11-20'], 'spentOn'],
    'a year typed wrong' => [['date' => '2016-11-18'], 'spentOn'],
    'no way of paying' => [['paidBy' => 'CHEQUE'], 'paidBy'],
    'a hidden category' => [['category' => 'hidden'], 'categoryId'],
]);

it('refuses the same expense twice within a few minutes', function () {
    $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '500', 'CASH', ['payee' => 'KPLC'], $this->admin);

    expect(fn () => $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '500', 'CASH', ['payee' => 'KPLC'], $this->admin))
        ->toThrow(ValidationException::class, 'recorded a moment ago');
    // A different payee is a different expense.
    $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '500', 'CASH', ['payee' => 'Fundi'], $this->admin);
    expect(Expense::query()->count())->toBe(2);
});

it('keeps expenses to administrators', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    expect(fn () => $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '500', 'CASH', [], $agent))->toThrow(AuthorizationException::class);
    $this->actingAs($agent)->get(route('admin.expenses.index'))->assertForbidden();
    $this->actingAs($agent)->get(route('admin.money-flow'))->assertForbidden();
    $this->actingAs($agent)->get(route('admin.money-flow.print', '2026-11'))->assertForbidden();
});

it('records a plant log cost as an expense once, and counts cancelled expenses out of the running costs', function () {
    $plant = app(PlantLogService::class);
    $entry = $plant->record(Carbon::parse('2026-11-02'), 'POWER_COST', '12000', $this->admin, null, 'Tokens');
    $plant->record(Carbon::parse('2026-11-02'), 'PUMP_HOURS', '180', $this->admin);
    $plant->record(Carbon::parse('2026-11-03'), 'FUEL_COST', '0', $this->admin);

    $expense = Expense::query()->sole();
    expect($expense->plant_log_entry_id)->toBe($entry->id)->and($expense->expense_category_id)->toBe($this->electricity->id)
        ->and($expense->amount)->toBe('12000.00')->and($expense->paid_by)->toBeNull()->and($expense->notes)->toBe('Tokens');

    // Running costs also count electricity recorded on the Expenses page, but not other kinds of spending.
    $salaries = $this->expenses->addCategory('Salaries', $this->admin);
    $this->expenses->record(Carbon::parse('2026-11-10'), $this->electricity->id, '3000', 'CASH', [], $this->admin);
    $this->expenses->record(Carbon::parse('2026-11-10'), $salaries->id, '75000', 'BANK', [], $this->admin);
    expect(collect($plant->monthlyCosts(1))->last()['cost'])->toBe('15000.00');

    $this->expenses->cancel($expense, 'Logged on the wrong month', $this->admin);
    expect(collect($plant->monthlyCosts(1))->last()['cost'])->toBe('3000.00')
        ->and(fn () => $this->expenses->cancel($expense, 'Again', $this->admin))->toThrow(ValidationException::class, 'already cancelled');
});

it('adds categories, refuses a duplicate name, and hides and shows them', function () {
    $salaries = $this->expenses->addCategory('  Salaries ', $this->admin);
    expect($salaries->name)->toBe('Salaries')
        ->and(fn () => $this->expenses->addCategory('salaries', $this->admin))->toThrow(ValidationException::class, 'already a category')
        ->and(fn () => $this->expenses->addCategory('x', $this->admin))->toThrow(ValidationException::class, '2 to 60');

    $this->expenses->setCategoryActive($salaries, false, $this->admin);
    expect($salaries->fresh()->active)->toBeFalse();
    // Adding the name again shows the hidden one, keeping its past expenses together.
    expect($this->expenses->addCategory('SALARIES', $this->admin)->id)->toBe($salaries->id)->and($salaries->fresh()->active)->toBeTrue()
        ->and(fn () => $this->expenses->setCategoryActive($this->electricity, false, $this->admin))->toThrow(ValidationException::class, 'plant log');
});

it('sets money in by method against money out by category for a month', function () {
    $customer = Customer::create(['customer_number' => 'CUS-FLOW1', 'name' => 'Flow Customer', 'status' => 'ACTIVE']);
    $payments = app(PaymentService::class);
    $payments->recordAndAllocate($customer, null, '5000.00', 'MPESA', now(), $this->admin, 'QFLOW00001');
    $payments->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin);
    $reversed = $payments->recordAndAllocate($customer, null, '200.00', 'CASH', now(), $this->admin);
    app(PaymentReversalService::class)->reverse($reversed, $this->admin, 'Typed twice');
    $payments->recordAndAllocate($customer, null, '9999.00', 'MPESA', Carbon::parse('2026-10-05 10:00', 'Africa/Nairobi'), $this->admin, 'QFLOW00002');

    $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '2500', 'MPESA', [], $this->admin);
    $cancelled = $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '700', 'CASH', [], $this->admin);
    $this->expenses->cancel($cancelled, 'Recorded twice', $this->admin);
    $this->expenses->record(Carbon::parse('2026-10-30'), $this->electricity->id, '400', 'CASH', [], $this->admin);

    $flow = app(MoneyFlow::class)->month(CarbonImmutable::parse('2026-11-01'));
    expect($flow['in'])->toBe([
        ['key' => 'MPESA', 'label' => 'M-Pesa', 'amount' => '5000.00', 'share' => '83%'],
        ['key' => 'CASH', 'label' => 'Cash', 'amount' => '1000.00', 'share' => '17%'],
    ])->and($flow['out'])->toBe([['key' => 'category-'.$this->electricity->id, 'label' => 'Electricity', 'amount' => '2500.00', 'share' => '100%']])
        ->and($flow['totalIn'])->toBe('6000.00')->and($flow['totalOut'])->toBe('2500.00')->and($flow['kept'])->toBe('3500.00')->and($flow['keptShare'])->toBe('58%');

    $history = app(MoneyFlow::class)->history(CarbonImmutable::parse('2026-11-01'), 2);
    expect(array_map(fn ($row) => [$row['month']->format('Y-m'), $row['in'], $row['out']], $history))
        ->toBe([['2026-10', '9999.00', '400.00'], ['2026-11', '6000.00', '2500.00']]);

    $this->get(route('admin.money-flow', ['month' => '2026-11']))->assertOk()
        ->assertSeeInOrder(['Money in', 'KES 6,000', 'Money out', 'KES 2,500', 'Kept', 'KES 3,500'])
        ->assertSee('42% of the money that came in was spent and 58% was kept.');
    $this->get(route('admin.money-flow.print', '2026-11'))->assertOk()
        ->assertSeeInOrder(['Money flow', 'November 2026', 'M-Pesa', 'KES 5,000.00', 'Cash', 'KES 1,000.00', 'Total in', 'KES 6,000.00', 'Electricity', 'KES 2,500.00']);
    $this->get(route('admin.money-flow.print', '2026-13'))->assertNotFound();
});

it('says all the money was kept, instead of drawing the flow, when nothing was spent', function () {
    $customer = Customer::create(['customer_number' => 'CUS-FLOW2', 'name' => 'Kept Customer', 'status' => 'ACTIVE']);
    app(PaymentService::class)->recordAndAllocate($customer, null, '3000.00', 'MPESA', now(), $this->admin, 'QFLOW00003');

    $this->get(route('admin.money-flow', ['month' => '2026-11']))->assertOk()
        ->assertSee('No expenses recorded for November 2026, so all the money that came in was kept.')
        ->assertDontSee('each kind of spending taken away from it')
        ->assertSeeInOrder(['Money in, by how it was paid', 'M-Pesa', 'KES 3,000.00']);

    // With spending, the flow is drawn again.
    $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '500', 'CASH', [], $this->admin);
    $this->get(route('admin.money-flow', ['month' => '2026-11']))->assertOk()
        ->assertSee('Money in for November 2026, each kind of spending taken away from it, and what was kept.')
        ->assertDontSee('No expenses recorded for November 2026');
});

it('records and cancels expenses from the Expenses page, confirming each first', function () {
    Livewire::test('admin.money.expenses')
        ->set('categoryId', (string) $this->electricity->id)->set('amount', '4,500')->set('paidBy', 'CASH')->set('payee', 'KPLC')
        ->call('review')->assertHasNoErrors()
        ->assertSeeInOrder(['Record this expense?', 'Electricity', 'KES 4,500.00', 'paid by Cash', 'to KPLC'])
        ->call('record')->assertHasNoErrors()
        ->assertSeeInOrder(['November 2026', 'Electricity', 'KPLC', 'Cash', 'KES 4,500.00', 'Admin One']);
    $expense = Expense::query()->sole();

    Livewire::test('admin.money.expenses')
        ->call('askCancel', $expense->id)->set('cancelReason', '')->call('confirmCancel')->assertHasErrors('cancelReason')
        ->set('cancelReason', 'Recorded twice')->call('confirmCancel')->assertHasNoErrors()
        ->assertSee('Cancelled by Admin One: Recorded twice');
    expect($expense->fresh()->cancelled_at)->not->toBeNull();

    // A missing category or way of paying is caught before the confirmation.
    Livewire::test('admin.money.expenses')->set('amount', '100')->call('review')->assertHasErrors(['categoryId', 'paidBy']);
    Livewire::test('admin.money.expenses')->set('categoryId', (string) $this->electricity->id)->set('paidBy', 'CASH')->set('amount', '-5')->call('review')->assertHasErrors('amount');

    Livewire::test('admin.money.expenses')->set('newCategory', 'Salaries')->call('addCategory')->assertHasNoErrors()
        ->assertSet('categoryId', (string) ExpenseCategory::query()->where('name', 'Salaries')->value('id'));
});

it('warns on the Expenses page when the plant log may already hold the cost, without refusing it', function () {
    $plant = app(PlantLogService::class);
    $plant->record(Carbon::parse('2026-11-15'), 'POWER_COST', '12000', $this->admin);
    $review = fn (string $amount, string $date = '2026-11-18') => Livewire::test('admin.money.expenses')->set('spentOn', $date)
        ->set('categoryId', (string) $this->electricity->id)->set('amount', $amount)->set('paidBy', 'MPESA')->call('review')->assertHasNoErrors();
    $warning = 'this may already be recorded from the plant log';

    // Another amount, or the same amount more than a week away, is another bill.
    $review('12,500')->assertDontSee($warning);
    $review('12,000', '2026-11-07')->assertDontSee($warning);
    $review('12,000', '2026-11-08')->assertSee($warning);

    // Two token purchases of the same amount are normal: it can still be recorded, and the warning then goes.
    $review('12,000')->assertSee($warning)->assertSee('15 Nov 2026')->call('record')->assertHasNoErrors()->assertDontSee($warning);
    expect(Expense::query()->count())->toBe(2);

    // A cancelled plant log cost no longer counts, so it is nothing to warn about.
    $this->expenses->cancel(Expense::query()->whereNotNull('plant_log_entry_id')->sole(), 'Logged twice', $this->admin);
    $review('12,000')->assertDontSee($warning);
});

it('asks before the plant log repeats a cost already on Expenses', function () {
    $this->expenses->record(Carbon::parse('2026-11-18'), $this->electricity->id, '12000', 'MPESA', ['payee' => 'KPLC'], $this->admin);
    $log = fn (string $measure, string $value) => Livewire::test('admin.plant.plant-log')->set('measure', $measure)->set('value', $value)->call('save')->assertHasNoErrors();

    // Nothing is saved until the administrator says it is another cost.
    $asked = $log('POWER_COST', '12000')->assertSee('paid to KPLC')->assertSet('value', '12000');
    expect(PlantLogEntry::query()->count())->toBe(0)->and(Expense::query()->count())->toBe(1);
    $asked->call('logAnyway')->assertHasNoErrors()->assertSet('value', '')->assertDontSee('paid to KPLC');
    expect(PlantLogEntry::query()->count())->toBe(1)->and(Expense::query()->count())->toBe(2);

    // Another cost, and a measure that is not money, are logged straight away.
    $log('FUEL_COST', '12000');
    $log('POWER_KWH', '12000');
    expect(PlantLogEntry::query()->count())->toBe(3);
});

it('says where each kind of entry goes on both pages', function () {
    $this->expenses->addCategory('Motorcycle insurance', $this->admin);

    $this->get(route('admin.expenses.index'))->assertOk()
        ->assertSeeInOrder(['Enter each cost once.', 'Water plant running costs', 'Electricity', 'Other spending', 'Motorcycle insurance']);
    $this->get(route('admin.plant.index'))->assertOk()
        ->assertSeeInOrder(['Enter each cost once.', 'Running the plant', 'Water tests', 'Costs (also added to Expenses)'])
        ->assertDontSee('If it is already recorded there, do not log it again');
    Livewire::test('admin.plant.plant-log')->set('measure', 'POWER_COST')->assertSee('If it is already recorded there, do not log it again');
});
