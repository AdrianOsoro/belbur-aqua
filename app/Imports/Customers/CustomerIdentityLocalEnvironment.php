<?php

namespace App\Imports\Customers;

use App\Models\CustomerIdentityLocalAuthorization as LocalAuthorization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

class CustomerIdentityLocalEnvironment
{
    public function __construct(private readonly CustomerImportBackupVerification $backups) {}

    public static function configured(): bool
    {
        return config('customer-imports.identity_local_enabled') === true && self::targetConfigured();
    }

    /** @return array{database: string, database_oid: string, server_address: string, server_port: int} */
    public function identity(): array
    {
        try {
            if (! self::targetConfigured()) {
                throw $this->denied();
            }
            $connection = DB::connection();
            $prefix = 'database.connections.'.config('database.default').'.';
            // A previously resolved connection must agree with the current configuration too.
            if ($connection->getDriverName() !== 'pgsql'
                || $connection->getConfig('database') !== 'belbur_aqua_dev'
                || $connection->getConfig('host') !== config($prefix.'host')
                || (int) $connection->getConfig('port') !== (int) config($prefix.'port')
                || ! in_array($connection->getConfig('url'), [null, ''], true)
                || $connection->getConfig('read') !== null || $connection->getConfig('write') !== null) {
                throw $this->denied();
            }
            // Use the writer PDO, not a read replica or a configured database-name assertion.
            $statement = $connection->getPdo()->query(<<<'SQL'
                SELECT current_database() AS database,
                    (SELECT oid::text FROM pg_catalog.pg_database WHERE datname = current_database()) AS database_oid,
                    host(inet_server_addr()) AS server_address, inet_server_port() AS server_port
                SQL);
            $identity = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
            if (! is_array($identity) || ($identity['database'] ?? null) !== 'belbur_aqua_dev'
                || ! is_string($identity['database_oid'] ?? null)
                || preg_match('/\A[1-9][0-9]{0,9}\z/', $identity['database_oid']) !== 1
                || (int) $identity['database_oid'] > 4294967295
                || ($identity['server_address'] ?? null) !== config($prefix.'host')
                || ! in_array($identity['server_address'], ['127.0.0.1', '::1'], true)
                || (! is_int($identity['server_port'] ?? null) && ! is_string($identity['server_port'] ?? null))
                || ! ctype_digit((string) $identity['server_port'])
                || (int) $identity['server_port'] !== (int) config($prefix.'port')) {
                throw $this->denied();
            }

            return [
                'database' => $identity['database'], 'database_oid' => $identity['database_oid'],
                'server_address' => $identity['server_address'], 'server_port' => (int) $identity['server_port'],
            ];
        } catch (Throwable) {
            throw $this->denied();
        }
    }

    public function current(bool $lock = false): ?LocalAuthorization
    {
        if (! self::configured()) {
            return null;
        }
        $identity = $this->identity();
        $connection = DB::connection();
        if (! $connection->getSchemaBuilder()->hasTable((new LocalAuthorization)->getTable())) {
            return null;
        }
        $query = LocalAuthorization::on($connection->getName())->useWritePdo()->orderByDesc('issued_at')->orderByDesc('id');
        if ($lock) {
            $query->sharedLock();
        }
        // Never filter enabled/expiry/target before selecting: the latest row can revoke older grants.
        $grant = $query->first();
        $issued = $grant?->getAttribute('issued_at');
        $expires = $grant?->getAttribute('expires_at');
        $now = CarbonImmutable::now('UTC');
        if ($grant === null || ! $grant->enabled || ! $this->matches($grant, $identity)
            || ! ($issued instanceof CarbonImmutable) || ! ($expires instanceof CarbonImmutable)
            || $issued->greaterThan($now) || ! $expires->greaterThan($now)
            || $expires->greaterThan($issued->addHours(24))
            || ! is_string($grant->backup_manifest) || strlen($grant->backup_manifest) > 161
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,160}\.manifest\.json\z/', $grant->backup_manifest) !== 1
            || str_contains($grant->backup_manifest, '..')
            || ! $this->checksum($grant->backup_sha256) || ! $this->checksum($grant->verification_hash)
            || ! $this->checksum($grant->source_checksum) || ! $this->checksum($grant->pilot_selection_hash)) {
            return null;
        }
        $administrator = User::on($connection->getName())->useWritePdo()->whereKey($grant->authorized_by);
        if ($lock) {
            $administrator->sharedLock();
        }
        $authorizer = $administrator->first();

        return $authorizer !== null && $authorizer->active && $authorizer->role === 'ADMIN' ? $grant : null;
    }

    public function assertCurrent(bool $lock = false): LocalAuthorization
    {
        try {
            $grant = $this->current($lock);
            if ($grant !== null) {
                return $grant;
            }
        } catch (Throwable) {
            // Database failures must not expose connection details or make authorization permissive.
        }

        throw $this->denied();
    }

    public function authorize(User $actor, string $manifestLeaf, string $sourceChecksum, string $pilotSelectionHash, bool $enabled = true): LocalAuthorization
    {
        try {
            if (PHP_SAPI !== 'cli' || ! self::targetConfigured()) {
                throw $this->denied();
            }
            $identity = $this->identity();
            $verified = null;
            if ($enabled) {
                if (! $this->checksum($sourceChecksum) || ! $this->checksum($pilotSelectionHash)) {
                    throw $this->denied();
                }
                $verified = $this->backups->verify($manifestLeaf);
                if ($verified['payload']['target_identity']['database'] !== $identity['database']
                    || $verified['payload']['target_identity']['database_oid'] !== $identity['database_oid']
                    || $verified['payload']['target_identity']['server_address'] !== $identity['server_address']
                    || $verified['payload']['target_identity']['server_port'] !== $identity['server_port']) {
                    throw $this->denied();
                }
            }

            return DB::connection()->transaction(function () use ($actor, $manifestLeaf, $sourceChecksum, $pilotSelectionHash, $enabled, $identity, $verified): LocalAuthorization {
                if ($this->identity() !== $identity) {
                    throw $this->denied();
                }
                $connection = DB::connection();
                if (! $connection->getSchemaBuilder()->hasTable((new LocalAuthorization)->getTable())) {
                    throw $this->denied();
                }
                $administrator = User::on($connection->getName())->useWritePdo()->whereKey($actor->getKey())->sharedLock()->first();
                if ($administrator === null || ! $administrator->active || $administrator->role !== 'ADMIN') {
                    throw $this->denied();
                }
                $previous = null;
                if (! $enabled) {
                    $previous = LocalAuthorization::on($connection->getName())->useWritePdo()
                        ->orderByDesc('issued_at')->orderByDesc('id')->sharedLock()->first();
                    if ($previous !== null && ! $this->matches($previous, $identity)) {
                        $previous = null;
                    }
                }
                $issued = CarbonImmutable::now('UTC');
                if ($verified !== null && CarbonImmutable::parse($verified['payload']['completed_utc'], 'UTC')->lessThan($issued->subHours(24))) {
                    throw $this->denied();
                }

                return LocalAuthorization::on($connection->getName())->create([
                    'authorized_by' => $administrator->id, 'environment' => 'local',
                    'database_name' => $identity['database'], 'database_oid' => $identity['database_oid'],
                    'server_address' => $identity['server_address'], 'server_port' => $identity['server_port'],
                    'enabled' => $enabled,
                    'backup_manifest' => $enabled ? $manifestLeaf : $previous?->backup_manifest,
                    'backup_sha256' => $enabled ? $verified['archive_hash'] : $previous?->backup_sha256,
                    'verification_hash' => $enabled ? $verified['manifest_hash'] : $previous?->verification_hash,
                    'source_checksum' => $enabled ? $sourceChecksum : $previous?->source_checksum,
                    'pilot_selection_hash' => $enabled ? $pilotSelectionHash : $previous?->pilot_selection_hash,
                    'issued_at' => $issued, 'expires_at' => $issued->addHours(24),
                ]);
            });
        } catch (Throwable) {
            throw $this->denied();
        }
    }

    private static function targetConfigured(): bool
    {
        if (! app()->environment('local') || config('app.env') !== 'local') {
            return false;
        }
        $name = config('database.default');
        if (! is_string($name) || $name === '') {
            return false;
        }
        $connection = config('database.connections.'.$name);
        $port = is_array($connection) ? ($connection['port'] ?? null) : null;

        return is_array($connection) && ($connection['driver'] ?? null) === 'pgsql'
            && ($connection['database'] ?? null) === 'belbur_aqua_dev'
            && in_array($connection['host'] ?? null, ['127.0.0.1', '::1'], true)
            && (is_string($port) || is_int($port)) && ctype_digit((string) $port) && (int) $port >= 1 && (int) $port <= 65535
            && in_array($connection['url'] ?? null, [null, ''], true)
            && ! array_key_exists('read', $connection) && ! array_key_exists('write', $connection);
    }

    /** @param array{database: string, database_oid: string, server_address: string, server_port: int} $identity */
    private function matches(LocalAuthorization $grant, array $identity): bool
    {
        return $grant->getAttribute('environment') === 'local' && $grant->database_name === $identity['database']
            && $grant->database_oid === $identity['database_oid'] && $grant->server_address === $identity['server_address']
            && $grant->server_port === $identity['server_port'];
    }

    private function checksum(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    private function denied(): AuthorizationException
    {
        return new AuthorizationException('Customer import is not authorized for this environment.');
    }
}
