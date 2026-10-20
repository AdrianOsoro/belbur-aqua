<?php

namespace Tests\Unit;

use App\Models\CustomerIdentityLocalAuthorization;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Shared-service CI must still prove that local import cannot authorize a container/remote server. */
final class CustomerIdentityEnvironmentBoundaryTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('nonLoopbackAddresses')]
    public function test_database_rejects_local_import_authorization_for_non_loopback_servers(string $address): void
    {
        self::assertTrue(app()->environment('testing'));
        self::assertSame('belbur_aqua_test', DB::selectOne('SELECT current_database() AS name')->name);
        $administrator = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        $before = CustomerIdentityLocalAuthorization::query()->count();
        try {
            DB::transaction(fn () => CustomerIdentityLocalAuthorization::query()->create([
                'authorized_by' => $administrator->id, 'environment' => 'local', 'database_name' => 'belbur_aqua_dev',
                'database_oid' => '1', 'server_address' => $address, 'server_port' => 5432,
                'enabled' => true, 'backup_manifest' => 'synthetic-boundary.manifest.json',
                'backup_sha256' => str_repeat('a', 64), 'verification_hash' => str_repeat('b', 64),
                'source_checksum' => str_repeat('c', 64), 'pilot_selection_hash' => str_repeat('d', 64),
                'issued_at' => now()->subSecond(), 'expires_at' => now()->addHour(),
            ]));
            self::fail('Local import authorization must reject a non-loopback server.');
        } catch (QueryException $exception) {
            self::assertSame('23514', $exception->errorInfo[0] ?? null);
            self::assertStringContainsString('customer_identity_local_authorizations_context', $exception->getMessage());
        }
        self::assertSame($before, CustomerIdentityLocalAuthorization::query()->count());
    }

    public static function nonLoopbackAddresses(): iterable
    {
        yield 'Docker bridge' => ['172.18.0.2'];
        yield 'private LAN' => ['192.168.1.10'];
        yield 'nonlocal IPv4' => ['203.0.113.10'];
        yield 'hostname instead of numeric loopback' => ['localhost'];
    }
}
