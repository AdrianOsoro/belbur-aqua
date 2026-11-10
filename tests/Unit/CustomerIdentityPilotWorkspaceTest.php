<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityExecutionGate;
use App\Imports\Customers\CustomerIdentityLocalImport;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\CustomerImportRun;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

final class CustomerIdentityPilotWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private CustomerImportRun $pilotPlan;

    protected function setUp(): void
    {
        parent::setUp();

        self::assertTrue(app()->environment('testing'));
        self::assertSame('belbur_aqua_test', DB::selectOne('SELECT current_database() AS name')->name);
        Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('tmp-for-tests');
        $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        $this->actingAs($this->admin);
        $this->pilotPlan = $this->preparePlan(8, [7 => ['Name' => '']]);
        self::assertSame(7, $this->pilotPlan->items()->where('identity_readiness', 'READY')->count());

        // Review local UI against the existing test connection; never enable a development grant.
        app()->instance('env', 'local');
        config(['app.env' => 'local', 'customer-imports.identity_local_enabled' => false,
            'customer-imports.identity_execution_enabled' => true]);
        self::assertFalse(CustomerIdentityExecutionGate::available());
    }

    protected function tearDown(): void
    {
        app()->instance('env', 'testing');
        config(['app.env' => 'testing']);

        parent::tearDown();
    }

    public function test_disabled_local_import_allows_only_a_five_item_draft_hash_without_writes(): void
    {
        $before = $this->savedCounts();
        $component = $this->workspace()->assertSet('pilotItemIds', [])
            ->assertSet('executionPurpose', 'PILOT')->assertSet('pilotReconciliationId', null)
            ->assertSet('expectedHash', '')->assertSet('expectedSelectionHash', '')
            ->assertSeeText('Customer import is not enabled for this environment.')
            ->assertSeeText('Selected for pilot: 0 of 5')->assertSeeHtml('wire:model.live="pilotItemIds"')
            ->assertViewHas('identityLocalReview', fn ($scope) => $scope['selectionHash'] === null);
        $ids = array_slice($this->readyIds(), 0, 5);
        $hash = app(CustomerIdentityLocalImport::class)->selectionHash($this->pilotPlan, $ids);
        $component->set('pilotItemIds', array_slice($ids, 0, 4))
            ->assertViewHas('identityLocalReview', fn ($scope) => $scope['selectionHash'] === null)
            ->set('pilotItemIds', array_map('strval', array_reverse($ids)))->assertHasNoErrors('pilotItemIds')
            ->assertSeeText('Selected for pilot: 5 of 5')->assertSeeText($hash)
            ->assertSeeText('Source identities: 8')->assertSeeText('Outside this scope: 3 — not authorized by this scope.')
            ->assertViewHas('identityLocalReview', fn ($scope) => $scope['itemIds'] === $ids
                && $scope['selectionHash'] === $hash && $scope['permit'] === null
                && $scope['counts']['total'] === 5 && $scope['counts']['pending'] === 5
                && $scope['sourceTotal'] === 8 && $scope['outsideScope'] === 3)
            ->assertSet('expectedHash', '')->assertSet('expectedSelectionHash', '')
            ->assertDontSeeHtml('wire:submit="approveIdentityPlan"')->assertDontSeeHtml('wire:click="executeIdentityChunk"')
            ->assertDontSeeHtml('wire:click="reconcileIdentityImport"')->assertDontSeeHtml('wire:click="prepareRemainingIdentityPlan"')
            ->assertDontSeeText('Import next group · up to 25')
            ->assertDontSeeText('Phase 1')->assertDontSeeText('Stage A.1')->assertDontSeeText('Stage A.2a')
            ->call('$refresh')->assertSeeText($hash);
        self::assertSame($before, $this->savedCounts());
        foreach (['identityLocalReview', 'identityPermit', 'permitId', 'identityReconciliation', 'selectionHash'] as $serverOnly) {
            self::assertNotContains($serverOnly, array_keys(get_object_vars($component->instance())));
        }
    }

    public function test_selection_changes_rederive_the_hash_and_clear_both_hashes_reason_and_acknowledgment(): void
    {
        $ids = $this->readyIds();
        $first = array_slice($ids, 0, 5);
        $second = array_slice($ids, 1, 5);
        $firstHash = app(CustomerIdentityLocalImport::class)->selectionHash($this->pilotPlan, $first);
        $secondHash = app(CustomerIdentityLocalImport::class)->selectionHash($this->pilotPlan, $second);
        self::assertNotSame($firstHash, $secondHash);
        $component = $this->confirm($this->workspace()->set('pilotItemIds', $first), $firstHash)
            ->set('pilotItemIds', $second)->assertSeeText($secondHash)->assertDontSeeText($firstHash);
        $this->assertConfirmationsCleared($component);
        $this->confirm($component, $secondHash)->set('pilotItemIds', array_slice($ids, 0, 6))
            ->assertHasErrors('pilotItemIds')->assertDontSeeText($secondHash)
            ->assertViewHas('identityLocalReview', fn ($scope) => $scope['selectionHash'] === null);
        $this->assertConfirmationsCleared($component);
    }

    #[DataProvider('invalidSelections')]
    public function test_untrusted_selection_memberships_never_produce_an_approvable_scope(string $kind): void
    {
        $ids = array_slice($this->readyIds(), 0, 5);
        $invalid = match ($kind) {
            'duplicate' => [$ids[0], (string) $ids[0], ...array_slice($ids, 2)],
            'foreign plan' => [...array_slice($ids, 0, 4), (int) $this->preparePlan(1)->items()->sole()->id],
            'not ready' => [...array_slice($ids, 0, 4), (int) $this->pilotPlan->items()->where('identity_readiness', '!=', 'READY')->sole()->id],
            'private text' => [...array_slice($ids, 0, 4), 'synthetic-private-selection'],
            'boolean' => [...array_slice($ids, 0, 4), true],
            'associative' => array_combine(['a', 'b', 'c', 'd', 'e'], $ids),
        };
        $before = $this->savedCounts();
        $this->workspace()->set('pilotItemIds', $invalid)->assertHasErrors('pilotItemIds')
            ->assertSeeText('Select exactly five ready identities from this saved plan.')
            ->assertDontSeeText('synthetic-private-selection')
            ->assertViewHas('identityLocalReview', fn ($scope) => $scope['selectionHash'] === null && ! $scope['canApprove'])
            ->assertDontSeeHtml('wire:submit="approveIdentityPlan"')->assertDontSeeHtml('wire:click="executeIdentityChunk"');
        self::assertSame($before, $this->savedCounts());
    }

    public static function invalidSelections(): iterable
    {
        foreach (['duplicate', 'foreign plan', 'not ready', 'private text', 'boolean', 'associative'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('selectionChanges')]
    public function test_batch_and_plan_changes_clear_all_pilot_draft_inputs(string $action): void
    {
        $ids = array_slice($this->readyIds(), 0, 5);
        $hash = app(CustomerIdentityLocalImport::class)->selectionHash($this->pilotPlan, $ids);
        $component = $this->confirm($this->workspace()->set('pilotItemIds', $ids), $hash);
        $arguments = match ($action) {
            'selectExistingBatch' => [$this->pilotPlan->batch_id],
            'selectIdentityPlan' => [$this->pilotPlan->id],
            default => [],
        };
        if ($action === 'prepareIdentityPlan') {
            $component->set('proposedCustomerStatus', 'INACTIVE');
        } elseif ($action === 'stage') {
            $component->set('upload', $this->upload(1));
        }
        $component->call($action, ...$arguments)->assertHasNoErrors()->assertSet('pilotItemIds', [])
            ->assertSet('executionPurpose', 'PILOT')->assertSet('pilotReconciliationId', null);
        $this->assertConfirmationsCleared($component);
    }

    public static function selectionChanges(): iterable
    {
        foreach (['selectExistingBatch', 'selectIdentityPlan', 'prepareIdentityPlan', 'stage'] as $action) {
            yield $action => [$action];
        }
    }

    public function test_server_remaining_context_is_cleared_when_a_plan_is_selected_again(): void
    {
        $instance = $this->workspace()->instance();
        $instance->executionPurpose = 'REMAINDER';
        $instance->pilotReconciliationId = (string) Str::uuid();
        $instance->expectedSelectionHash = str_repeat('a', 64);
        $instance->selectIdentityPlan($this->pilotPlan->id);

        self::assertSame('PILOT', $instance->executionPurpose);
        self::assertNull($instance->pilotReconciliationId);
        self::assertSame('', $instance->expectedSelectionHash);
    }

    #[DataProvider('lockedContexts')]
    public function test_browser_updates_cannot_forge_a_remaining_context(string $field, ?string $value): void
    {
        $component = $this->workspace();
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set($field, $value);
    }

    public static function lockedContexts(): iterable
    {
        yield 'purpose' => ['executionPurpose', 'REMAINDER'];
        yield 'pilot reference' => ['pilotReconciliationId', '00000000-0000-4000-8000-000000000001'];
        yield 'clear pilot reference' => ['pilotReconciliationId', null];
    }

    public function test_a_testing_flag_never_exposes_unscoped_local_actions_or_approves_a_remainder(): void
    {
        $this->mock(CustomerIdentityExecution::class)->shouldNotReceive('approve', 'execute', 'summary');
        $before = $this->savedCounts();
        foreach (['approveIdentityPlan', 'executeIdentityChunk', 'reconcileIdentityImport'] as $action) {
            $this->workspace()->set('pilotItemIds', array_slice($this->readyIds(), 0, 5))
                ->call($action)->assertForbidden();
        }
        $this->mock(CustomerIdentityPlanning::class)->shouldNotReceive('prepare');
        $this->workspace()->call('prepareRemainingIdentityPlan')->assertHasErrors('identity_execution')
            ->assertSeeText('A passed five-customer safety check for this saved pilot is required before preparing the remaining plan.')
            ->assertSet('identityPlanId', $this->pilotPlan->id)->assertSet('executionPurpose', 'PILOT')
            ->assertSet('pilotReconciliationId', null);
        self::assertSame($before, $this->savedCounts());
    }

    #[DataProvider('freshAuthorizationActions')]
    public function test_new_scope_actions_recheck_fresh_administrator_access_without_livewire_boot(string $action): void
    {
        $instance = $this->workspace()->instance();
        User::query()->whereKey($this->admin->id)->update(['active' => false]);
        $arguments = $action === 'prepareRemainingIdentityPlan' ? [app(CustomerIdentityPlanning::class)] : [];

        $this->expectException(AuthorizationException::class);
        $instance->{$action}(...$arguments);
    }

    public static function freshAuthorizationActions(): iterable
    {
        foreach (['updatedPilotItemIds', 'prepareRemainingIdentityPlan', 'reconcileIdentityImport'] as $action) {
            yield $action => [$action];
        }
    }

    private function preparePlan(int $total, array $overrides = []): CustomerImportRun
    {
        $batch = app(CustomerImportPreview::class)->stage($this->upload($total, $overrides), $this->admin);

        return app(CustomerIdentityPlanning::class)->prepare($batch, $this->admin, 'ACTIVE');
    }

    private function upload(int $total, array $overrides = []): UploadedFile
    {
        $prefix = 'SYN-PUI-'.Str::uuid();
        $rows = [];
        for ($index = 0; $index < $total; $index++) {
            $rows[] = array_replace([
                'CustomerID' => $prefix.'-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'Name' => 'Synthetic pilot review '.$prefix.' '.($index + 1),
                'Phone' => '07'.str_pad((string) ($index + 1), 8, '0', STR_PAD_LEFT),
            ], $overrides[$index] ?? []);
        }
        $source = CustomerImportFixture::csv($rows);
        try {
            return UploadedFile::fake()->createWithContent('synthetic-pilot-review.csv', file_get_contents($source->getPathname()));
        } finally {
            unlink($source->getPathname());
        }
    }

    private function readyIds(): array
    {
        return $this->pilotPlan->items()->where('identity_readiness', 'READY')->orderBy('id')->pluck('id')
            ->map(fn ($id): int => (int) $id)->all();
    }

    private function workspace(): Testable
    {
        return Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $this->pilotPlan->batch_id)
            ->call('selectIdentityPlan', $this->pilotPlan->id);
    }

    private function confirm(Testable $component, string $selectionHash): Testable
    {
        return $component->set('expectedHash', $this->pilotPlan->plan_hash)->set('expectedSelectionHash', $selectionHash)
            ->set('approvalReason', 'Synthetic scoped approval review.')->set('identityAcknowledged', true);
    }

    private function assertConfirmationsCleared(Testable $component): void
    {
        $component->assertSet('expectedHash', '')->assertSet('expectedSelectionHash', '')
            ->assertSet('approvalReason', '')->assertSet('identityAcknowledged', false);
    }

    private function savedCounts(): array
    {
        $counts = [];
        foreach (['customers', 'customer_import_runs', 'customer_identity_approvals', 'customer_identity_outcomes',
            'customer_identity_permits', 'customer_identity_reconciliations'] as $table) {
            $counts[$table] = Schema::hasTable($table) ? DB::table($table)->count() : null;
        }

        return $counts;
    }
}
