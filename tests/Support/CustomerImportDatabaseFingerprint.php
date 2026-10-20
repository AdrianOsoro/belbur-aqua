<?php

declare(strict_types=1);

namespace Tests\Support;

use Generator;
use PDO;
use RuntimeException;

/** The signed backup's PostgreSQL JSONB bytes, not PHP's JSON serialization. */
final class CustomerImportDatabaseFingerprint
{
    public const FORMAT = 'postgres-jsonb-copy-text-v1/ONLY/UTF8/UTC/C';

    public static function configure(PDO $pdo): void
    {
        self::requireTransaction($pdo);
        foreach ([
            "SET LOCAL TIME ZONE 'UTC'",
            'SET LOCAL search_path = pg_catalog',
            'SET LOCAL row_security = off',
            "SET LOCAL DateStyle = 'ISO, YMD'",
            "SET LOCAL IntervalStyle = 'postgres'",
            "SET LOCAL bytea_output = 'hex'",
            'SET LOCAL extra_float_digits = 3',
            'SET LOCAL standard_conforming_strings = on',
            "SET LOCAL client_encoding = 'UTF8'",
            "SET LOCAL lock_timeout = '5s'",
            "SET LOCAL statement_timeout = '60s'",
        ] as $sql) {
            $pdo->exec($sql);
        }
    }

    public static function identifier(string $name): string
    {
        if ($name === '' || strlen($name) > 63 || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0
            || preg_match('//u', $name) !== 1) {
            throw new RuntimeException('Database fingerprint refused.');
        }

        return '"'.str_replace('"', '""', $name).'"';
    }

    public static function tableSelect(string $schema, string $table): string
    {
        return 'SELECT to_jsonb(r.*)::text FROM ONLY '.self::identifier($schema).'.'.self::identifier($table)
            .' AS r ORDER BY (to_jsonb(r.*)::text) COLLATE "C"';
    }

    /** @return array{rows: int, sha256: string} */
    public static function table(PDO $pdo, string $schema, string $table): array
    {
        return self::select($pdo, self::tableSelect($schema, $table));
    }

    /**
     * $select must be trusted SQL returning exactly one non-null text column in C order.
     * It is never accepted from CLI input. A server cursor bounds PDO's result buffering.
     *
     * @return array{rows: int, sha256: string}
     */
    public static function select(PDO $pdo, string $select): array
    {
        return self::jsonRows(self::stream($pdo, $select));
    }

    /** @return Generator<int, string> */
    public static function stream(PDO $pdo, string $select): Generator
    {
        self::requireTransaction($pdo);
        $cursor = self::identifier('customer_import_fingerprint_'.bin2hex(random_bytes(12)));
        $pdo->exec('DECLARE '.$cursor.' NO SCROLL CURSOR FOR '.$select);
        try {
            do {
                $statement = $pdo->query('FETCH FORWARD 128 FROM '.$cursor);
                if ($statement === false) {
                    throw new RuntimeException('Database fingerprint refused.');
                }
                $count = 0;
                try {
                    while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                        if (count($row) !== 1 || ! is_string($row[0])) {
                            throw new RuntimeException('Database fingerprint refused.');
                        }
                        $count++;
                        yield $row[0];
                    }
                } finally {
                    $statement->closeCursor();
                }
            } while ($count === 128);
        } finally {
            $pdo->exec('CLOSE '.$cursor);
        }
    }

    /** @param iterable<string> $rows
     * @return array{rows: int, sha256: string}
     */
    public static function jsonRows(iterable $rows): array
    {
        $hash = hash_init('sha256');
        $count = 0;
        foreach ($rows as $row) {
            hash_update($hash, self::copyTextRow($row));
            $count++;
        }

        return ['rows' => $count, 'sha256' => hash_final($hash)];
    }

    public static function copyTextRow(string $row): string
    {
        if (str_contains($row, "\0")) {
            throw new RuntimeException('Database fingerprint refused.');
        }

        // strtr is simultaneous: escapes introduced here must NOT be escaped again.
        return strtr($row, [
            '\\' => '\\\\', "\x08" => '\\b', "\x0c" => '\\f', "\n" => '\\n',
            "\r" => '\\r', "\t" => '\\t', "\x0b" => '\\v',
        ])."\n";
    }

    private static function requireTransaction(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || ! $pdo->inTransaction()) {
            throw new RuntimeException('Database fingerprint requires a PostgreSQL transaction.');
        }
    }
}
