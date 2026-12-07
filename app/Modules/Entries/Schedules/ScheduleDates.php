<?php

namespace App\Modules\Entries\Schedules;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class ScheduleDates
{
    public static function firstOnOrAfter(string $anchor, string $frequency, string $from): ?string
    {
        if ($from <= $anchor) {
            return $anchor;
        }

        $start = CarbonImmutable::parse($anchor, 'UTC');
        $limit = CarbonImmutable::parse($from, 'UTC');
        $index = match ($frequency) {
            'weekly' => intdiv((int) $start->diffInDays($limit), 7),
            'monthly' => ($limit->year - $start->year) * 12 + $limit->month - $start->month,
            'yearly' => $limit->year - $start->year,
            default => throw new InvalidArgumentException('Unsupported schedule frequency.'),
        };
        $candidate = self::at($start, $frequency, $index);
        if ($candidate->lt($limit)) {
            $candidate = self::at($start, $frequency, $index + 1);
        }

        return $candidate->year <= 9999 ? $candidate->toDateString() : null;
    }

    private static function at(CarbonImmutable $start, string $frequency, int $index): CarbonImmutable
    {
        return match ($frequency) {
            'weekly' => $start->addWeeks($index),
            'monthly' => $start->addMonthsNoOverflow($index),
            'yearly' => $start->addYearsNoOverflow($index),
            default => throw new InvalidArgumentException('Unsupported schedule frequency.'),
        };
    }
}
