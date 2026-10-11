<?php

namespace Tests\Support;

use App\Models\Customer;
use App\Services\AccountService;
use Illuminate\Foundation\Application;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\PaginationState;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Existing-schema tests deliberately do not use RefreshDatabase. */
abstract class AccountSnapshotTestCase extends TestCase
{
    protected array $configuration;

    protected AccountSnapshotFixture $fixture;

    protected AccountService $service;

    protected function setUp(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Requires pdo_pgsql and the scheduled PostgreSQL test schema.');
        }
        $this->configuration = AccountSnapshotDatabase::configuration();
        parent::setUp();
        $this->fixture = AccountSnapshotFixture::create();
        $this->service = app(AccountService::class);
    }

    public function createApplication(): Application
    {
        return AccountSnapshotDatabase::boot($this->configuration);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->fixture)) {
                $this->fixture->cleanup();
            }
        } finally {
            if (isset($this->fixture)) {
                PaginationState::resolveUsing($this->app);
                DB::disconnect();
            }
            parent::tearDown();
        }
    }

    protected function capture(callable $callback): array
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $result = $callback();
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        return [$result, $queries];
    }

    protected function page(Customer $customer, int $page, int $perPage = 7, string $pageName = 'snapshotPage')
    {
        LengthAwarePaginator::currentPageResolver(fn (string $name) => $name === $pageName ? $page : 1);

        return $this->service->paginatedLedger($customer, $perPage, $pageName);
    }

    protected function fullLedger(Customer $customer): array
    {
        return $this->service->ledger($customer)->map(function (array $row): array {
            $row['date'] = $row['date']->toDateString();

            return $row;
        })->all();
    }
}
