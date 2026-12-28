<?php

namespace Tests\Unit;

use App\Modules\Accounts\CardDueDate;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CardDueDateTest extends TestCase
{
    /** The table of CARD-001 and REQUIREMENTS.md: due day, best purchase day, purchase date, due date. */
    public static function approvedExamples(): array
    {
        $rows = [
            [10, 3, '2027-01-02', '2027-01-10'],
            [10, 3, '2027-01-03', '2027-02-10'],
            [10, 3, '2027-01-04', '2027-02-10'],
            [10, 3, '2027-12-03', '2028-01-10'],
            [5, 28, '2027-01-27', '2027-02-05'],
            [5, 28, '2027-01-28', '2027-03-05'],
            [5, 28, '2027-12-28', '2028-02-05'],
            [31, 20, '2027-02-10', '2027-02-28'],
            [31, 20, '2028-02-10', '2028-02-29'],
            [10, 29, '2028-02-28', '2028-03-10'],
            [10, 29, '2028-02-29', '2028-04-10'],
            [10, 29, '2027-02-28', '2027-04-10'],
            [10, 31, '2027-02-27', '2027-03-10'],
            [10, 31, '2027-02-28', '2027-04-10'],
            [30, 31, '2027-02-27', '2027-03-30'],
            [30, 31, '2027-02-28', '2027-04-30'],
            [10, 10, '2027-01-09', '2027-01-10'],
            [10, 10, '2027-01-10', '2027-02-10'],
        ];

        return array_combine(
            array_map(fn (array $row): string => "due {$row[0]}, best {$row[1]}, bought {$row[2]}", $rows),
            $rows,
        );
    }

    #[DataProvider('approvedExamples')]
    public function test_the_approved_examples(int $dueDay, int $bestDay, string $purchase, string $expected): void
    {
        $this->assertSame($expected, CardDueDate::for($purchase, $dueDay, $bestDay));
    }

    /**
     * Every pair of days on every date of a common and a leap year, against the rule stated the other way round:
     * find the first best purchase date after the purchase, then the due day of that month or of the next one.
     */
    public function test_every_day_pair_over_a_common_and_a_leap_year(): void
    {
        $dates = [];
        for ($date = CarbonImmutable::parse('2027-01-01', 'UTC'); $date->year < 2029; $date = $date->addDay()) {
            $dates[] = $date->toDateString();
        }
        $this->assertCount(731, $dates);

        // The given day of the month `$offset` months after January 2027, or that month's last day.
        $inMonth = [];
        for ($offset = 0; $offset <= 27; $offset++) {
            $first = CarbonImmutable::parse('2027-01-01', 'UTC')->addMonths($offset);
            for ($day = 1; $day <= 31; $day++) {
                $inMonth[$offset][$day] = sprintf('%s-%02d', $first->format('Y-m'), min($day, $first->daysInMonth));
            }
        }

        $failures = [];
        for ($dueDay = 1; $dueDay <= 31; $dueDay++) {
            for ($bestDay = 1; $bestDay <= 31; $bestDay++) {
                $cycle = 0;
                $previous = '';
                foreach ($dates as $purchase) {
                    while ($inMonth[$cycle][$bestDay] <= $purchase) {
                        $cycle++;
                    }
                    $expected = $inMonth[$dueDay >= $bestDay ? $cycle : $cycle + 1][$dueDay];
                    $actual = CardDueDate::for($purchase, $dueDay, $bestDay);

                    // Never on or before the purchase, and a later purchase is never due earlier.
                    if ($actual !== $expected || $actual <= $purchase || $actual < $previous) {
                        $failures[] = "due {$dueDay}, best {$bestDay}, bought {$purchase}: {$actual}, expected {$expected}";
                    }
                    $previous = $actual;
                }
            }
        }

        $this->assertSame([], array_slice($failures, 0, 10));
    }
}
