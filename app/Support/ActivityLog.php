<?php

namespace App\Support;

use App\Models\Activity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** Writes the activity log: who did what to which record. */
final class ActivityLog
{
    /** Never logged, even as "changed". */
    private const SECRET = ['password', 'two_factor_secret', 'two_factor_recovery_codes'];

    /** Bookkeeping fields that change on every write and say nothing. */
    private const NOISE = ['created_at', 'updated_at', 'last_login_at', 'remember_token', 'email_verified_at'];

    /** @param  array<string, array{0: mixed, 1: mixed}>  $changes */
    public static function record(string $action, ?Model $subject, array $changes = [], ?string $description = null): Activity
    {
        return Activity::query()->create([
            'actor_id' => Auth::id(),
            'action' => $action,
            'subject_type' => $subject !== null ? class_basename($subject) : 'System',
            'subject_id' => $subject?->getKey() !== null ? (string) $subject->getKey() : null,
            'subject_label' => $subject !== null && method_exists($subject, 'activityLabel') ? $subject->activityLabel() : null,
            // The column holds 255 characters: a long interruption cause failed the whole action.
            'description' => $description === null ? null : Str::limit($description, 250),
            'changes' => $changes === [] ? null : $changes,
        ]);
    }

    /**
     * Changed fields as [before, after]; secrets are reported as changed without their values.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function changes(Model $model, bool $created = false): array
    {
        $changes = [];
        foreach ($created ? $model->getAttributes() : $model->getChanges() as $field => $value) {
            if (in_array($field, self::NOISE, true) || $field === $model->getKeyName()) {
                continue;
            }
            $changes[$field] = in_array($field, self::SECRET, true)
                ? ['(hidden)', '(changed)']
                : [$created ? null : $model->getRawOriginal($field), $value];
        }

        return $changes;
    }
}
