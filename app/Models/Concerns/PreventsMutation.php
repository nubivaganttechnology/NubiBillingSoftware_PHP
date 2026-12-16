<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Enforces append-only / write-once immutability at the Eloquent model layer.
 */
trait PreventsMutation
{
    public static function bootPreventsMutation(): void
    {
        static::updating(function (self $model): void {
            throw new LogicException(sprintf('%s records are append-only and cannot be updated.', static::class));
        });

        static::deleting(function (self $model): void {
            throw new LogicException(sprintf('%s records are append-only and cannot be deleted.', static::class));
        });
    }
}
