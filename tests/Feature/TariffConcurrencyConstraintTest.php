<?php

use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\TariffService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

function tariffConcurrencyRawSchedule(User $actor, string $from, ?string $to, string $name): int
{
    return DB::table('tariff_schedules')->insertGetId([
        'name' => $name, 'effective_from' => $from, 'effective_to' => $to,
        'standing_fee' => '0.00', 'due_days' => 0, 'created_by' => $actor->id,
    ]);
}

function tariffConcurrencyConstraints(): array
{
    return array_map(fn ($row) => (array) $row, DB::select(<<<'SQL'
        SELECT conname, contype, pg_get_constraintdef(oid) AS definition
        FROM pg_constraint WHERE conrelid = 'tariff_schedules'::regclass ORDER BY conname
        SQL));
}

function tariffConcurrencyServiceBrackets(): array
{
    return [
        ['min_consumption' => '0.0000', 'max_consumption' => '3.9999', 'rate_per_m3' => '95.00'],
        ['min_consumption' => '4.0000', 'max_consumption' => null, 'rate_per_m3' => '125.00'],
    ];
}

it('enforces inclusive global ranges for direct writes regardless of creator', function (string $from, ?string $to, string $otherFrom, ?string $otherTo) {
    $actor = User::factory()->create();
    $otherActor = User::factory()->create();
    tariffConcurrencyRawSchedule($actor, $from, $to, 'Existing schedule');

    try {
        DB::transaction(fn () => tariffConcurrencyRawSchedule($otherActor, $otherFrom, $otherTo, 'Conflicting schedule'));
        $this->fail('The database must reject an overlapping tariff even when the service is bypassed.');
    } catch (QueryException $exception) {
        expect($exception->errorInfo[0])->toBe('23P01')
            ->and($exception->errorInfo[2])->toContain('"tariff_schedules_period_non_overlap"');
    }

    $this->assertDatabaseCount('tariff_schedules', 1);
})->with([
    'different starts' => ['2027-01-01', '2027-01-31', '2027-01-15', '2027-02-15'],
    'shared inclusive endpoint' => ['2027-01-01', '2027-01-31', '2027-01-31', '2027-02-15'],
    'single-day period is not empty' => ['2027-01-31', '2027-01-31', '2027-01-30', '2027-01-31'],
    'existing NULL end is unbounded' => ['2027-01-01', null, '2099-01-01', '2099-01-31'],
    'incoming NULL end is unbounded' => ['2030-01-01', '2030-01-31', '2027-01-01', null],
]);

it('enforces non-overlap on updates without changing either schedule', function () {
    $actor = User::factory()->create();
    $first = tariffConcurrencyRawSchedule($actor, '2027-01-01', '2027-01-31', 'First');
    $second = tariffConcurrencyRawSchedule($actor, '2027-02-01', null, 'Second');

    try {
        DB::transaction(fn () => DB::table('tariff_schedules')->where('id', $first)->update(['effective_to' => '2027-02-01']));
        $this->fail('Extending a period onto the inclusive start of another must fail.');
    } catch (QueryException $exception) {
        expect($exception->errorInfo[0])->toBe('23P01');
    }

    $this->assertDatabaseHas('tariff_schedules', ['id' => $first, 'effective_to' => '2027-01-31']);
    $this->assertDatabaseHas('tariff_schedules', ['id' => $second, 'effective_from' => '2027-02-01', 'effective_to' => null]);
});

it('keeps the service precheck and its user-facing overlap validation', function () {
    $actor = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    tariffConcurrencyRawSchedule($actor, '2027-01-01', '2027-01-31', 'Existing');
    Event::fake(['eloquent.creating: '.TariffSchedule::class]);

    try {
        app(TariffService::class)->create(
            'Overlapping', CarbonImmutable::parse('2027-01-01'), null,
            '0.00', 0, tariffConcurrencyServiceBrackets(), $actor,
        );
        $this->fail('The precheck must reject a visible inclusive overlap.');
    } catch (ValidationException $exception) {
        // The precheck names the tariff in the way (the database's own refusal, below, keeps the general wording).
        expect($exception->errors())->toBe([
            'effectiveFrom' => ['Existing already applies to domestic bills in January 2027. Choose a start date outside those months.'],
        ]);
    }
    Event::assertNotDispatched('eloquent.creating: '.TariffSchedule::class);
    $this->assertDatabaseCount('tariff_schedules', 1);
    $this->assertDatabaseCount('tariff_brackets', 0);
});

it('preserves bracket validation before checking schedule overlap', function () {
    $actor = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    tariffConcurrencyRawSchedule($actor, '2027-01-01', null, 'Existing');
    $brackets = tariffConcurrencyServiceBrackets();
    $brackets[1]['min_consumption'] = '4.0001';

    try {
        app(TariffService::class)->create(
            'Invalid brackets', CarbonImmutable::parse('2027-01-01'), null,
            '0.00', 0, $brackets, $actor,
        );
        $this->fail('A bracket gap must still fail before schedule overlap validation.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toBe([
            'brackets.1.min_consumption' => ['Tariff brackets must cover consumption contiguously from zero in increments of 0.0001.'],
        ]);
    }
    $this->assertDatabaseCount('tariff_schedules', 1);
    $this->assertDatabaseCount('tariff_brackets', 0);
});

it('fails migration clearly on existing overlaps without rewriting records', function (string $from, ?string $to, string $otherFrom, ?string $otherTo) {
    $migration = require database_path('migrations/2026_10_12_000002_enforce_tariff_period_non_overlap.php');
    $migration->down();
    $actor = User::factory()->create();
    $first = tariffConcurrencyRawSchedule($actor, $from, $to, 'First legacy tariff');
    $second = tariffConcurrencyRawSchedule($actor, $otherFrom, $otherTo, 'Second legacy tariff');
    $before = DB::table('tariff_schedules')->orderBy('id')->get()->all();
    $level = DB::connection()->transactionLevel();

    try {
        $migration->up();
        $this->fail('Existing overlaps must stop the migration.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())
            ->toContain("tariff schedules {$first} and {$second} overlap.")
            ->toContain('Endpoints are inclusive and a NULL end date is unbounded.')
            ->toContain('no records have been changed.');
    }

    expect(DB::connection()->transactionLevel())->toBe($level)
        ->and(DB::table('tariff_schedules')->orderBy('id')->get()->all())->toEqual($before)
        ->and(array_column(tariffConcurrencyConstraints(), 'conname'))->not->toContain('tariff_schedules_period_non_overlap');

    // Resolve only the test fixture, then prove the same migration can succeed after failure.
    DB::table('tariff_schedules')->where('id', $second)->delete();
    $migration->up();
    expect(array_column(tariffConcurrencyConstraints(), 'conname'))->toContain('tariff_schedules_period_non_overlap');
})->with([
    'bounded overlap' => ['2027-01-01', '2027-01-31', '2027-01-15', '2027-02-15'],
    'inclusive edge overlap' => ['2027-01-01', '2027-01-31', '2027-01-31', '2027-02-15'],
    'unbounded overlap' => ['2027-01-01', null, '2099-01-01', '2099-01-31'],
]);

it('reverses and recreates only the exclusion constraint without changing data or extensions', function () {
    $actor = User::factory()->create();
    tariffConcurrencyRawSchedule($actor, '2027-01-01', '2027-01-31', 'Preserved tariff');
    $before = tariffConcurrencyConstraints();
    $data = DB::table('tariff_schedules')->get()->all();
    $extensions = DB::select('SELECT extname FROM pg_extension ORDER BY extname');
    $migration = require database_path('migrations/2026_10_12_000002_enforce_tariff_period_non_overlap.php');
    // The per-category constraint (November 2026) is built on this one: unwind it first, re-apply it last.
    $categories = require database_path('migrations/2026_11_20_000008_add_tariff_categories.php');

    $constraint = DB::selectOne(<<<'SQL'
        SELECT constraint_row.contype, access_method.amname
        FROM pg_constraint AS constraint_row
        JOIN pg_class AS index_row ON index_row.oid = constraint_row.conindid
        JOIN pg_am AS access_method ON access_method.oid = index_row.relam
        WHERE constraint_row.conrelid = 'tariff_schedules'::regclass
          AND constraint_row.conname = 'tariff_schedules_period_non_overlap'
        SQL);
    expect($constraint->contype)->toBe('x')->and($constraint->amname)->toBe('gist');

    $categories->down();
    $global = tariffConcurrencyConstraints();
    $migration->down();
    expect(tariffConcurrencyConstraints())->toBe(array_values(array_filter(
        $global, fn ($row) => $row['conname'] !== 'tariff_schedules_period_non_overlap',
    )));
    $overlap = tariffConcurrencyRawSchedule($actor, '2027-01-15', '2027-02-15', 'Allowed after down');
    DB::table('tariff_schedules')->where('id', $overlap)->delete();
    $migration->up();
    expect(tariffConcurrencyConstraints())->toBe($global);
    $categories->up();

    expect(tariffConcurrencyConstraints())->toBe($before)
        ->and(DB::table('tariff_schedules')->get()->all())->toEqual($data)
        ->and(DB::select('SELECT extname FROM pg_extension ORDER BY extname'))->toEqual($extensions);
});

it('maps only the named period and duplicate-start database violations', function (string $state, ?string $constraint, bool $mapped) {
    $pdo = new PDOException('Synthetic database failure');
    $pdo->errorInfo = [$state, 7, $constraint === null ? 'Other failure' : 'ERROR: violated constraint "'.$constraint.'"'];
    // Constraint names in SQL must not be mistaken for the database's constraint diagnostic.
    $exception = new QueryException('pgsql', 'select \'tariff_schedules_period_non_overlap tariff_schedules_effective_from_unique\'', [], $pdo);
    DB::partialMock()->shouldReceive('transaction')->once()->andThrow($exception);

    try {
        app(TariffService::class)->create(
            'Race', CarbonImmutable::parse('2027-01-01'), null,
            '0.00', 0, tariffConcurrencyServiceBrackets(), new User,
        );
        $this->fail('The synthetic failure must not be swallowed.');
    } catch (ValidationException $caught) {
        expect($mapped)->toBeTrue()->and($caught->errors())->toBe([
            'effectiveFrom' => ['This tariff period overlaps an existing tariff schedule.'],
        ]);
    } catch (QueryException $caught) {
        expect($mapped)->toBeFalse()->and($caught)->toBe($exception);
    }
})->with([
    'exclusion race' => ['23P01', 'tariff_schedules_period_non_overlap', true],
    'duplicate-start race' => ['23505', 'tariff_schedules_effective_from_unique', true],
    'unrelated exclusion constraint' => ['23P01', 'another_period_constraint', false],
    'unrelated unique constraint' => ['23505', 'tariff_brackets_pkey', false],
    'wrong SQLSTATE for the exclusion constraint' => ['23505', 'tariff_schedules_period_non_overlap', false],
    'wrong SQLSTATE for the unique constraint' => ['23P01', 'tariff_schedules_effective_from_unique', false],
    'unrelated database error' => ['23514', 'tariff_schedules_dates_valid', false],
    'constraint name only in SQL' => ['23505', null, false],
]);
