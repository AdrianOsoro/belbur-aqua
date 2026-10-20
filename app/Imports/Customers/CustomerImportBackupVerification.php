<?php

namespace App\Imports\Customers;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use stdClass;
use Throwable;

class CustomerImportBackupVerification
{
    private const DOMAIN = 'belbur-aqua/customer-import-backup/manifest/v1';

    /** @return array{payload: array<string, mixed>, manifest_hash: string, archive_hash: string} */
    public function verify(string $leaf): array
    {
        try {
            $this->require($this->safeLeaf($leaf) && str_ends_with($leaf, '.manifest.json'));
            $directory = $this->directory();
            $manifest = $this->readPrivateFile($directory, $leaf, true);
            $document = json_decode($manifest['contents'], false, 128, JSON_THROW_ON_ERROR);
            $this->require($document instanceof stdClass && $this->hasKeys($document, ['payload', 'signature']));
            $this->require($document->payload instanceof stdClass && $document->signature instanceof stdClass);
            $signature = $document->signature;
            $this->require($this->hasKeys($signature, ['algorithm', 'domain', 'value'])
                && $signature->algorithm === 'HMAC-SHA256' && $signature->domain === self::DOMAIN
                && $this->sha256($signature->value));

            $key = config('app.key');
            $this->require(is_string($key));
            $key = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
            $this->require(is_string($key) && strlen($key) === 32);
            $canonical = $this->canonicalJson($document->payload);
            $this->require(hash_equals(hash_hmac('sha256', self::DOMAIN."\0".$canonical, $key), $signature->value));

            $payload = json_decode($canonical, true, 128, JSON_THROW_ON_ERROR);
            $this->validatePayload($payload);
            $archive = $this->readPrivateFile($directory, $payload['archive']['filename']);
            $this->require($archive['bytes'] === $payload['archive']['bytes']
                && hash_equals($payload['archive']['sha256'], $archive['sha256']));
            // An archive hash can take time; freshness is checked again after reading it.
            $this->require($this->recent($payload['completed_utc']));

            return ['payload' => $payload, 'manifest_hash' => $manifest['sha256'], 'archive_hash' => $archive['sha256']];
        } catch (Throwable) {
            throw new AuthorizationException('Customer import backup verification failed.');
        }
    }

    public function digest(string $leaf): string
    {
        return $this->verify($leaf)['manifest_hash'];
    }

    /** @param array<string, mixed> $payload */
    private function validatePayload(array $payload): void
    {
        $this->require(($payload['format'] ?? null) === 'customer-import-backup/v2'
            && ($payload['app_env'] ?? null) === 'local' && ($payload['source_database'] ?? null) === 'belbur_aqua_dev'
            && $this->recent($payload['completed_utc'] ?? null));
        $target = $payload['target_identity'] ?? null;
        $this->require(is_array($target) && ($target['database'] ?? null) === 'belbur_aqua_dev'
            && is_string($target['database_oid'] ?? null)
            && preg_match('/\A[1-9][0-9]{0,9}\z/', $target['database_oid']) === 1
            && (int) $target['database_oid'] <= 4294967295
            && in_array($target['server_address'] ?? null, ['127.0.0.1', '::1'], true)
            && is_int($target['server_port'] ?? null) && $target['server_port'] >= 1 && $target['server_port'] <= 65535);
        $restore = $payload['restore'] ?? null;
        $this->require(is_array($restore) && ($restore['passed'] ?? null) === true
            && ($restore['full_schema_and_data'] ?? null) === true
            && ($restore['schema_ownership_and_acl_restored'] ?? null) === true
            && ($restore['clean_shutdown_confirmed'] ?? null) === true
            && ($restore['existing_table_triggers_disabled'] ?? null) === false);
        $archive = $payload['archive'] ?? null;
        $this->require(is_array($archive) && ($archive['format'] ?? null) === 'pg_dump-custom'
            && $this->safeLeaf($archive['filename'] ?? null) && str_ends_with($archive['filename'], '.dump')
            && $this->sha256($archive['sha256'] ?? null) && is_int($archive['bytes'] ?? null) && $archive['bytes'] > 0);
    }

    private function recent(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/', $value) !== 1) {
            return false;
        }
        $completed = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $value, 'UTC');
        $now = CarbonImmutable::now('UTC');

        return $completed !== null && $completed->format('Y-m-d\TH:i:s.u\Z') === $value
            && $completed->lessThanOrEqualTo($now) && $completed->greaterThanOrEqualTo($now->subHours(24));
    }

    /** @phpstan-assert-if-true =string $value */
    private function safeLeaf(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,160}\z/', $value) === 1
            && ! str_contains($value, '..');
    }

    /** @phpstan-assert-if-true =string $value */
    private function sha256(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    /** @param list<string> $keys */
    private function hasKeys(stdClass $value, array $keys): bool
    {
        $actual = array_keys(get_object_vars($value));
        sort($actual, SORT_STRING);
        sort($keys, SORT_STRING);

        return $actual === $keys;
    }

    private function canonicalJson(mixed $value): string
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);
            $parts = [];
            foreach ($properties as $key => $item) {
                $parts[] = $this->canonicalJson((string) $key).':'.$this->canonicalJson($item);
            }

            return '{'.implode(',', $parts).'}';
        }
        if (is_array($value)) {
            $this->require(array_is_list($value));

            return '['.implode(',', array_map(fn ($item) => $this->canonicalJson($item), $value)).']';
        }
        // V2 uses only integer JSON numbers. Do not approximate Python float encoding.
        $this->require($value === null || is_bool($value) || is_int($value) || is_string($value));

        return str_replace("\x7f", '\u007f', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array{path: string, stat: array<array-key, int>} */
    private function directory(): array
    {
        $this->require(function_exists('posix_geteuid'));
        $owner = posix_geteuid();
        $path = storage_path('app/private/customer-import-backups');
        $this->require(str_starts_with($path, '/'));
        $current = '';
        $stat = false;
        foreach (explode('/', substr($path, 1)) as $part) {
            $this->require($part !== '' && $part !== '.' && $part !== '..');
            $current .= '/'.$part;
            clearstatcache(true, $current);
            $stat = @lstat($current);
            $this->require($stat !== false && ($stat['mode'] & 0170000) === 0040000
                && in_array($stat['uid'], [0, $owner], true) && ($stat['mode'] & 0022) === 0);
        }
        $this->require($stat['uid'] === $owner && ($stat['mode'] & 07777) === 0700);

        return ['path' => $path, 'stat' => $stat];
    }

    /**
     * @param  array{path: string, stat: array<array-key, int>}  $directory
     * @return array{sha256: string, bytes: int, contents: string}
     */
    private function readPrivateFile(array $directory, string $leaf, bool $manifest = false): array
    {
        $this->require($this->safeLeaf($leaf));
        $path = $directory['path'].'/'.$leaf;
        clearstatcache(true, $path);
        $this->require(is_file($path) && ! is_link($path));
        $before = @lstat($path);
        $this->require($this->privateFile($before));
        $stream = @fopen($path, 'rb');
        $this->require($stream !== false);
        try {
            $opened = @fstat($stream);
            $this->require($this->privateFile($opened) && $this->sameFile($before, $opened));
            $this->attest($directory, $path, $opened);
            $contents = '';
            if ($manifest) {
                $this->require($opened['size'] > 0 && $opened['size'] <= 16 * 1024 * 1024);
                $contents = @stream_get_contents($stream, 16 * 1024 * 1024 + 1);
                $this->require(is_string($contents));
                $bytes = strlen($contents);
                $hash = hash('sha256', $contents);
            } else {
                $context = hash_init('sha256');
                $bytes = @hash_update_stream($context, $stream);
                $hash = hash_final($context);
            }
            $after = @fstat($stream);
            $this->require($this->privateFile($after) && $this->sameFile($opened, $after) && $bytes === $opened['size']);
            $this->attest($directory, $path, $after);

            return ['sha256' => $hash, 'bytes' => $bytes, 'contents' => $contents];
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  array<array-key, int>|false  $stat
     *
     * @phpstan-assert-if-true =array<array-key, int> $stat
     */
    private function privateFile(array|false $stat): bool
    {
        return $stat !== false && ($stat['mode'] & 0170000) === 0100000 && $stat['uid'] === posix_geteuid()
            && ($stat['mode'] & 07777) === 0600 && $stat['nlink'] === 1;
    }

    /**
     * @param  array<array-key, int>  $left
     * @param  array<array-key, int>  $right
     */
    private function sameFile(array $left, array $right): bool
    {
        foreach (['dev', 'ino', 'size', 'mtime', 'ctime'] as $key) {
            if ($left[$key] !== $right[$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{path: string, stat: array<array-key, int>}  $directory
     * @param  array<array-key, int>  $expected
     */
    private function attest(array $directory, string $path, array $expected): void
    {
        $fresh = $this->directory();
        $this->require($fresh['path'] === $directory['path']
            && $fresh['stat']['dev'] === $directory['stat']['dev'] && $fresh['stat']['ino'] === $directory['stat']['ino']);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $this->require($this->privateFile($stat) && $this->sameFile($expected, $stat));
    }

    /** @phpstan-assert true $condition */
    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new AuthorizationException('Customer import backup verification failed.');
        }
    }
}
