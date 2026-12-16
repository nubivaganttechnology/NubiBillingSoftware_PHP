<?php

namespace App\Models\Concerns;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;

/**
 * Ensures Eloquent automatic timestamps and fromDateTime() conversions are strictly UTC
 * even when config('app.timezone') is non-UTC (e.g. Asia/Kolkata).
 */
trait UsesUtcTimestamps
{
    public function freshTimestamp(): CarbonInterface
    {
        return CarbonImmutable::now('UTC');
    }

    public function fromDateTime($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->format($this->getDateFormat());
        }

        return CarbonImmutable::parse((string) $value, 'UTC')
            ->utc()
            ->format($this->getDateFormat());
    }
}
