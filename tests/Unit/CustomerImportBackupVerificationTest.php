<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerImportBackupVerification;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Plain PHPUnit: no Laravel bootstrap, environment files, database, backup commands, or real data. */
final class CustomerImportBackupVerificationTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';

    private const DOMAIN = 'belbur-aqua/customer-import-backup/manifest/v1';

    private const MANIFEST = 'synthetic.manifest.json';

    private const ARCHIVE = 'synthetic.dump';

    private const ARCHIVE_CONTENTS = "PGDMP synthetic unit fixture; not a restorable database.\n";

    // Independent Python json.dumps(sort_keys=True, separators=(',', ':'), ensure_ascii=True)
    // + hmac.new(KEY, DOMAIN + b'\0' + canonical, hashlib.sha256). No operational APP_KEY is used.
    private const PYTHON_CANONICAL_PAYLOAD = <<<'JSON'
{"app_env":"local","archive":{"bytes":57,"filename":"synthetic.dump","format":"pg_dump-custom","sha256":"89bb87bbd1d1e084beb9e9d077da6950b60751c8a1f9cd016397d103730627c4"},"completed_utc":"2030-06-15T12:00:00.123456Z","format":"customer-import-backup/v2","restore":{"clean_shutdown_confirmed":true,"existing_table_triggers_disabled":false,"full_schema_and_data":true,"passed":true,"schema_ownership_and_acl_restored":true},"source_database":"belbur_aqua_dev","synthetic_metadata":{"10":"ten","2":"two","a":"/synthetic/\u00e9/\ud83d\udca7\n\t\u0000\u007f\u2028\u2029","z":[null,true,false,0,-1,4294967295,{},[]],"\u00e9":{"a":1,"z":2},"\ud83d\udca7":"water"},"target_identity":{"database":"belbur_aqua_dev","database_oid":"12345","server_address":"127.0.0.1","server_port":5432}}
JSON;

    private const PYTHON_SIGNATURE = 'b5584eafbad788e36ea6522de7be57442920b4346ed94b65ba750b2ee6ae61e4';

    private Container $previousContainer;

    private mixed $previousTestNow;

    private Container $container;

    private Repository $config;

    private CustomerImportBackupVerification $verification;

    private string $fixtureRoot;

    private string $storageRoot;

    private string $backupDirectory;

    /** @var array<string, true> */
    private array $temporaryFiles = [];

    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousTestNow = CarbonImmutable::getTestNow();
        if (! function_exists('posix_geteuid')) {
            self::markTestSkipped('Backup verification requires POSIX ownership checks.');
        }

        $this->container = new class extends Container
        {
            public function storagePath(string $path = ''): string
            {
                return $this->make('path.storage').($path === '' ? '' : '/'.$path);
            }
        };
        $this->config = new Repository(['app' => ['key' => 'base64:'.base64_encode(self::KEY)]]);
        $this->container->instance('config', $this->config);
        Container::setInstance($this->container);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2030-06-15T12:00:00.123456Z'));
        $this->verification = new CustomerImportBackupVerification;
        self::assertFalse($this->container->bound('db'));
    }

    protected function tearDown(): void
    {
        try {
            // Only exact paths created by this test are removed; never traverse a storage tree.
            foreach ($this->temporaryDirectories as $path) {
                if (is_dir($path) && ! is_link($path)) {
                    self::assertTrue(chmod($path, 0700));
                }
            }
            foreach (array_reverse(array_keys($this->temporaryFiles)) as $path) {
                if (is_link($path) || is_file($path)) {
                    self::assertTrue(unlink($path));
                }
            }
            foreach (array_reverse($this->temporaryDirectories) as $path) {
                self::assertTrue(rmdir($path));
            }
        } finally {
            CarbonImmutable::setTestNow($this->previousTestNow);
            Container::setInstance($this->previousContainer);
            parent::tearDown();
        }
    }

    #[DataProvider('compatibleKeys')]
    public function test_python_hmac_is_compatible_and_digest_hashes_the_exact_manifest_bytes(string $key): void
    {
        $this->fixture();
        $this->config->set('app.key', $key);
        $payload = json_decode(self::PYTHON_CANONICAL_PAYLOAD, false, 128, JSON_THROW_ON_ERROR);
        // Reorder the wire payload and use noncanonical whitespace/Unicode while retaining Python's signature.
        $payload = (object) array_reverse(get_object_vars($payload), true);
        $contents = json_encode([
            'signature' => ['value' => self::PYTHON_SIGNATURE, 'domain' => self::DOMAIN, 'algorithm' => 'HMAC-SHA256'],
            'payload' => $payload,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $this->writePrivateFile(self::MANIFEST, $contents);

        $result = $this->verification->verify(self::MANIFEST);

        self::assertSame(json_decode(self::PYTHON_CANONICAL_PAYLOAD, true, 128, JSON_THROW_ON_ERROR), $result['payload']);
        self::assertSame(hash('sha256', self::ARCHIVE_CONTENTS), $result['archive_hash']);
        self::assertSame(hash('sha256', $contents), $result['manifest_hash']);
        self::assertSame($result['manifest_hash'], $this->verification->digest(self::MANIFEST));
    }

    public static function compatibleKeys(): iterable
    {
        yield 'raw synthetic key' => [self::KEY];
        yield 'Laravel base64 synthetic key' => ['base64:'.base64_encode(self::KEY)];
    }

    public function test_archive_is_rehashed_even_when_tampered_bytes_have_the_same_length(): void
    {
        $this->fixture();
        $this->writePrivateFile(self::ARCHIVE, substr(self::ARCHIVE_CONTENTS, 0, -1).'!');

        $this->assertDenied();
    }

    public function test_archive_size_is_checked_independently_of_its_correct_hash(): void
    {
        $payload = $this->fixture();
        $payload['archive']['bytes']++;
        $this->writeManifest($payload);

        $this->assertDenied();
    }

    #[DataProvider('fixtureLeaves')]
    public function test_missing_manifest_or_archive_is_rejected(string $leaf): void
    {
        $this->fixture();
        self::assertTrue(unlink($this->backupDirectory.'/'.$leaf));

        $this->assertDenied();
    }

    public function test_unsigned_and_signed_failure_diagnostics_cannot_be_renamed_into_success_manifests(): void
    {
        $payload = $this->fixture();
        $failure = [
            'format' => 'customer-import-backup-failure/v1', 'status' => 'failed',
            'diagnostic_only' => true, 'verification_passed' => false, 'migration_authorized' => false,
            'created_utc' => $payload['completed_utc'],
            'failure' => ['action' => 'synthetic restore verification', 'error_class' => 'SafetyError'],
            'archive' => $payload['archive'], 'schema_source' => null, 'schema_restored' => null, 'schema_diff' => null,
        ];
        $this->writeDocument($failure);
        $this->assertDenied();

        $this->writeManifest($failure);
        $this->assertDenied();
    }

    public function test_payload_changes_with_valid_types_still_require_a_new_signature(): void
    {
        $payload = $this->fixture();
        $document = $this->signedDocument($payload);
        $document['payload']['target_identity']['server_port'] = 5433;
        $this->writeDocument($document);

        $this->assertDenied();
    }

    #[DataProvider('invalidEnvelopeValues')]
    public function test_bad_signature_and_envelope_shapes_are_rejected(string $path, mixed $value): void
    {
        $document = $this->signedDocument($this->fixture());
        Arr::set($document, $path, $value);
        $this->writeDocument($document);

        $this->assertDenied();
    }

    public static function invalidEnvelopeValues(): iterable
    {
        yield 'extra envelope field' => ['extra', true];
        yield 'payload list' => ['payload', []];
        yield 'null payload' => ['payload', null];
        yield 'signature list' => ['signature', []];
        yield 'null signature' => ['signature', null];
        yield 'extra signature field' => ['signature.extra', true];
        yield 'wrong algorithm' => ['signature.algorithm', 'SHA256'];
        yield 'wrong domain' => ['signature.domain', 'synthetic/other-domain'];
        yield 'domain with separator included' => ['signature.domain', self::DOMAIN."\0"];
        yield 'wrong digest' => ['signature.value', str_repeat('0', 64)];
        yield 'uppercase digest' => ['signature.value', strtoupper(self::PYTHON_SIGNATURE)];
        yield 'nonhex digest' => ['signature.value', str_repeat('g', 64)];
        yield 'Unicode digest' => ['signature.value', str_repeat('é', 64)];
        yield 'short digest' => ['signature.value', str_repeat('0', 63)];
        yield 'null digest' => ['signature.value', null];
        yield 'array digest' => ['signature.value', []];
    }

    public function test_missing_signature_fields_are_rejected(): void
    {
        $payload = $this->fixture();
        foreach (['payload', 'signature', 'signature.algorithm', 'signature.domain', 'signature.value'] as $path) {
            $document = $this->signedDocument($payload);
            Arr::forget($document, $path);
            $this->writeDocument($document);
            $this->assertDenied();
        }
    }

    #[DataProvider('invalidKeys')]
    public function test_invalid_or_wrong_effective_keys_fail_closed(mixed $key): void
    {
        $this->fixture();
        $this->config->set('app.key', $key);

        $this->assertDenied();
    }

    public static function invalidKeys(): iterable
    {
        foreach ([null, [], 32, '', 'short', str_repeat('x', 31), str_repeat('x', 32), str_repeat('x', 33),
            'base64:bad!!', 'base64:'.base64_encode(str_repeat('x', 16)),
            'base64:'.base64_encode(str_repeat('x', 32)), 'base64:'.base64_encode(str_repeat('x', 33))] as $index => $key) {
            yield 'synthetic invalid key '.$index => [$key];
        }
    }

    #[DataProvider('freshnessCases')]
    public function test_freshness_uses_strict_utc_microseconds_and_inclusive_24_hour_bounds(mixed $completed, bool $accepted): void
    {
        $payload = $this->fixture();
        $payload['completed_utc'] = $completed;
        $this->writeManifest($payload);

        if ($accepted) {
            self::assertSame($completed, $this->verification->verify(self::MANIFEST)['payload']['completed_utc']);
        } else {
            $this->assertDenied();
        }
    }

    public static function freshnessCases(): iterable
    {
        yield 'exactly now' => ['2030-06-15T12:00:00.123456Z', true];
        yield 'one microsecond ago' => ['2030-06-15T12:00:00.123455Z', true];
        yield 'exactly 24 hours ago' => ['2030-06-14T12:00:00.123456Z', true];
        yield 'one microsecond too old' => ['2030-06-14T12:00:00.123455Z', false];
        yield 'one microsecond in future' => ['2030-06-15T12:00:00.123457Z', false];
        yield 'missing microseconds' => ['2030-06-15T12:00:00Z', false];
        yield 'milliseconds only' => ['2030-06-15T12:00:00.123Z', false];
        yield 'offset instead of Z' => ['2030-06-15T12:00:00.123456+00:00', false];
        yield 'trailing whitespace' => ["2030-06-15T12:00:00.123456Z\n", false];
        yield 'lowercase z' => ['2030-06-15T12:00:00.123456z', false];
        yield 'calendar rollover' => ['2030-06-31T12:00:00.123456Z', false];
        yield 'invalid leap day' => ['2030-02-29T12:00:00.123456Z', false];
        yield 'leap second' => ['2030-06-15T11:59:60.123456Z', false];
        yield 'null' => [null, false];
        yield 'numeric' => [1907755200, false];
        yield 'array' => [[], false];
    }

    #[DataProvider('invalidPayloadValues')]
    public function test_invalid_payload_is_rejected_even_with_an_authentic_signature(string $path, mixed $value): void
    {
        $payload = $this->fixture();
        Arr::set($payload, $path, $value);
        $this->writeManifest($payload);

        $this->assertDenied();
    }

    public static function invalidPayloadValues(): iterable
    {
        yield 'old format' => ['format', 'customer-import-backup/v1'];
        yield 'testing environment' => ['app_env', 'testing'];
        yield 'production environment' => ['app_env', 'production'];
        yield 'wrong source database' => ['source_database', 'synthetic_other_database'];
        yield 'wrong target database' => ['target_identity.database', 'synthetic_other_database'];
        yield 'integer OID' => ['target_identity.database_oid', 12345];
        yield 'zero OID' => ['target_identity.database_oid', '0'];
        yield 'negative OID' => ['target_identity.database_oid', '-1'];
        yield 'leading-zero OID' => ['target_identity.database_oid', '012345'];
        yield 'overflow OID' => ['target_identity.database_oid', '4294967296'];
        yield 'oversized OID' => ['target_identity.database_oid', '12345678901'];
        yield 'remote address' => ['target_identity.server_address', '192.0.2.1'];
        yield 'unresolved localhost' => ['target_identity.server_address', 'localhost'];
        yield 'string port' => ['target_identity.server_port', '5432'];
        yield 'float port' => ['target_identity.server_port', 5432.0];
        yield 'boolean port' => ['target_identity.server_port', true];
        yield 'zero port' => ['target_identity.server_port', 0];
        yield 'overflow port' => ['target_identity.server_port', 65536];
        yield 'failed restore' => ['restore.passed', false];
        yield 'nonboolean restore' => ['restore.passed', 1];
        yield 'partial restore' => ['restore.full_schema_and_data', false];
        yield 'ownership not restored' => ['restore.schema_ownership_and_acl_restored', false];
        yield 'unconfirmed shutdown' => ['restore.clean_shutdown_confirmed', false];
        yield 'triggers disabled' => ['restore.existing_table_triggers_disabled', true];
        yield 'wrong archive format' => ['archive.format', 'plain-sql'];
        yield 'archive traversal' => ['archive.filename', '../synthetic.dump'];
        yield 'absolute archive path' => ['archive.filename', '/synthetic.dump'];
        yield 'archive subdirectory' => ['archive.filename', 'nested/synthetic.dump'];
        yield 'archive double dot' => ['archive.filename', 'synthetic..dump'];
        yield 'wrong archive suffix' => ['archive.filename', 'synthetic.sql'];
        yield 'nonstring archive leaf' => ['archive.filename', []];
        yield 'bad archive digest' => ['archive.sha256', str_repeat('g', 64)];
        yield 'uppercase archive digest' => ['archive.sha256', str_repeat('A', 64)];
        yield 'short archive digest' => ['archive.sha256', str_repeat('a', 63)];
        yield 'empty archive bytes' => ['archive.bytes', 0];
        yield 'negative archive bytes' => ['archive.bytes', -1];
        yield 'string archive bytes' => ['archive.bytes', '57'];
        yield 'float archive bytes' => ['archive.bytes', 57.0];
        yield 'boolean archive bytes' => ['archive.bytes', true];
        yield 'unsupported floating point metadata' => ['synthetic_metadata.float', 1.5];
    }

    public function test_required_payload_fields_cannot_be_omitted_even_when_resigned(): void
    {
        $payload = $this->fixture();
        foreach (['format', 'app_env', 'source_database', 'completed_utc', 'target_identity',
            'target_identity.database_oid', 'target_identity.server_address', 'target_identity.server_port',
            'archive', 'archive.filename', 'archive.bytes', 'archive.sha256', 'restore', 'restore.passed',
            'restore.full_schema_and_data', 'restore.schema_ownership_and_acl_restored',
            'restore.clean_shutdown_confirmed', 'restore.existing_table_triggers_disabled'] as $path) {
            $incomplete = $payload;
            Arr::forget($incomplete, $path);
            $this->writeManifest($incomplete);
            $this->assertDenied();
        }
    }

    public function test_ipv6_and_maximum_oid_and_port_are_accepted_without_a_database_connection(): void
    {
        $payload = $this->fixture();
        $payload['target_identity']['server_address'] = '::1';
        $payload['target_identity']['database_oid'] = '4294967295';
        $payload['target_identity']['server_port'] = 65535;
        $this->writeManifest($payload);

        self::assertSame($payload['target_identity'], $this->verification->verify(self::MANIFEST)['payload']['target_identity']);
        self::assertFalse($this->container->bound('db'));
    }

    #[DataProvider('unsafeManifestLeaves')]
    public function test_manifest_selection_is_a_bounded_leaf_with_the_exact_suffix(string $leaf): void
    {
        $this->fixture();

        $this->assertDenied($leaf);
    }

    public static function unsafeManifestLeaves(): iterable
    {
        foreach (['', '../synthetic.manifest.json', '/synthetic.manifest.json', 'nested/synthetic.manifest.json',
            'nested\\synthetic.manifest.json', '.hidden.manifest.json', '-option.manifest.json',
            'synthetic..manifest.json', "synthetic\0.manifest.json", "synthetic.manifest.json\n",
            'synthetic.dump', 'synthetic.failed.json', 'synthetic.manifest.JSON',
            str_repeat('a', 148).'.manifest.json'] as $index => $leaf) {
            yield 'unsafe leaf '.$index => [$leaf];
        }
    }

    #[DataProvider('malformedJson')]
    public function test_empty_malformed_or_nonobject_manifest_json_is_rejected(string $contents): void
    {
        $this->fixture();
        $this->writePrivateFile(self::MANIFEST, $contents);

        $this->assertDenied();
    }

    public static function malformedJson(): iterable
    {
        foreach (['', '{', '[]', 'null', 'true', '{}', "{\"payload\":\xff}"] as $index => $contents) {
            yield 'invalid JSON '.$index => [$contents];
        }
    }

    public function test_oversized_manifest_is_rejected_before_decoding(): void
    {
        $this->fixture();
        $stream = fopen($this->backupDirectory.'/'.self::MANIFEST, 'r+b');
        self::assertIsResource($stream);
        try {
            self::assertTrue(ftruncate($stream, 16 * 1024 * 1024 + 1));
        } finally {
            fclose($stream);
        }

        $this->assertDenied();
    }

    #[DataProvider('fileModes')]
    public function test_manifest_and_archive_require_exactly_0600(string $leaf, int $mode): void
    {
        $this->fixture();
        self::assertTrue(chmod($this->backupDirectory.'/'.$leaf, $mode));

        $this->assertDenied();
    }

    public static function fileModes(): iterable
    {
        foreach ([self::MANIFEST, self::ARCHIVE] as $leaf) {
            foreach ([0644, 0660, 0604, 0400, 0700] as $mode) {
                yield $leaf.' '.decoct($mode) => [$leaf, $mode];
            }
        }
    }

    #[DataProvider('directoryModes')]
    public function test_backup_directory_requires_0700_and_ancestors_cannot_be_writable_by_others(string $relative, int $mode): void
    {
        $this->fixture();
        self::assertTrue(chmod($this->storageRoot.'/'.$relative, $mode));

        $this->assertDenied();
    }

    public static function directoryModes(): iterable
    {
        foreach ([0755, 0770, 0701, 01700, 02700] as $mode) {
            yield 'backup directory '.decoct($mode) => ['app/private/customer-import-backups', $mode];
        }
        foreach (['', 'app', 'app/private'] as $relative) {
            foreach ([0720, 0702] as $mode) {
                yield 'writable ancestor '.$relative.' '.decoct($mode) => [$relative, $mode];
            }
        }
    }

    #[DataProvider('fixtureLeaves')]
    public function test_file_symlinks_are_rejected_even_when_the_target_is_a_valid_private_fixture(string $leaf): void
    {
        $this->fixture();
        $path = $this->backupDirectory.'/'.$leaf;
        $target = $path.'.target';
        self::assertTrue(rename($path, $target));
        $this->temporaryFiles[$target] = true;
        self::assertTrue(symlink($target, $path));

        $this->assertDenied();
    }

    #[DataProvider('fixtureLeaves')]
    public function test_hard_links_are_rejected_for_otherwise_valid_private_files(string $leaf): void
    {
        $this->fixture();
        $path = $this->backupDirectory.'/'.$leaf;
        self::assertTrue(link($path, $path.'.alias'));
        $this->temporaryFiles[$path.'.alias'] = true;

        $this->assertDenied();
    }

    #[DataProvider('fixtureLeaves')]
    public function test_directories_cannot_be_used_as_manifest_or_archive_files(string $leaf): void
    {
        $this->fixture();
        $path = $this->backupDirectory.'/'.$leaf;
        self::assertTrue(unlink($path));
        $this->makeDirectory($path);

        $this->assertDenied();
    }

    public static function fixtureLeaves(): iterable
    {
        yield 'manifest' => [self::MANIFEST];
        yield 'archive' => [self::ARCHIVE];
    }

    public function test_symlinked_storage_ancestors_and_backup_directories_are_rejected(): void
    {
        $this->fixture();
        $alias = $this->fixtureRoot.'/storage-alias';
        self::assertTrue(symlink($this->storageRoot, $alias));
        $this->temporaryFiles[$alias] = true;
        $this->container->instance('path.storage', $alias);
        $this->assertDenied();

        $alternate = $this->fixtureRoot.'/alternate-storage';
        foreach ([$alternate, $alternate.'/app', $alternate.'/app/private'] as $path) {
            $this->makeDirectory($path);
        }
        $link = $alternate.'/app/private/customer-import-backups';
        self::assertTrue(symlink($this->backupDirectory, $link));
        $this->temporaryFiles[$link] = true;
        $this->container->instance('path.storage', $alternate);
        $this->assertDenied();
    }

    public function test_relative_dot_dotdot_and_empty_storage_path_components_are_rejected(): void
    {
        $this->fixture();
        foreach (['relative-storage', $this->storageRoot.'/.', $this->storageRoot.'/app/..', $this->storageRoot.'/'] as $path) {
            $this->container->instance('path.storage', $path);
            $this->assertDenied();
        }
    }

    #[DataProvider('syntheticFileStats')]
    public function test_file_type_mode_link_count_and_ownership_policy_without_chown(array|false $overrides, bool $accepted, bool $foreignOwner = false): void
    {
        $stat = $overrides === false ? false : array_replace([
            'mode' => 0100600, 'uid' => posix_geteuid(), 'nlink' => 1,
        ], $overrides);
        if ($foreignOwner) {
            $stat['uid'] = posix_geteuid() + 1;
        }
        $method = new ReflectionMethod(CustomerImportBackupVerification::class, 'privateFile');

        self::assertSame($accepted, $method->invoke($this->verification, $stat));
    }

    public static function syntheticFileStats(): iterable
    {
        yield 'owned private regular file' => [[], true];
        yield 'missing stat' => [false, false];
        yield 'foreign owner' => [[], false, true];
        yield 'world readable' => [['mode' => 0100644], false];
        yield 'setuid bit' => [['mode' => 0104600], false];
        yield 'setgid bit' => [['mode' => 0102600], false];
        yield 'sticky bit' => [['mode' => 0101600], false];
        yield 'hard link' => [['nlink' => 2], false];
        yield 'unlinked file' => [['nlink' => 0], false];
        yield 'directory' => [['mode' => 0040600], false];
        yield 'symlink' => [['mode' => 0120600], false];
        yield 'FIFO' => [['mode' => 0010600], false];
        yield 'socket' => [['mode' => 0140600], false];
    }

    public function test_file_identity_and_metadata_changes_fail_attestation_comparison(): void
    {
        $method = new ReflectionMethod(CustomerImportBackupVerification::class, 'sameFile');
        $stat = ['dev' => 1, 'ino' => 2, 'size' => 57, 'mtime' => 100, 'ctime' => 101];
        self::assertTrue($method->invoke($this->verification, $stat, $stat));
        foreach (array_keys($stat) as $field) {
            $changed = $stat;
            $changed[$field]++;
            self::assertFalse($method->invoke($this->verification, $stat, $changed), $field);
        }
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        // /tmp (including macOS /private/tmp) is intentionally rejected by the verifier's ancestor policy.
        // Use a unique directory under the test source, never the application's real private storage.
        $parent = realpath(__DIR__);
        self::assertIsString($parent);
        $current = '';
        foreach (explode('/', substr($parent, 1)) as $part) {
            $current .= '/'.$part;
            $stat = lstat($current);
            self::assertNotFalse($stat);
            if (($stat['mode'] & 0170000) !== 0040000 || ! in_array($stat['uid'], [0, posix_geteuid()], true)
                || ($stat['mode'] & 0022) !== 0) {
                self::markTestSkipped('Synthetic file tests require a securely owned, non-writable-by-others checkout; ancestors are never chmodded.');
            }
        }
        $this->fixtureRoot = $parent.'/.backup-verification-unit-'.bin2hex(random_bytes(12));
        $this->storageRoot = $this->fixtureRoot.'/storage';
        $this->backupDirectory = $this->storageRoot.'/app/private/customer-import-backups';
        foreach ([$this->fixtureRoot, $this->storageRoot, $this->storageRoot.'/app', $this->storageRoot.'/app/private', $this->backupDirectory] as $path) {
            $this->makeDirectory($path);
        }
        $this->container->instance('path.storage', $this->storageRoot);
        $this->writePrivateFile(self::ARCHIVE, self::ARCHIVE_CONTENTS);
        $payload = json_decode(self::PYTHON_CANONICAL_PAYLOAD, true, 128, JSON_THROW_ON_ERROR);
        $this->writeManifest($payload);
        // Every negative filesystem test first proves that its unmodified fixture really verifies.
        self::assertSame(hash('sha256', self::ARCHIVE_CONTENTS), $this->verification->verify(self::MANIFEST)['archive_hash']);

        return $payload;
    }

    private function makeDirectory(string $path): void
    {
        self::assertTrue(mkdir($path, 0700));
        $this->temporaryDirectories[] = $path;
        self::assertTrue(chmod($path, 0700));
    }

    private function writePrivateFile(string $leaf, string $contents): void
    {
        $path = $this->backupDirectory.'/'.$leaf;
        $this->temporaryFiles[$path] = true;
        self::assertSame(strlen($contents), file_put_contents($path, $contents));
        self::assertTrue(chmod($path, 0600));
    }

    private function writeManifest(array $payload): void
    {
        $this->writeDocument($this->signedDocument($payload));
    }

    private function writeDocument(array $document): void
    {
        $this->writePrivateFile(self::MANIFEST, json_encode($document, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");
    }

    private function signedDocument(array $payload): array
    {
        $sort = static function (array $value) use (&$sort): array {
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $sort($item);
                }
            }

            return $value;
        };
        $canonical = str_replace("\x7f", '\u007f', json_encode($sort($payload), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));

        return ['payload' => $payload, 'signature' => [
            'algorithm' => 'HMAC-SHA256', 'domain' => self::DOMAIN,
            'value' => hash_hmac('sha256', self::DOMAIN."\0".$canonical, self::KEY),
        ]];
    }

    private function assertDenied(string $leaf = self::MANIFEST): void
    {
        try {
            $this->verification->verify($leaf);
        } catch (AuthorizationException $error) {
            self::assertSame('Customer import backup verification failed.', $error->getMessage());
            self::assertNull($error->getPrevious());

            return;
        }
        self::fail('Synthetic unsafe backup verification must fail closed.');
    }
}
