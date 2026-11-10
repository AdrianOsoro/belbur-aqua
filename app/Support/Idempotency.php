<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Retry safety for command-style writers.
 *
 * A caller supplies a stable operation key per intended operation (forms use a UUID that is
 * rotated after success). The same key with the same payload returns the original record;
 * the same key with a different payload is rejected. Omitting the key means no replay protection.
 */
final class Idempotency
{
    private const KEY_PATTERN = '/\A[A-Za-z0-9._:-]{1,100}\z/';

    public static function assertValidKey(?string $key, string $field = 'operationKey'): void
    {
        if ($key !== null && preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ValidationException::withMessages([$field => 'The operation key is invalid. Reload the form and try again.']);
        }
    }

    /** @param array<array-key, mixed> $payload */
    public static function hash(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * The record previously written with this key, or null. Rejects a key reused for another payload.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel|null
     */
    public static function replay(Builder $query, ?string $key, string $hash, string $hashColumn = 'operation_payload_hash', string $field = 'operationKey'): ?Model
    {
        if ($key === null) {
            return null;
        }
        $existing = $query->where('operation_key', $key)->first();
        if ($existing !== null && $existing->getAttribute($hashColumn) !== $hash) {
            throw ValidationException::withMessages([$field => 'This operation key was already used for a different request. Reload the form and try again.']);
        }

        return $existing;
    }
}
