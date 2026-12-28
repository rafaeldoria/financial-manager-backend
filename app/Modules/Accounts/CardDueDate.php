<?php

namespace App\Modules\Accounts;

use Carbon\CarbonImmutable;

/**
 * The suggested due date of a credit card purchase (REQUIREMENTS.md, card due date rule).
 * A configured day past the end of a month means its last day.
 */
final class CardDueDate
{
    /** @param  string  $purchaseDate  A valid "Y-m-d" date. */
    public static function for(string $purchaseDate, int $dueDay, int $bestPurchaseDay): string
    {
        // Calendar dates only, so UTC: no time zone rule can move them.
        $purchase = CarbonImmutable::parse($purchaseDate, 'UTC');

        // A purchase on or after the month's best purchase day belongs to the next cycle.
        $cycle = $purchase->startOfMonth();
        if ($purchase->day >= min($bestPurchaseDay, $purchase->daysInMonth)) {
            $cycle = $cycle->addMonth();
        }

        // The configured days decide the due month, even when a short month clamps both to the same date.
        $month = $dueDay >= $bestPurchaseDay ? $cycle : $cycle->addMonth();

        return $month->day(min($dueDay, $month->daysInMonth))->toDateString();
    }
}
