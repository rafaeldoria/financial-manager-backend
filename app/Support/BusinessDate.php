<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** The single source of "now" and "today" for business dates, in the application time zone. */
final class BusinessDate
{
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'));
    }

    public static function today(): string
    {
        return self::now()->toDateString();
    }

    /** The first day of a "Y-m" month. */
    public static function month(string $month): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month, config('app.timezone'));
    }
}
