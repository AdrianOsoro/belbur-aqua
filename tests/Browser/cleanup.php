<?php

namespace Tests\Browser;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

function validateBrowserManifest(array $manifest): void
{
    $prefix = $manifest['prefix'] ?? null;
    if (($manifest['version'] ?? null) !== 2 || ($manifest['database'] ?? null) !== 'belbur_aqua_test'
        || ! is_string($prefix) || preg_match('/\ABROWSER-[A-F0-9]{12}\z/', $prefix) !== 1) {
        throw new RuntimeException('Refusing browser cleanup: invalid manifest version, database or run marker.');
    }

    $admin = $manifest['admin'] ?? [];
    if (! is_int($admin['id'] ?? null) || $admin['id'] < 1
        || ($admin['email'] ?? null) !== strtolower($prefix).'@example.invalid'
        || ($admin['name'] ?? null) !== $prefix.' Admin'
        || ! is_string($admin['password'] ?? null) || preg_match('/\A[a-f0-9]{48}\z/', $admin['password']) !== 1
        || ($manifest['paymentReference'] ?? null) !== $prefix.'-PAYMENT') {
        throw new RuntimeException('Refusing browser cleanup: invalid manifest admin or payment ownership.');
    }

    $fields = [
        'customers' => ['id', 'customer_number', 'name'],
        'connections' => ['id', 'customer_id', 'connection_number', 'zone'],
        'service_fees' => ['id', 'connection_id', 'created_by', 'notes'],
        'account_adjustments' => ['id', 'customer_id', 'connection_id', 'created_by', 'reference', 'reason', 'type', 'amount'],
    ];
    $rowsById = [];
    foreach ($fields as $table => $columns) {
        $rows = $manifest['owned'][$table] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) < 1 || count($rows) > 100) {
            throw new RuntimeException("Refusing browser cleanup: invalid {$table} ownership list.");
        }
        foreach ($rows as $row) {
            if (! is_array($row) || count($row) !== count($columns)) {
                throw new RuntimeException("Refusing browser cleanup: invalid {$table} ownership record.");
            }
            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                $integer = $column === 'id' || str_ends_with($column, '_id') || $column === 'created_by';
                if ($integer ? (! is_int($value) || $value < 1) : (! is_string($value) || $value === '')) {
                    throw new RuntimeException("Refusing browser cleanup: invalid {$table}.{$column}.");
                }
            }
            if (isset($rowsById[$table][$row['id']])) {
                throw new RuntimeException("Refusing browser cleanup: duplicate {$table} ID.");
            }
            $rowsById[$table][$row['id']] = $row;
        }
    }

    foreach ($rowsById['customers'] as $row) {
        if (! str_starts_with($row['customer_number'], $prefix.'-') || ! str_starts_with($row['name'], $prefix.' ')) {
            throw new RuntimeException('Refusing browser cleanup: customer belongs to a different run.');
        }
    }
    foreach ($rowsById['connections'] as $row) {
        if (! isset($rowsById['customers'][$row['customer_id']])
            || ! str_starts_with($row['connection_number'], $prefix.'-C') || $row['zone'] !== $prefix) {
            throw new RuntimeException('Refusing browser cleanup: connection ownership does not match the manifest.');
        }
    }
    foreach ($rowsById['service_fees'] as $row) {
        if (! isset($rowsById['connections'][$row['connection_id']]) || $row['created_by'] !== $admin['id']
            || $row['notes'] !== $prefix.' browser fixture') {
            throw new RuntimeException('Refusing browser cleanup: service fee ownership does not match the manifest.');
        }
    }
    foreach ($rowsById['account_adjustments'] as $row) {
        if (! isset($rowsById['customers'][$row['customer_id']], $rowsById['connections'][$row['connection_id']])
            || $rowsById['connections'][$row['connection_id']]['customer_id'] !== $row['customer_id']
            || $row['created_by'] !== $admin['id'] || $row['reason'] !== $prefix.' browser fixture'
            || ! str_starts_with($row['reference'], $prefix.'-')) {
            throw new RuntimeException('Refusing browser cleanup: adjustment ownership does not match the manifest.');
        }
    }

    $cookies = $manifest['sessionCookies'] ?? null;
    if (! is_array($cookies) || ! array_is_list($cookies) || count($cookies) > 100) {
        throw new RuntimeException('Refusing browser cleanup: invalid browser session list.');
    }
    foreach ($cookies as $cookie) {
        if (! is_string($cookie) || strlen($cookie) < 1 || strlen($cookie) > 8192) {
            throw new RuntimeException('Refusing browser cleanup: invalid browser session cookie.');
        }
    }
}

function browserSessionIds(Encrypter $encrypter, array $cookies): array
{
    $name = 'belbur_aqua_browser_test_session';
    $ids = [];
    foreach ($cookies as $cookie) {
        $value = $encrypter->decrypt(rawurldecode($cookie), EncryptCookies::serialized($name));
        $id = CookieValuePrefix::validate($name, $value, $encrypter->getAllKeys());
        if (! is_string($id) || preg_match('/\A[A-Za-z0-9]{40}\z/', $id) !== 1) {
            throw new RuntimeException('Refusing browser cleanup: session cookie has invalid ownership or format.');
        }
        $ids[] = $id;
    }

    return array_values(array_unique($ids));
}

function cleanupBrowserFixtures(array $manifest, Encrypter $encrypter): array
{
    validateBrowserManifest($manifest);
    $sessionIds = browserSessionIds($encrypter, $manifest['sessionCookies']);

    return DB::transaction(function () use ($manifest, $sessionIds): array {
        // Lock and verify every parent before the first deletion. Missing/reused IDs fail closed.
        foreach (['customers', 'connections', 'service_fees', 'account_adjustments'] as $table) {
            $expectedRows = $manifest['owned'][$table];
            $stored = DB::table($table)->whereIn('id', array_column($expectedRows, 'id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($expectedRows as $expected) {
                $row = $stored->get($expected['id']);
                foreach ($expected as $field => $value) {
                    if ($row === null || (string) $row->{$field} !== (string) $value) {
                        throw new RuntimeException("Refusing browser cleanup: {$table} ID {$expected['id']} no longer matches its manifest.");
                    }
                }
            }
        }
        $admin = DB::table('users')->where('id', $manifest['admin']['id'])->lockForUpdate()->first();
        if ($admin === null || $admin->email !== $manifest['admin']['email'] || $admin->name !== $manifest['admin']['name']
            || $admin->role !== 'ADMIN' || ! Hash::check($manifest['admin']['password'], $admin->password)) {
            throw new RuntimeException('Refusing browser cleanup: the fixture admin no longer matches its manifest.');
        }

        // This suite never creates passkeys. Do not allow a cascade to remove an unmanifested row.
        if (DB::table('passkeys')->where('user_id', $admin->id)->exists()) {
            throw new RuntimeException('Refusing browser cleanup: an unexpected passkey references the fixture admin.');
        }
        foreach (DB::table('sessions')->whereIn('id', $sessionIds)->lockForUpdate()->get() as $session) {
            if ($session->user_id !== null && (int) $session->user_id !== (int) $admin->id) {
                throw new RuntimeException('Refusing browser cleanup: a captured session belongs to a different user.');
            }
        }

        $feeIds = array_column($manifest['owned']['service_fees'], 'id');
        // Include duplicate submissions if a regression created them, but never another actor/reference.
        // Fee receipts are ordinary payments allocated to the fixture fee.
        $paymentIds = DB::table('payments')
            ->whereIn('id', DB::table('payment_allocations')->whereIn('service_fee_id', $feeIds)->select('payment_id'))
            ->where('recorded_by', $admin->id)->where('transaction_reference', $manifest['paymentReference'])
            ->orderBy('id')->lockForUpdate()->pluck('id')->all();
        $allocationIds = DB::table('payment_allocations')->whereIn('payment_id', $paymentIds)->pluck('id')->all();

        $deleted = [];
        $deleted['payment_allocation_operations'] = DB::table('payment_allocation_operations')->whereIn('payment_allocation_id', $allocationIds)->delete();
        $deleted['payment_allocations'] = DB::table('payment_allocations')->whereIn('id', $allocationIds)->delete();
        $deleted['payments'] = DB::table('payments')->whereIn('id', $paymentIds)->delete();
        $deleted['sessions'] = DB::table('sessions')->where(function ($query) use ($admin, $sessionIds): void {
            $query->where('user_id', $admin->id)->orWhereIn('id', $sessionIds);
        })->delete();
        foreach (['service_fees', 'account_adjustments', 'connections', 'customers'] as $table) {
            $deleted[$table] = DB::table($table)->whereIn('id', array_column($manifest['owned'][$table], 'id'))->delete();
        }
        $deleted['users'] = DB::table('users')->where('id', $admin->id)->delete();

        // Any unexpected restrictive FK rolls back the entire cleanup; no unowned dependent is deleted.
        return $deleted;
    });
}
