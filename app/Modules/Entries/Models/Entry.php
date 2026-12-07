<?php

namespace App\Modules\Entries\Models;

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
 */
final class Entry extends Model
{
    protected $fillable = ['account_id', 'category_id', 'amount', 'description', 'expected_date', 'actual_date'];

    protected function casts(): array
    {
        return ['account_id' => 'integer', 'category_id' => 'integer', 'amount' => 'decimal:2'];
    }

    /** @param Builder<Entry> $query */
    #[Scope]
    protected function forOwner(Builder $query, int|string $userId): void
    {
        $query->where('user_id', $userId);
    }
}
