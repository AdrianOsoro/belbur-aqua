<?php

namespace Tests\IdentityLocalWorker;

use App\Imports\Customers\CustomerIdentityLocalImport;
use App\Models\Customer;
use App\Models\CustomerIdentityApproval;
use App\Models\CustomerIdentityOutcome;
use App\Models\CustomerIdentityPermit;
use App\Models\CustomerImportRun;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Tests\Support\CustomerIdentityOwnedLocalDatabase;
use Throwable;

function emit(array $event): void
{
    echo json_encode($event, JSON_THROW_ON_ERROR)."\n";
    flush();
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    try {
        $runner = CustomerIdentityOwnedLocalDatabase::assertRunner();
        stream_set_timeout(STDIN, 25);
        $request = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($request) || ! is_array($request['ownership'] ?? null)
            || ($request['ownership']['root'] ?? null) !== $runner['root']
            || ($request['ownership']['directory'] ?? null) !== $runner['directory']
            || ($request['ownership']['port'] ?? null) !== $runner['port']
            || ! is_string($request['ownership']['oid'] ?? null)
            || ! in_array($request['pause'] ?? null, ['none', 'outcome', 'checked'], true)
            || ! is_int($request['limit'] ?? null) || $request['limit'] < 1 || $request['limit'] > 100
            || ! is_string($request['marker'] ?? null) || ! str_starts_with($request['marker'], 'SYN-A2B-')) {
            throw new RuntimeException('Worker requires a verified owned local identity request.');
        }
        $rootConfiguration = CustomerIdentityOwnedLocalDatabase::configuration('belbur_aqua_test');
        $localConfiguration = CustomerIdentityOwnedLocalDatabase::configuration('belbur_aqua_dev');
        Facade::clearResolvedInstances();
        $app = require $runner['root'].'/bootstrap/app.php';
        $app->beforeBootstrapping(RegisterProviders::class, function ($app) use ($rootConfiguration, $localConfiguration): void {
            // Boot as testing first, exactly as the parent does, without loading local website state.
            $app->detectEnvironment(fn () => 'testing');
            $app['config']->set('app.env', 'testing');
            $app['config']->set('database.default', 'identity_local_worker_root');
            $app['config']->set('database.connections', [
                'identity_local_worker_root' => $rootConfiguration,
                CustomerIdentityOwnedLocalDatabase::CONNECTION => $localConfiguration,
            ]);
            $app['config']->set('customer-imports.identity_execution_enabled', false);
            $app['config']->set('cache.default', 'array');
            $app['config']->set('session.driver', 'array');
            $app['config']->set('logging.default', 'stderr');
        });
        $app->make(Kernel::class)->bootstrap();
        CustomerIdentityOwnedLocalDatabase::verify(DB::connection(), 'belbur_aqua_test');
        $connection = DB::connection(CustomerIdentityOwnedLocalDatabase::CONNECTION);
        CustomerIdentityOwnedLocalDatabase::verify($connection, 'belbur_aqua_dev', $request['ownership']);
        CustomerIdentityOwnedLocalDatabase::protect($connection);
        DB::setDefaultConnection(CustomerIdentityOwnedLocalDatabase::CONNECTION);
        $app->instance('env', 'local');
        config(['app.env' => 'local', 'customer-imports.identity_local_enabled' => true]);
        DB::statement("SET statement_timeout = '25s'");
        DB::statement("SET lock_timeout = '20s'");

        $permit = CustomerIdentityPermit::query()->findOrFail($request['permit']);
        $approval = CustomerIdentityApproval::query()->findOrFail($permit->approval_id);
        $actor = User::query()->findOrFail($request['actor']);
        $plan = CustomerImportRun::query()->findOrFail($approval->run_id);
        $items = $plan->items()->orderBy('id')->get()->keyBy('id');
        $item = $items->get($request['pause_item']);
        if ($actor->name !== $request['marker'] || $actor->email !== strtolower($request['marker']).'@example.invalid'
            || ! $actor->active || $actor->role !== 'ADMIN' || $permit->approved_by !== $actor->id
            || $approval->approved_by !== $actor->id || $plan->created_by !== $actor->id
            || $item === null || ! in_array($item->id, $permit->item_ids, true)
            || $items->contains(fn ($candidate): bool => ! str_starts_with((string) $candidate->legacy_customer_id, $request['marker'].'-'))) {
            throw new RuntimeException('Synthetic local worker ownership does not match the saved evidence.');
        }
        $pid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $held = false;
        $pause = function (string $point) use ($permit, $plan, $items, $item, $pid, &$held): void {
            if ($held) {
                return;
            }
            $held = true;
            if (DB::connection()->transactionLevel() !== 1 || ! DB::connection()->getPdo()->inTransaction()) {
                throw new RuntimeException('The pause must be inside exactly one real item transaction.');
            }
            emit([
                'event' => 'held', 'pid' => $pid, 'level' => DB::connection()->transactionLevel(),
                'point' => $point, 'item_id' => $item->id, 'legacy' => $item->legacy_customer_id,
                'visible' => [
                    'customers' => DB::table('customers')->whereIn('legacy_customer_id', $items->pluck('legacy_customer_id')->all())->count(),
                    'bindings' => DB::table('customer_identity_bindings')->where('run_id', $plan->id)->count(),
                    'outcomes' => DB::table('customer_identity_outcomes')->where('approval_id', $permit->approval_id)->count(),
                ],
            ]);
            if (trim((string) fgets(STDIN)) !== 'release') {
                throw new RuntimeException('Synthetic local worker interrupted before its item committed.');
            }
        };
        $customerAttempts = [];
        Customer::creating(function (Customer $customer) use (&$customerAttempts): void {
            $customerAttempts[] = $customer->legacy_customer_id;
        });
        if ($request['pause'] === 'outcome') {
            // The customer, binding AND outcome exist here, but none has committed for this item.
            CustomerIdentityOutcome::created(function (CustomerIdentityOutcome $outcome) use ($permit, $item, $pause): void {
                if ($outcome->approval_id === $permit->approval_id && $outcome->run_item_id === $item->id) {
                    $pause('outcome');
                }
            });
        } elseif ($request['pause'] === 'checked') {
            DB::listen(function (QueryExecuted $query) use ($item, $pause, &$held): void {
                $sql = strtolower($query->sql);
                if (! $held && str_starts_with($sql, 'select') && str_contains($sql, 'from "customers"')
                    && str_contains($sql, '"legacy_customer_id" =') && str_contains($sql, 'for update')
                    && in_array($item->legacy_customer_id, $query->bindings, true)) {
                    $pause('checked');
                }
            });
        }
        emit(['event' => 'attempting', 'pid' => $pid, 'level' => DB::connection()->transactionLevel(), 'environment' => app()->environment()]);
        // The only execution entry point used by this worker is the supported local wrapper.
        $receipt = app(CustomerIdentityLocalImport::class)->execute($permit, $actor, $request['limit']);
        CustomerIdentityOwnedLocalDatabase::verify(DB::connection(), 'belbur_aqua_dev', $request['ownership']);
        emit([
            'event' => 'done', 'pid' => $pid, 'receipt_id' => $receipt->id, 'status' => $receipt->status,
            'customer_attempts' => $customerAttempts,
            'level' => DB::connection()->transactionLevel(), 'probe' => (int) DB::selectOne('SELECT 1 AS value')->value,
        ]);
        DB::disconnect();
        DB::disconnect('identity_local_worker_root');
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception::class.': synthetic local worker failed; SQLSTATE '.($exception instanceof QueryException ? ($exception->errorInfo[0] ?? 'unknown') : 'not-sql')
            .($exception::class === RuntimeException::class ? '; '.$exception->getMessage() : '')."\n");
        exit(1);
    }
}
