<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityExecutionGate;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\CustomerIdentityApproval;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerIdentityOutcome;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

final class CustomerIdentityExecutionWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        self::assertTrue(app()->environment('testing'));
        Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('tmp-for-tests');
        $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        $this->actingAs($this->admin);
    }

    public function test_execution_is_locked_by_default_without_controls_and_direct_actions_are_forbidden(): void
    {
        self::assertFalse(config('customer-imports.identity_execution_enabled', false));
        self::assertFalse(CustomerIdentityExecutionGate::available());
        $plan = $this->plan();
        $component = $this->workspace($plan)
            ->assertSeeText('Customer import is not enabled for this environment.')
            ->assertSeeText('Ready means eligible for review, not approved.')
            ->assertSeeText('Imported customers remain on migration hold with billing locked; holds cannot be released here.')
            ->assertDontSeeText('Phase 1')->assertDontSeeText('Stage A.1')->assertDontSeeText('Stage A.2a')
            ->assertDontSeeText('testing-only')->assertDontSeeText('testing only')
            ->assertSeeHtml('wire:submit="prepareIdentityPlan"')
            ->assertDontSeeHtml('wire:submit="approveIdentityPlan"')
            ->assertDontSeeHtml('wire:click="executeIdentityChunk"')
            ->assertDontSeeHtml('wire:model="expectedHash"')
            ->assertViewHas('identityExecutionSummary', fn ($counts) => $counts['total'] === 1 && $counts['pending'] === 1);

        self::assertSame(0, preg_match('/wire:(?:click|submit)="(?:approve|execute|import|release|enable)/i', $component->html()));
        foreach (['approveIdentityPlan', 'executeIdentityChunk'] as $action) {
            $this->confirmation($this->workspace($plan), $plan)->call($action)->assertForbidden();
        }
        self::assertSame(0, CustomerIdentityApproval::query()->where('run_id', $plan->id)->count());
        self::assertSame(0, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
    }

    public function test_an_enabled_testing_flag_does_not_expose_execution_outside_testing(): void
    {
        $this->enableExecution();
        $plan = $this->plan();
        app()->instance('env', 'production');

        try {
            self::assertFalse(CustomerIdentityExecutionGate::available());
            $this->workspace($plan)->assertDontSeeHtml('wire:submit="approveIdentityPlan"')
                ->assertDontSeeHtml('wire:click="executeIdentityChunk"')
                ->assertSeeText('Customer import is not enabled for this environment.');
            foreach (['approveIdentityPlan', 'executeIdentityChunk'] as $action) {
                $this->workspace($plan)->call($action)->assertForbidden();
            }
        } finally {
            app()->instance('env', 'testing');
        }
    }

    #[DataProvider('invalidConfirmations')]
    public function test_approval_requires_an_exact_typed_hash_bounded_reason_and_acknowledgment(string $field, mixed $value, string $rule): void
    {
        $this->enableExecution();
        $plan = $this->plan();
        $counts = app(CustomerIdentityExecution::class)->summary($plan);
        $execution = $this->mock(CustomerIdentityExecution::class);
        $execution->shouldReceive('summary')->andReturn($counts);
        $execution->shouldNotReceive('approve');

        $this->confirmation($this->workspace($plan), $plan)->set($field, $value)
            ->call('approveIdentityPlan')->assertHasErrors([$field => $rule]);

        self::assertSame(0, CustomerIdentityApproval::query()->where('run_id', $plan->id)->count());
    }

    public static function invalidConfirmations(): iterable
    {
        yield 'missing hash' => ['expectedHash', '', 'required'];
        yield 'malformed hash' => ['expectedHash', 'synthetic-not-a-sha256', 'regex'];
        yield 'uppercase hash' => ['expectedHash', str_repeat('A', 64), 'regex'];
        yield 'wrong exact hash' => ['expectedHash', hash('sha256', 'synthetic-unrelated-plan'), 'in'];
        yield 'padded hash' => ['expectedHash', ' '.str_repeat('a', 64), 'size'];
        yield 'missing reason' => ['approvalReason', '', 'required'];
        yield 'blank reason' => ['approvalReason', '   ', 'required'];
        yield 'oversized reason' => ['approvalReason', str_repeat('x', 1001), 'max'];
        yield 'unacknowledged' => ['identityAcknowledged', false, 'accepted'];
    }

    public function test_approval_is_saved_without_execution_and_confirmation_is_cleared(): void
    {
        $this->enableExecution();
        $plan = $this->plan();
        $reason = str_pad('Synthetic testing-only identity approval.', 1000, 'x');
        $component = $this->workspace($plan)->assertSet('expectedHash', '')
            ->assertSet('approvalReason', '')->assertSet('identityAcknowledged', false)
            ->assertSeeText('Customer identity import is enabled for this environment. A saved plan still requires approval.')
            ->assertSeeText('Identity import review')->assertSeeText('Approve identity plan')
            ->assertSeeText('Approval does not start the import.')
            ->assertSeeText('retains migration holds and keeps billing locked.')
            ->assertDontSeeText('Phase 1')->assertDontSeeText('Stage A.1')->assertDontSeeText('Stage A.2a')
            ->assertDontSeeText('testing-only')->assertDontSeeText('testing only')
            ->assertDontSeeText('Customer import is not enabled for this environment.')
            ->assertSeeHtml('wire:submit="approveIdentityPlan"')
            ->assertDontSeeHtml('wire:click="executeIdentityChunk"');
        $this->confirmation($component, $plan, $reason)->call('approveIdentityPlan')->assertHasNoErrors();
        $this->assertConfirmationCleared($component);

        $approval = CustomerIdentityApproval::query()->where('run_id', $plan->id)->sole();
        self::assertSame($plan->plan_hash, $approval->plan_hash);
        self::assertSame($this->admin->id, $approval->approved_by);
        self::assertTrue($approval->acknowledged);
        self::assertSame($reason, $approval->reason);
        self::assertStringNotContainsString($reason, $approval->getRawOriginal('reason'));
        self::assertSame(0, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
        $component->assertSeeText($approval->id)->assertSeeHtml('wire:click="executeIdentityChunk"')
            ->assertSeeText('Import next group · up to 25')
            ->assertSeeText('Each request imports up to 25 identities under the current approval.')
            ->assertDontSeeText($reason);
        $public = array_keys(get_object_vars($component->instance()));
        foreach (['approvalId', 'identityApproval', 'identityExecutionAvailable', 'identityExecutionSummary', 'identityOutcomes', 'identity_payload', 'source_values', 'normalized_values'] as $serverOnly) {
            self::assertNotContains($serverOnly, $public);
        }
    }

    public function test_approval_and_typed_hash_are_scoped_to_the_current_saved_plan_even_within_one_batch(): void
    {
        $this->enableExecution();
        $first = $this->plan();
        $second = app(CustomerIdentityPlanning::class)->prepare(
            CustomerImportBatch::query()->findOrFail($first->batch_id), $this->admin, 'INACTIVE',
        );
        $approval = $this->approve($first);
        $component = $this->confirmation($this->workspace($first), $first)
            ->call('selectIdentityPlan', $second->id);
        $this->assertConfirmationCleared($component);
        $component->assertViewHas('identityApproval', null)->assertDontSeeText($approval->id)
            ->assertDontSeeHtml('wire:click="executeIdentityChunk"')
            ->call('executeIdentityChunk')->assertHasErrors('identity_execution');
        $this->confirmation($component, $first)->call('approveIdentityPlan')->assertHasErrors(['expectedHash' => 'in']);

        self::assertSame(0, CustomerIdentityApproval::query()->where('run_id', $second->id)->count());
        self::assertSame(0, CustomerIdentityOutcome::query()->whereIn('run_id', [$first->id, $second->id])->count());
        $this->workspace($first)->assertViewHas('identityApproval', fn ($saved) => $saved->id === $approval->id);
    }

    public function test_an_approval_with_the_right_run_but_a_different_hash_is_not_selectable(): void
    {
        $this->enableExecution();
        $plan = $this->plan();
        $foreign = $this->plan();
        $foreignApproval = $this->approve($foreign);
        $mismatched = $foreignApproval->replicate();
        $mismatched->forceFill(['id' => (string) Str::uuid(), 'run_id' => $plan->id])->save();

        $this->workspace($plan)->assertViewHas('identityApproval', null)
            ->assertDontSeeText($mismatched->id)->assertDontSeeText($foreignApproval->id)
            ->assertDontSeeHtml('wire:click="executeIdentityChunk"')
            ->call('executeIdentityChunk')->assertHasErrors('identity_execution');
        self::assertSame(0, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
    }

    #[DataProvider('executionActions')]
    public function test_actions_resolve_the_plan_under_the_selected_batch_instead_of_trusting_ids(string $action): void
    {
        $this->enableExecution();
        $selected = $this->plan();
        $foreign = $this->plan();
        $this->approve($foreign);
        $component = $this->confirmation($this->workspace($selected), $foreign);
        $instance = $component->instance();
        $instance->identityPlanId = $foreign->id;

        $this->expectException(ModelNotFoundException::class);
        $instance->{$action}();
    }

    #[DataProvider('executionActions')]
    public function test_direct_execution_actions_require_a_selected_server_plan(string $action): void
    {
        $this->enableExecution();
        Livewire::test('admin.customers.import-customers-legacy')->call($action)->assertNotFound();
    }

    public static function executionActions(): iterable
    {
        yield 'approve' => ['approveIdentityPlan'];
        yield 'execute' => ['executeIdentityChunk'];
    }

    #[DataProvider('lockedSelections')]
    public function test_browser_updates_cannot_replace_or_clear_server_selections(string $field, bool $clear): void
    {
        $this->enableExecution();
        $component = $this->workspace($this->plan());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set($field, $clear ? null : (string) Str::uuid());
    }

    public static function lockedSelections(): iterable
    {
        foreach (['batchId', 'identityPlanId'] as $field) {
            yield $field.' replaced' => [$field, false];
            yield $field.' cleared' => [$field, true];
        }
    }

    #[DataProvider('revokedActions')]
    public function test_every_execution_action_rechecks_fresh_administrator_access_even_without_livewire_boot(string $action, array $revocation): void
    {
        $this->enableExecution();
        $plan = $this->plan();
        $this->approve($plan);
        $component = $this->confirmation($this->workspace($plan), $plan);
        $instance = $component->instance();
        $before = CustomerIdentityApproval::query()->where('run_id', $plan->id)->count();
        User::query()->whereKey($this->admin->id)->update($revocation);

        try {
            $instance->{$action}();
            self::fail('A revoked administrator must not reach an identity execution action.');
        } catch (AuthorizationException) {
            self::assertSame($before, CustomerIdentityApproval::query()->where('run_id', $plan->id)->count());
            self::assertSame(0, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
        }
        $component->call($action)->assertForbidden();
    }

    public static function revokedActions(): iterable
    {
        foreach (['approveIdentityPlan', 'executeIdentityChunk'] as $action) {
            yield $action.' role revoked' => [$action, ['role' => 'METER_AGENT']];
            yield $action.' deactivated' => [$action, ['active' => false]];
        }
    }

    public function test_plan_selection_preparation_batch_selection_and_staging_clear_stale_confirmation_inputs(): void
    {
        $this->enableExecution();
        $first = $this->plan();
        $batch = CustomerImportBatch::query()->findOrFail($first->batch_id);
        $second = app(CustomerIdentityPlanning::class)->prepare($batch, $this->admin, 'INACTIVE');
        $other = $this->plan();
        $component = $this->confirmation($this->workspace($first), $first)
            ->call('gotoPage', 2, 'identityOutcomePage')->call('selectIdentityPlan', $second->id);
        $this->assertConfirmationCleared($component);

        $this->confirmation($component, $second)->call('gotoPage', 2, 'identityOutcomePage')
            ->set('proposedCustomerStatus', 'ACTIVE')->call('prepareIdentityPlan')->assertHasNoErrors();
        $this->assertConfirmationCleared($component);
        self::assertNotSame($second->id, $component->get('identityPlanId'));

        $this->confirmation($component, $second)->call('gotoPage', 2, 'identityOutcomePage')
            ->call('selectExistingBatch', $other->batch_id)->assertSet('identityPlanId', null);
        $this->assertConfirmationCleared($component);

        $component->call('selectIdentityPlan', $other->id);
        $this->confirmation($component, $other)->call('gotoPage', 2, 'identityOutcomePage')
            ->set('upload', $this->upload($this->sourceRows([[]])))->call('stage')->assertHasNoErrors()
            ->assertSet('identityPlanId', null)->assertViewHas('identityOutcomes', null);
        $this->assertConfirmationCleared($component);
    }

    public function test_expired_approval_cannot_resume_execution_but_summary_remains_reviewable(): void
    {
        $this->enableExecution();
        $plan = $this->plan();
        $approval = $this->approve($plan);
        $this->travelTo($approval->expires_at);

        $this->workspace($plan)->assertViewHas('identityApproval', null)
            ->assertViewHas('identityExecutionSummary', fn ($counts) => $counts['pending'] === 1)
            ->assertDontSeeHtml('wire:click="executeIdentityChunk"')
            ->call('executeIdentityChunk')->assertHasErrors('identity_execution');
        self::assertSame(0, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
    }

    public function test_outcomes_use_controlled_escaped_text_and_independent_server_pagination_even_with_the_gate_closed(): void
    {
        $this->enableExecution();
        $plan = $this->plan(array_fill(0, 30, []));
        $privateReason = '<svg onload="syntheticPrivateReason()">';
        $approval = $this->approve($plan, $privateReason);
        $privateCode = '<script>synthetic-private-outcome</script>';
        DB::select("SELECT set_config('belbur.identity_executor', ?, true)", [CustomerIdentityExecution::POLICY_VERSION]);
        foreach ($plan->items()->orderBy('id')->get() as $index => $item) {
            CustomerIdentityOutcome::query()->create([
                'run_id' => $plan->id, 'run_item_id' => $item->id, 'approval_id' => $approval->id,
                'binding_id' => null, 'customer_id' => null, 'outcome' => 'SKIPPED',
                'code' => $index === 0 ? 'SKIPPED' : $privateCode, 'actor_id' => $this->admin->id,
            ]);
        }
        $foreign = $this->plan();
        $foreignApproval = $this->approve($foreign);
        CustomerIdentityOutcome::query()->create([
            'run_id' => $foreign->id, 'run_item_id' => $foreign->items()->sole()->id,
            'approval_id' => $foreignApproval->id, 'outcome' => 'SKIPPED', 'code' => 'SKIPPED',
            'actor_id' => $this->admin->id,
        ]);
        config(['customer-imports.identity_execution_enabled' => false]);

        $component = $this->workspace($plan)->assertSeeText('Customer import is not enabled for this environment.')
            ->assertDontSeeHtml('wire:submit="approveIdentityPlan"')->assertDontSeeHtml('wire:click="executeIdentityChunk"')
            ->assertSeeText('This identity was skipped. No service or financial records were applied.')
            ->assertSeeText('Additional outcome details require review. Raw diagnostics are not displayed.')
            ->assertDontSeeHtml($privateCode)->assertDontSeeHtml(e($privateCode))
            ->assertDontSeeHtml($privateReason)->assertDontSeeHtml(e($privateReason))
            ->assertDontSeeText($foreignApproval->id)
            ->assertViewHas('identityExecutionSummary', fn ($counts) => $counts['total'] === 30 && $counts['skipped'] === 30 && $counts['pending'] === 0)
            ->assertViewHas('identityOutcomes', fn ($outcomes) => $outcomes->perPage() === 25 && $outcomes->count() === 25
                && $outcomes->total() === 30 && $outcomes->getPageName() === 'identityOutcomePage'
                && $outcomes->every(fn ($outcome) => $outcome->run_id === $plan->id))
            ->call('gotoPage', 2, 'identityOutcomePage')
            ->assertViewHas('identityOutcomes', fn ($outcomes) => $outcomes->currentPage() === 2 && $outcomes->count() === 5)
            ->assertViewHas('rows', fn ($rows) => $rows->currentPage() === 1)
            ->assertViewHas('identityItems', fn ($items) => $items->currentPage() === 1)
            ->call('gotoPage', 2)->call('gotoPage', 2, 'identityPage')
            ->assertViewHas('identityOutcomes', fn ($outcomes) => $outcomes->currentPage() === 2)
            ->call('selectIdentityPlan', $plan->id)
            ->assertViewHas('identityOutcomes', fn ($outcomes) => $outcomes->currentPage() === 1);

        foreach (['identityOutcomes', 'identityExecutionSummary', 'identityApproval', 'approvalId', 'items', 'identity_payload'] as $serverOnly) {
            self::assertNotContains($serverOnly, array_keys(get_object_vars($component->instance())));
        }
    }

    public function test_manual_chunks_are_bounded_to_twenty_five_and_resume_after_reload_without_mutating_evidence(): void
    {
        $this->enableExecution();
        $plan = $this->plan(array_fill(0, 30, []));
        $batch = CustomerImportBatch::query()->findOrFail($plan->batch_id);
        $batchBefore = $batch->getRawOriginal();
        $rowsBefore = $batch->rows()->orderBy('id')->get()->map(fn ($row) => $row->getRawOriginal())->all();
        $planBefore = $plan->fresh()->getRawOriginal();
        $itemsBefore = $plan->items()->orderBy('id')->get()->map(fn ($item) => $item->getRawOriginal())->all();
        $sourceBefore = Storage::disk('customer-imports')->get($batch->storage_path);
        $component = $this->confirmation($this->workspace($plan), $plan)->call('approveIdentityPlan')->assertHasNoErrors();
        $approval = CustomerIdentityApproval::query()->where('run_id', $plan->id)->sole();

        $component->call('executeIdentityChunk')->assertHasNoErrors()
            ->assertViewHas('identityExecutionSummary', fn ($counts) => $counts['total'] === 30 && $counts['created'] === 25 && $counts['pending'] === 5);
        self::assertSame(25, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
        $component->call('$refresh');
        self::assertSame(25, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());

        $resumed = $this->workspace($plan)->assertSet('expectedHash', '')->assertSet('identityAcknowledged', false)
            ->assertViewHas('identityApproval', fn ($saved) => $saved->id === $approval->id)
            ->assertViewHas('identityExecutionSummary', fn ($counts) => $counts['created'] === 25 && $counts['pending'] === 5)
            ->call('executeIdentityChunk')->assertHasNoErrors()
            ->assertViewHas('identityExecutionSummary', fn ($counts) => $counts['created'] === 30 && $counts['pending'] === 0)
            ->call('executeIdentityChunk')->assertHasNoErrors();
        self::assertSame(30, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
        self::assertSame(1, CustomerIdentityApproval::query()->where('run_id', $plan->id)->count());
        $resumed->assertViewHas('identityOutcomes', fn ($outcomes) => $outcomes->total() === 30 && $outcomes->count() === 25);

        $customers = Customer::query()->whereIn('legacy_customer_id', $plan->items()->pluck('legacy_customer_id'))->get();
        self::assertCount(30, $customers);
        self::assertTrue($customers->every(fn ($customer) => $customer->migration_hold === true && $customer->connections()->doesntExist()));
        self::assertSame(30, CustomerIdentityBinding::query()->whereIn('customer_id', $customers->modelKeys())->count());
        self::assertSame($batchBefore, $batch->fresh()->getRawOriginal());
        self::assertSame($rowsBefore, $batch->rows()->orderBy('id')->get()->map(fn ($row) => $row->getRawOriginal())->all());
        self::assertSame($planBefore, $plan->fresh()->getRawOriginal());
        self::assertSame($itemsBefore, $plan->items()->orderBy('id')->get()->map(fn ($item) => $item->getRawOriginal())->all());
        self::assertSame($sourceBefore, Storage::disk('customer-imports')->get($batch->storage_path));
    }

    #[DataProvider('serviceFailures')]
    public function test_service_failures_are_generic_and_logs_never_include_private_details(string $action, string $kind): void
    {
        $this->enableExecution();
        $plan = $this->plan();
        if ($action === 'executeIdentityChunk') {
            $this->approve($plan);
        }
        $private = 'SELECT synthetic_private_column FROM private_identities; synthetic-private-file.csv';
        $exception = match ($kind) {
            'validation' => ValidationException::withMessages(['approvalReason' => $private]),
            'query' => new QueryException('pgsql', $private, ['synthetic-private-binding'], new RuntimeException($private)),
            'http' => new HttpException(500, $private),
            default => new RuntimeException($private),
        };
        $counts = app(CustomerIdentityExecution::class)->summary($plan);
        $execution = $this->mock(CustomerIdentityExecution::class);
        $execution->shouldReceive('summary')->andReturn($counts);
        $execution->shouldReceive($action === 'approveIdentityPlan' ? 'approve' : 'execute')->once()->andThrow($exception);
        Log::spy();

        $this->confirmation($this->workspace($plan), $plan)->call($action)
            ->assertHasErrors('identity_execution')->assertHasNoErrors('approvalReason')
            ->assertSeeText('Unable to complete this identity action. Review the saved plan and approval, then try again or contact support.')
            ->assertDontSeeText('synthetic_private_column')->assertDontSeeText('private_identities')
            ->assertDontSeeText('synthetic-private-file.csv')->assertDontSeeText('synthetic-private-binding');
        if ($kind === 'validation') {
            Log::shouldNotHaveReceived('warning');
        } else {
            Log::shouldHaveReceived('warning')->once()->with('Customer identity execution could not be completed.', ['exception_class' => $exception::class]);
        }
        Log::shouldNotHaveReceived('error');
        self::assertSame(0, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
    }

    public static function serviceFailures(): iterable
    {
        foreach (['approveIdentityPlan', 'executeIdentityChunk'] as $action) {
            foreach (['validation', 'runtime', 'query', 'http'] as $kind) {
                yield $action.' '.$kind => [$action, $kind];
            }
        }
    }

    #[DataProvider('serviceAuthorizationFailures')]
    public function test_service_authorization_failures_remain_forbidden(string $action, bool $http): void
    {
        $this->enableExecution();
        $plan = $this->plan();
        if ($action === 'executeIdentityChunk') {
            $this->approve($plan);
        }
        $counts = app(CustomerIdentityExecution::class)->summary($plan);
        $execution = $this->mock(CustomerIdentityExecution::class);
        $execution->shouldReceive('summary')->andReturn($counts);
        $execution->shouldReceive($action === 'approveIdentityPlan' ? 'approve' : 'execute')->once()
            ->andThrow($http ? new HttpException(403) : new AuthorizationException);

        $this->confirmation($this->workspace($plan), $plan)->call($action)->assertForbidden();
        self::assertSame(0, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->count());
    }

    public static function serviceAuthorizationFailures(): iterable
    {
        foreach (['approveIdentityPlan', 'executeIdentityChunk'] as $action) {
            yield $action.' authorization' => [$action, false];
            yield $action.' http forbidden' => [$action, true];
        }
    }

    public function test_review_failures_do_not_expose_exceptions_or_block_existing_saved_plan_evidence(): void
    {
        $plan = $this->plan();
        $this->mock(CustomerIdentityExecution::class)->shouldReceive('summary')
            ->andThrow(new RuntimeException('synthetic-private-query-and-customer-details'));
        Log::spy();

        $this->workspace($plan)->assertSeeText('Import results are unavailable. The saved plan and preview remain available.')
            ->assertDontSeeText('synthetic-private-query-and-customer-details')
            ->assertDontSeeHtml('wire:submit="approveIdentityPlan"')->assertDontSeeHtml('wire:click="executeIdentityChunk"')
            ->assertViewHas('identityItems', fn ($items) => $items->total() === 1)
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
        Log::shouldHaveReceived('warning')->once()->with('Customer identity execution could not be completed.', ['exception_class' => RuntimeException::class]);
    }

    private function enableExecution(): void
    {
        self::assertTrue(app()->environment('testing'));
        config(['customer-imports.identity_execution_enabled' => true]);
        self::assertTrue(CustomerIdentityExecutionGate::available());
    }

    private function sourceRows(array $rows): array
    {
        $prefix = 'SYN-A2A-'.Str::uuid();
        $source = [];
        foreach ($rows as $index => $row) {
            $source[] = array_replace([
                'CustomerID' => $prefix.'-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'Name' => 'Synthetic execution identity '.$prefix.' '.($index + 1),
                'Phone' => '07'.str_pad((string) ($index + 1), 8, '0', STR_PAD_LEFT),
            ], $row);
        }

        return $source;
    }

    private function upload(array $rows): UploadedFile
    {
        $source = CustomerImportFixture::csv($rows);
        try {
            return UploadedFile::fake()->createWithContent('synthetic-identity-execution.csv', file_get_contents($source->getPathname()));
        } finally {
            unlink($source->getPathname());
        }
    }

    private function plan(array $rows = [[]]): CustomerImportRun
    {
        $batch = app(CustomerImportPreview::class)->stage($this->upload($this->sourceRows($rows)), $this->admin);

        return app(CustomerIdentityPlanning::class)->prepare($batch, $this->admin, 'ACTIVE');
    }

    private function approve(CustomerImportRun $plan, string $reason = 'Synthetic testing-only identity approval.'): CustomerIdentityApproval
    {
        return app(CustomerIdentityExecution::class)->approve($plan, $this->admin, $plan->plan_hash, $reason, true);
    }

    private function workspace(CustomerImportRun $plan): Testable
    {
        return Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $plan->batch_id)
            ->call('selectIdentityPlan', $plan->id);
    }

    private function confirmation(Testable $component, CustomerImportRun $plan, string $reason = 'Synthetic testing-only identity approval.'): Testable
    {
        return $component->set('expectedHash', $plan->plan_hash)->set('approvalReason', $reason)
            ->set('identityAcknowledged', true);
    }

    private function assertConfirmationCleared(Testable $component): void
    {
        $component->assertSet('expectedHash', '')->assertSet('approvalReason', '')
            ->assertSet('identityAcknowledged', false)->assertSet('paginators.identityOutcomePage', 1);
    }
}
