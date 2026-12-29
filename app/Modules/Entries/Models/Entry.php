<?php

namespace App\Modules\Entries\Models;

use App\Support\OwnedByUser;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $type
 * @property int $account_id
 * @property int $category_id
 * @property string $amount
 * @property string $description
 * @property string $expected_date
 * @property string|null $actual_date
 * @property bool $is_credit_card
 * @property string|null $purchase_date
 * @property string|null $payment_method
 */
final class Entry extends Model
{
    use OwnedByUser;

    protected $fillable = ['account_id', 'category_id', 'amount', 'description', 'expected_date', 'actual_date', 'is_credit_card', 'purchase_date', 'payment_method'];

    protected function casts(): array
    {
        return ['account_id' => 'integer', 'category_id' => 'integer', 'amount' => 'decimal:2', 'is_credit_card' => 'boolean'];
    }

    /**
     * Entries dated inside the inclusive period: completed ones by actual date, pending ones by expected date.
     *
     * @param  Builder<Entry>  $query
     */
    #[Scope]
    protected function datedBetween(Builder $query, string $from, string $to): void
    {
        $actual = $query->qualifyColumn('actual_date');
        $expected = $query->qualifyColumn('expected_date');

        $query->where(fn (Builder $dated) => $dated
            ->whereBetween($actual, [$from, $to])
            ->orWhere(fn (Builder $pending) => $pending->whereNull($actual)->whereBetween($expected, [$from, $to])));
    }

    /**
     * Entries dated on or before the date, by the same actual-or-expected rule.
     *
     * @param  Builder<Entry>  $query
     */
    #[Scope]
    protected function datedThrough(Builder $query, string $to): void
    {
        $actual = $query->qualifyColumn('actual_date');
        $expected = $query->qualifyColumn('expected_date');

        $query->where(fn (Builder $dated) => $dated
            ->where($actual, '<=', $to)
            ->orWhere(fn (Builder $pending) => $pending->whereNull($actual)->where($expected, '<=', $to)));
    }

    /**
     * Entries purchased inside the inclusive range, of which either end may be absent. A bound leaves out entries
     * without a purchase date, so income never matches. The monthly list and bulk payment share this rule.
     *
     * @param  Builder<Entry>  $query
     * @param  array{purchase_from?: string, purchase_to?: string}  $range
     */
    #[Scope]
    protected function purchasedWithin(Builder $query, array $range): void
    {
        $column = $query->qualifyColumn('purchase_date');

        if (isset($range['purchase_from'])) {
            $query->where($column, '>=', $range['purchase_from']);
        }
        if (isset($range['purchase_to'])) {
            $query->where($column, '<=', $range['purchase_to']);
        }
    }

    /**
     * Description contains the text, ignoring case and accents; `%` and `_` match literally.
     * translate() folds common Latin accents in both cases without a database extension, so the
     * result does not depend on how the database locale lowercases accented letters.
     *
     * @param  Builder<Entry>  $query
     */
    #[Scope]
    protected function descriptionContains(Builder $query, string $search): void
    {
        $accents = ['áàâãäåéèêëíìîïóòôõöúùûüçñýÁÀÂÃÄÅÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑÝ', 'aaaaaaeeeeiiiiooooouuuucnyaaaaaaeeeeiiiiooooouuuucny'];
        $pattern = '%'.addcslashes($search, '\\%_').'%';

        $query->whereRaw(
            'lower(translate('.$query->qualifyColumn('description').', ?, ?)) like lower(translate(?, ?, ?))',
            [...$accents, $pattern, ...$accents],
        );
    }
}
