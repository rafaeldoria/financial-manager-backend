<?php

namespace Tests\Unit;

use App\Modules\Entries\Schedules\ScheduleDates;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleDatesTest extends TestCase
{
    #[DataProvider('occurrences')]
    public function test_first_occurrence_on_or_after_a_date(string $anchor, string $frequency, string $from, ?string $expected): void
    {
        $this->assertSame($expected, ScheduleDates::firstOnOrAfter($anchor, $frequency, $from));
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function occurrences(): iterable
    {
        yield 'monthly day 31 uses the last day of a short month' => ['2026-01-31', 'monthly', '2026-02-01', '2026-02-28'];
        yield 'monthly day 31 returns to day 31' => ['2026-01-31', 'monthly', '2026-03-01', '2026-03-31'];
        yield 'monthly day 31 uses February 29 in a leap year' => ['2027-01-31', 'monthly', '2028-02-01', '2028-02-29'];
        yield 'monthly day 30 in a 30-day month' => ['2026-01-30', 'monthly', '2026-04-01', '2026-04-30'];
        yield 'monthly keeps the original day after a short month' => ['2026-01-31', 'monthly', '2026-02-28', '2026-02-28'];
        yield 'monthly across a year boundary' => ['2026-11-15', 'monthly', '2027-01-16', '2027-02-15'];
        yield 'yearly February 29 uses February 28 in a common year' => ['2024-02-29', 'yearly', '2025-01-01', '2025-02-28'];
        yield 'yearly February 29 returns in a leap year' => ['2024-02-29', 'yearly', '2028-01-01', '2028-02-29'];
        yield 'weekly lands on the same weekday' => ['2026-03-17', 'weekly', '2026-03-18', '2026-03-24'];
        yield 'weekly on the date itself' => ['2026-03-17', 'weekly', '2026-03-24', '2026-03-24'];
        yield 'a date before the anchor returns the anchor' => ['2026-03-17', 'monthly', '2020-01-01', '2026-03-17'];
        yield 'the anchor date returns the anchor' => ['2026-03-17', 'yearly', '2026-03-17', '2026-03-17'];
        yield 'past the last supported year there is no occurrence' => ['9999-01-01', 'yearly', '9999-01-02', null];
    }

    public function test_an_unsupported_frequency_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ScheduleDates::firstOnOrAfter('2026-01-01', 'daily', '2026-01-02');
    }
}
