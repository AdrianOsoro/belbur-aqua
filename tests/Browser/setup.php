<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\ServiceFee;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Tests\Browser\cleanupBrowserFixtures;
use function Tests\Browser\testEnvironmentValue;
use function Tests\Browser\validateBrowserManifest;

// This CLI-only entry point never uses application seeders or migrate:fresh.
try {
    if (PHP_SAPI !== 'cli' || count($argv) !== 2 || ! in_array($argv[1], ['check', 'migrate', 'fixtures', 'cleanup'], true)) {
        throw new RuntimeException('Usage: php tests/Browser/setup.php check|migrate|fixtures|cleanup');
    }

    require __DIR__.'/bootstrap.php';

    if ($argv[1] === 'cleanup') {
        require __DIR__.'/cleanup.php';
        $manifest = json_decode(stream_get_contents(STDIN, 1024 * 1024 + 1), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($manifest)) {
            throw new RuntimeException('Refusing browser cleanup: expected a JSON manifest on stdin.');
        }
        validateBrowserManifest($manifest);
        if (testEnvironmentValue('BROWSER_RUN_PREFIX') !== $manifest['prefix']) {
            throw new RuntimeException('Refusing browser cleanup: manifest does not belong to the current browser invocation.');
        }
    }

    if (! extension_loaded('pdo_pgsql')) {
        throw new RuntimeException('Test setup requires the pdo_pgsql PHP extension.');
    }

    $root = dirname(__DIR__, 2);
    if ($argv[1] === 'check') {
        if (is_file($root.'/public/hot')) {
            throw new RuntimeException('Browser tests require built assets, not public/hot. Stop Vite and remove the stale hot file first.');
        }
        if (! is_file($root.'/public/build/manifest.json')) {
            throw new RuntimeException('Browser assets are missing. Run npm run build before browser tests.');
        }
    }

    $app = require $root.'/bootstrap/app.php';
    $app->beforeBootstrapping(RegisterProviders::class, function ($app): void {
        $config = $app['config'];
        $connection = $config->get('database.connections.pgsql');
        if ($config->get('app.env') !== 'testing' || $config->get('database.default') !== 'pgsql'
            || ! is_array($connection) || ($connection['driver'] ?? null) !== 'pgsql'
            || ($connection['database'] ?? null) !== 'belbur_aqua_test'
            || ! empty($connection['url']) || isset($connection['read']) || isset($connection['write'])) {
            throw new RuntimeException('Laravel resolved an unsafe test environment or database connection.');
        }
        foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT', 'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'] as $field => $name) {
            if ((string) ($connection[$field] ?? '') !== (testEnvironmentValue($name) ?? '')) {
                throw new RuntimeException("Laravel's database {$field} does not match the explicit test environment.");
            }
        }

        // No provider may accidentally resolve a secondary connection from a developer's .env.
        $config->set('database.connections', ['pgsql' => $connection]);
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('mail.default', 'array');
    });
    $app->make(Kernel::class)->bootstrap();

    if (DB::selectOne('SELECT current_database() AS name')->name !== 'belbur_aqua_test') {
        throw new RuntimeException('Connected database is not belbur_aqua_test; no mutations were performed.');
    }
    DB::statement("SET statement_timeout = '10s'");
    DB::statement("SET lock_timeout = '5s'");

    if ($argv[1] === 'cleanup') {
        echo json_encode(cleanupBrowserFixtures($manifest, $app['encrypter']), JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }

    if ($argv[1] === 'migrate') {
        $status = Artisan::call('package:discover', ['--no-interaction' => true]);
        fwrite(STDERR, Artisan::output());
        if ($status !== 0) {
            exit($status);
        }

        $status = Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
        fwrite(STDERR, Artisan::output());
        exit($status);
    }

    if ($argv[1] === 'check') {
        echo "Test environment, database identity and browser assets checked.\n";
        exit(0);
    }

    $fixtures = DB::transaction(function (): array {
        $prefix = 'BROWSER-'.strtoupper(bin2hex(random_bytes(6)));
        $password = bin2hex(random_bytes(24));
        $owned = ['customers' => [], 'connections' => [], 'service_fees' => [], 'account_adjustments' => []];
        $admin = new User;
        $admin->forceFill([
            'name' => $prefix.' Admin',
            'email' => strtolower($prefix).'@example.invalid',
            'password' => $password,
            'email_verified_at' => now(),
            'role' => 'ADMIN',
            'active' => true,
            // The specs read amounts on screen; the eye button's hidden default has its own feature test.
            'hide_amounts' => false,
        ])->save();

        $makeCustomer = function (string $suffix, string $label, string $status = 'ACTIVE', ?string $connectionStatus = null) use ($prefix, &$owned): array {
            $customer = Customer::create([
                'customer_number' => $prefix.'-'.$suffix,
                'name' => $prefix.' '.$label,
                'status' => $status,
            ]);
            $owned['customers'][] = $customer->only(['id', 'customer_number', 'name']);
            $fixture = ['id' => $customer->id, 'number' => $customer->customer_number, 'name' => $customer->name];
            if ($connectionStatus !== null) {
                $connection = Connection::create([
                    'connection_number' => $prefix.'-C'.$suffix,
                    'customer_id' => $customer->id,
                    'status' => $connectionStatus,
                    'zone' => $prefix,
                    'connected_at' => $connectionStatus === 'ACTIVE' ? now()->toDateString() : null,
                ]);
                $owned['connections'][] = $connection->only(['id', 'customer_id', 'connection_number', 'zone']);
                $fixture['connection'] = ['id' => $connection->id, 'number' => $connection->connection_number];
            }

            return $fixture;
        };

        $customers = [
            'owing' => $makeCustomer('OWE', 'Alpha Owing', connectionStatus: 'ACTIVE'),
            'credit' => $makeCustomer('CREDIT', 'Beta Credit', connectionStatus: 'DISCONNECTED'),
            'clear' => $makeCustomer('CLEAR', 'Clear Pending', connectionStatus: 'PENDING'),
            'inactive' => $makeCustomer('INACTIVE', 'Inactive', 'INACTIVE', 'CLOSED'),
            'fee' => $makeCustomer('FEE', 'Fee Payment', connectionStatus: 'PENDING'),
        ];

        foreach (['owing' => ['OPENING_BALANCE', '12500.00'], 'credit' => ['CREDIT_ADJUSTMENT', '75.00']] as $key => [$type, $amount]) {
            $adjustment = AccountAdjustment::create([
                'customer_id' => $customers[$key]['id'],
                'connection_id' => $customers[$key]['connection']['id'],
                'type' => $type,
                'amount' => $amount,
                'adjustment_date' => now()->toDateString(),
                'reason' => $prefix.' browser fixture',
                'reference' => $prefix.'-'.$key,
                'created_by' => $admin->id,
            ]);
            $owned['account_adjustments'][] = $adjustment->only(['id', 'customer_id', 'connection_id', 'created_by', 'reference', 'reason', 'type', 'amount']);
        }

        $fee = ServiceFee::create([
            'connection_id' => $customers['fee']['connection']['id'],
            'standard_fee' => '100.00',
            'piping_fee' => '0.00',
            'assessed_at' => now()->toDateString(),
            'created_by' => $admin->id,
            'notes' => $prefix.' browser fixture',
        ]);
        $owned['service_fees'][] = $fee->only(['id', 'connection_id', 'created_by', 'notes']);

        // Enough real directory rows to put Manage well below the selected-details panel.
        for ($index = 1; $index <= 24; $index++) {
            $number = str_pad((string) $index, 2, '0', STR_PAD_LEFT);
            $customers['scroll'] = $makeCustomer('ROW'.$number, 'Directory '.$number);
        }

        return [
            'version' => 2,
            'database' => 'belbur_aqua_test',
            'prefix' => $prefix,
            'admin' => ['id' => $admin->id, 'email' => $admin->email, 'password' => $password, 'name' => $admin->name],
            'customers' => $customers,
            'owned' => $owned,
            'paymentReference' => $prefix.'-PAYMENT',
            'sessionCookies' => [],
            'activeCount' => 28,
            // The fee customer's unpaid new-service fee is account debt, so it is not "clear".
            'clearCount' => 25,
        ];
    });

    // One committed fixture transaction and one JSON document; the browser runner captures stdout privately.
    echo json_encode($fixtures, JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n");
    exit(1);
}
