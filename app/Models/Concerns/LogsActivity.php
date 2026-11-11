<?php

namespace App\Models\Concerns;

use App\Support\ActivityLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Records creates, changes and deletes of this model in the activity log, with each changed field's
 * before and after values. Writes made with query-builder mass updates bypass model events and are
 * not logged.
 */
trait LogsActivity
{
    public static function bootLogsActivity(): void
    {
        static::created(fn (Model $model) => ActivityLog::record('created', $model, ActivityLog::changes($model, created: true)));
        static::updated(function (Model $model): void {
            $changes = ActivityLog::changes($model);
            if ($changes !== []) {
                ActivityLog::record('updated', $model, $changes);
            }
        });
        static::deleted(fn (Model $model) => ActivityLog::record('deleted', $model));
    }

    /** A short human name for the record in the log, e.g. a customer number. */
    public function activityLabel(): ?string
    {
        foreach (['customer_number', 'connection_number', 'meter_number', 'name', 'email', 'code'] as $field) {
            if (filled($this->getAttribute($field))) {
                return (string) $this->getAttribute($field);
            }
        }

        return null;
    }
}
