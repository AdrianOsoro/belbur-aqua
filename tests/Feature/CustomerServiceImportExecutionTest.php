<?php

namespace Tests\Feature;

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Imports\Customers\CustomerServiceImportExecution;
use App\Imports\Customers\CustomerServiceImportPlanning;
use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

final class CustomerServiceImportExecutionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
        config([
            'customer-imports.identity_execution_enabled' => true,
            'customer-imports.service_execution_enabled' => true,
        ]);
        $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    }

    public function test_approved_service_plan_imports_connection_meter_installation_and_status_history_atomically_while_preserving_hold_and_financial_isolation(): void
    {
        [$batch, $identityRun] = $this->boundIdentity([[
            'CustomerID' => 'SYNTHETIC-SERVICE-001',
            'Name' => 'Synthetic service customer',
            'Phone' => '0700000001',
            'MeterNo' => 'SYNTHETIC-METER-001',
            'Zone' => 'North',
            'Address' => 'Synthetic address',
            'ConnectionDate' => '2024-01-15',
            'OpeningReading' => '123.4500',
            'Status' => 'ACTIVE',
            'DisconnectedDate' => '2024-05-01',
            'DisconnectedReason' => 'Synthetic disconnection',
            'DisconnectedBy' => 'Legacy operator',
            'DisconnectedNote' => 'Synthetic note',
            'ReconnectedDate' => '2024-06-01',
        ]]);
        $customer = Customer::query()->where('legacy_customer_id', 'SYNTHETIC-SERVICE-001')->sole();
        self::assertTrue($customer->migration_hold);

        $plan = app(CustomerServiceImportPlanning::class)->prepare($identityRun, $this->admin);
        self::assertSame(['total' => 1, 'ready' => 1, 'review_required' => 0, 'blocked' => 0], $plan->planned_payload['summary']);
        $approval = app(CustomerServiceImportExecution::class)->approve($plan, $this->admin, $plan->plan_hash, 'Synthetic Stage B approval', true);
        $execution = app(CustomerServiceImportExecution::class);

        $result = $execution->execute($plan, $approval, $this->admin);

        self::assertSame(['total' => 1, 'created' => 1, 'identical_retry' => 0, 'conflict' => 0, 'skipped' => 0, 'pending' => 0], $result);
        self::assertSame(1, Connection::query()->where('customer_id', $customer->id)->count());
        self::assertSame(1, Meter::query()->where('meter_number', 'SYNTHETIC-METER-001')->count());
        $connection = Connection::query()->where('customer_id', $customer->id)->sole();
        $installation = MeterInstallation::query()->where('connection_id', $connection->id)->sole();
        self::assertSame('2024-01-15', $connection->connected_at);
        self::assertSame('ACTIVE', $connection->status);
        self::assertSame('2024-01-15', $installation->installed_at->toDateString());
        self::assertSame('123.4500', $installation->initial_reading);
        self::assertSame(['DISCONNECTION', 'RECONNECTION'], ConnectionStatusEvent::query()->where('connection_id', $connection->id)->orderBy('id')->pluck('event_type')->all());
        self::assertSame(['2024-05-01', '2024-06-01'], ConnectionStatusEvent::query()->where('connection_id', $connection->id)->orderBy('id')->get()->map(fn ($event) => $event->effective_date->toDateString())->all());
        self::assertTrue($customer->fresh()->migration_hold);
        self::assertSame(0, Bill::query()->count());
        self::assertSame(0, Payment::query()->count());
        self::assertSame(0, AccountAdjustment::query()->count());

        try {
            DB::transaction(fn () => ConnectionStatusEvent::query()->create([
                'connection_id' => $connection->id, 'event_type' => 'DISCONNECTION',
                'effective_date' => '2024-07-01', 'reason' => 'Direct write must be blocked',
                'reconnection_fee' => null, 'created_by' => $this->admin->id,
            ]));
            self::fail('Held-customer status events require the approved service or lifecycle context.');
        } catch (QueryException $exception) {
            self::assertSame('23514', $exception->errorInfo[0]);
        }

        $reconciliation = $execution->reconcile($plan, $approval, $this->admin);
        self::assertSame('PASSED', $reconciliation->status);
        self::assertSame(0, $reconciliation->report['service_mismatches']);
        self::assertSame(0, $reconciliation->report['held_customer_mismatches']);
        self::assertSame(0, $reconciliation->report['unexpected_financial_records']);

        // Replaying an already completed approved chunk is evidence-only and creates no duplicate service.
        self::assertSame($result, $execution->execute($plan, $approval, $this->admin));
        self::assertSame(1, Connection::query()->where('customer_id', $customer->id)->count());
        self::assertSame(1, MeterInstallation::query()->where('connection_id', $connection->id)->count());
    }

    public function test_execution_commits_rows_independently_and_resumes_without_duplicate_service_records(): void
    {
        [, $identityRun] = $this->boundIdentity([
            ['CustomerID' => 'SYNTHETIC-RESUME-001', 'Name' => 'Resume customer one', 'Phone' => '0700000011', 'MeterNo' => 'SYNTHETIC-RESUME-METER-001', 'ConnectionDate' => '2024-01-15', 'OpeningReading' => '1.0000', 'Status' => 'ACTIVE'],
            ['CustomerID' => 'SYNTHETIC-RESUME-002', 'Name' => 'Resume customer two', 'Phone' => '0700000012', 'MeterNo' => 'SYNTHETIC-RESUME-METER-002', 'ConnectionDate' => '2024-01-16', 'OpeningReading' => '2.0000', 'Status' => 'ACTIVE'],
        ]);
        $plan = app(CustomerServiceImportPlanning::class)->prepare($identityRun, $this->admin);
        $approval = app(CustomerServiceImportExecution::class)->approve($plan, $this->admin, $plan->plan_hash, 'Resume synthetic service import', true);
        $execution = app(CustomerServiceImportExecution::class);

        $firstChunk = $execution->execute($plan, $approval, $this->admin, 1);
        self::assertSame(1, $firstChunk['created']);
        self::assertSame(1, $firstChunk['pending']);
        self::assertSame(1, Connection::query()->count());

        $secondChunk = $execution->execute($plan, $approval, $this->admin, 1);
        self::assertSame(2, $secondChunk['created']);
        self::assertSame(0, $secondChunk['pending']);
        self::assertSame(2, Connection::query()->count());
        self::assertSame(2, MeterInstallation::query()->count());
    }

    public function test_conflicting_duplicate_meter_rows_are_saved_for_review_and_never_written(): void
    {
        [, $identityRun] = $this->boundIdentity([
            ['CustomerID' => 'SYNTHETIC-SERVICE-002', 'Name' => 'Synthetic service two', 'Phone' => '0700000002', 'MeterNo' => 'SYNTHETIC-SHARED', 'ConnectionDate' => '2024-01-15', 'OpeningReading' => '1.0000', 'Status' => 'ACTIVE'],
            ['CustomerID' => 'SYNTHETIC-SERVICE-003', 'Name' => 'Synthetic service three', 'Phone' => '0700000003', 'MeterNo' => 'SYNTHETIC-SHARED', 'ConnectionDate' => '2024-01-16', 'OpeningReading' => '2.0000', 'Status' => 'ACTIVE'],
        ]);

        $plan = app(CustomerServiceImportPlanning::class)->prepare($identityRun, $this->admin);
        self::assertSame(0, $plan->planned_payload['summary']['ready']);
        self::assertSame(2, $plan->planned_payload['summary']['blocked']);
        self::assertSame(2, $plan->items()->count());

        $approval = app(CustomerServiceImportExecution::class)->approve($plan, $this->admin, $plan->plan_hash, 'Review conflicting synthetic meter records', true);
        $result = app(CustomerServiceImportExecution::class)->execute($plan, $approval, $this->admin);

        self::assertSame(2, $result['skipped']);
        self::assertSame(0, Connection::query()->count());
        self::assertSame(0, Meter::query()->count());
        self::assertSame(0, MeterInstallation::query()->count());
    }

    public function test_direct_connection_and_installation_writes_for_a_held_customer_are_rejected_without_service_context(): void
    {
        [$batch, $identityRun] = $this->boundIdentity([[
            'CustomerID' => 'SYNTHETIC-SERVICE-004', 'Name' => 'Synthetic held customer', 'Phone' => '0700000004',
            'MeterNo' => 'SYNTHETIC-METER-004', 'ConnectionDate' => '2024-01-15', 'OpeningReading' => '1.0000', 'Status' => 'ACTIVE',
        ]]);
        $customer = Customer::query()->where('legacy_customer_id', 'SYNTHETIC-SERVICE-004')->sole();
        self::assertTrue($customer->migration_hold);

        try {
            DB::transaction(fn () => Connection::query()->create(['customer_id' => $customer->id, 'connected_at' => '2024-01-15', 'status' => 'ACTIVE']));
            self::fail('Held-customer connection writes must require a saved service plan and approval context.');
        } catch (QueryException $exception) {
            self::assertSame('23514', $exception->errorInfo[0]);
        }
        self::assertSame(0, Connection::query()->where('customer_id', $customer->id)->count());
    }

    /** @param list<array<string, mixed>> $rows
     * @return array{CustomerImportBatch, CustomerImportRun}
     */
    private function boundIdentity(array $rows): array
    {
        $batch = app(CustomerImportPreview::class)->stage(CustomerImportFixture::csv($rows), $this->admin);
        $identityPlan = app(CustomerIdentityPlanning::class)->prepare($batch, $this->admin, 'ACTIVE');
        $approval = app(CustomerIdentityExecution::class)->approve($identityPlan, $this->admin, $identityPlan->plan_hash, 'Synthetic identity prerequisite', true);
        app(CustomerIdentityExecution::class)->execute($approval, $this->admin, 25);

        return [$batch, $identityPlan];
    }
}
