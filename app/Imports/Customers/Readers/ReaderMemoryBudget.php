<?php

namespace App\Imports\Customers\Readers;

use RuntimeException;

final readonly class ReaderMemoryBudget
{
    private const MAX_GROWTH_BYTES = 96 * 1024 * 1024;

    private const HEADROOM_BYTES = 32 * 1024 * 1024;

    private int $ceiling;

    public function __construct(?int $processLimitBytes = null)
    {
        $processLimitBytes ??= ini_parse_quantity((string) ini_get('memory_limit'));
        $ceiling = memory_get_usage(true) + self::MAX_GROWTH_BYTES;
        $this->ceiling = $processLimitBytes > 0
            ? min($ceiling, $processLimitBytes - self::HEADROOM_BYTES)
            : $ceiling;
        $this->assertAvailable();
    }

    public function assertAvailable(int $allocationBytes = 0): void
    {
        // Reserve space for parser/string copies, array resizing, and building the safe error response.
        // PHP cannot catch an actual memory-limit fatal; check before the bounded allocations instead.
        if ($allocationBytes < 0 || $allocationBytes > $this->ceiling || memory_get_usage(true) > $this->ceiling - $allocationBytes) {
            throw new RuntimeException('Reader memory budget exceeded.');
        }
    }
}
