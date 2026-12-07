<?php

namespace Tests\Unit;

use App\Modules\Entries\Schedules\Installments;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InstallmentSplitTest extends TestCase
{
    /** @param list<string> $expected */
    #[DataProvider('approvedSplits')]
    public function test_regular_installments_round_down_and_the_last_one_absorbs_the_difference(string $total, int $count, array $expected): void
    {
        $this->assertSame($expected, Installments::split($total, $count));
    }

    /** @return iterable<string, array{string, int, list<string>}> */
    public static function approvedSplits(): iterable
    {
        yield 'approved example' => ['100.00', 3, ['33.33', '33.33', '33.34']];
        yield 'single installment' => ['100.00', 1, ['100.00']];
        yield 'exact division' => ['90.00', 3, ['30.00', '30.00', '30.00']];
        yield 'one cent each' => ['0.05', 5, ['0.01', '0.01', '0.01', '0.01', '0.01']];
        yield 'remainder larger than one cent' => ['1.00', 7, ['0.14', '0.14', '0.14', '0.14', '0.14', '0.14', '0.16']];
        yield 'under one real' => ['0.10', 3, ['0.03', '0.03', '0.04']];
    }

    #[DataProvider('totals')]
    public function test_amounts_always_sum_exactly_to_the_total_and_never_drop_below_one_cent(string $total, int $count): void
    {
        $amounts = Installments::split($total, $count);

        $this->assertCount($count, $amounts);
        $sum = array_reduce($amounts, fn (BigDecimal $sum, string $amount) => $sum->plus($amount), BigDecimal::zero());
        $this->assertTrue($sum->isEqualTo($total), "{$total} split in {$count} sums to {$sum}");
        $this->assertSame([], array_filter($amounts, fn (string $amount) => ! BigDecimal::of($amount)->isPositive()));
        $this->assertSame($amounts[0], $amounts[$count > 1 ? $count - 2 : 0]);
    }

    /** @return iterable<string, array{string, int}> */
    public static function totals(): iterable
    {
        foreach ([['0.01', 1], ['0.07', 7], ['19.99', 12], ['1000.00', 120], ['12345.67', 119], ['9999999999999.99', 120]] as [$total, $count]) {
            yield "{$total} in {$count}" => [$total, $count];
        }
    }
}
