<?php

namespace App\Modules\Entries\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $account_id
 * @property int $category_id
 * @property string $type
 * @property string $description
 * @property string $amount
 * @property string $frequency
 * @property string $start_date
 * @property string|null $end_date
 * @property string|null $next_date
 * @property string|null $resolved_through
 * @property bool $cancelled
 * @property int $revision
 */
final class RecurringSeries extends Model
{
    protected $table = 'recurring_series';

    protected $fillable = ['account_id', 'category_id', 'type', 'description', 'amount', 'frequency', 'start_date', 'end_date'];

    protected function casts(): array
    {
        return ['account_id' => 'integer', 'category_id' => 'integer', 'amount' => 'decimal:2', 'cancelled' => 'boolean', 'revision' => 'integer'];
    }

    /** @param Builder<RecurringSeries> $query */
    #[Scope]
    protected function forOwner(Builder $query, int|string $userId): void
    {
        $query->where('user_id', $userId);
    }
}
