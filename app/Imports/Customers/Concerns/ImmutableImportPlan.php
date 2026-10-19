<?php

namespace App\Imports\Customers\Concerns;

use Illuminate\Database\Eloquent\Model;
use LogicException;

trait ImmutableImportPlan
{
    public static function bootImmutableImportPlan(): void
    {
        static::updating(static function (Model $model): never {
            throw new LogicException('Identity planning evidence is immutable; prepare a new plan.');
        });
        static::deleting(static function (Model $model): never {
            throw new LogicException('Identity planning evidence is immutable; prepare a new plan.');
        });
    }
}
