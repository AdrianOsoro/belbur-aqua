<?php

use App\Imports\Customers\CustomerIdentityLocalEnvironment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('customer-import:authorize-local
    {--actor= : Active administrator ID}
    {--manifest= : Private verified backup manifest leaf}
    {--source-checksum= : Source SHA256}
    {--pilot-selection-hash= : Pilot selection SHA256}
    {--confirm-target= : Must be belbur_aqua_dev to enable a grant}
    {--disable : Append a revocation without requiring a fresh backup}', function (): int {
    try {
        $enabled = ! $this->option('disable');
        $actorId = $this->option('actor');
        if (PHP_SAPI !== 'cli' || ! is_string($actorId) || preg_match('/\A[1-9][0-9]*\z/', $actorId) !== 1
            || filter_var($actorId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || ($enabled && $this->option('confirm-target') !== 'belbur_aqua_dev')) {
            throw new AuthorizationException;
        }
        $environment = app(CustomerIdentityLocalEnvironment::class);
        // Validate the actual target before even looking up the operator on this connection.
        $environment->identity();
        $actor = User::query()->find($actorId);
        if ($actor === null) {
            throw new AuthorizationException;
        }
        $grant = $environment->authorize(
            $actor,
            is_string($this->option('manifest')) ? $this->option('manifest') : '',
            is_string($this->option('source-checksum')) ? $this->option('source-checksum') : '',
            is_string($this->option('pilot-selection-hash')) ? $this->option('pilot-selection-hash') : '',
            $enabled,
        );
        $this->line(json_encode([
            'grant_uuid' => $grant->id,
            'environment' => $grant->environment,
            'database_name' => $grant->database_name,
            'expires_at' => $grant->expires_at->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return 0;
    } catch (Throwable) {
        $this->error('Customer import is not authorized for this environment.');

        return 1;
    }
})->purpose('Record or revoke local customer import authorization metadata; never execute an import.');
