<?php

namespace App\Modules\Entries\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $account_id
 * @property int $category_id
 * @property string $description
 * @property string $total_amount
 * @property int $installment_count
 * @property string $first_date
 * @property int $revision
 */
final class InstallmentPlan extends Model
{
    protected $table = 'installment_plans';

    protected $fillable = ['account_id', 'category_id', 'description', 'total_amount', 'installment_count', 'first_date'];

    protected function casts(): array
    {
        return ['account_id' => 'integer', 'category_id' => 'integer', 'total_amount' => 'decimal:2', 'installment_count' => 'integer', 'revision' => 'integer'];
    }

    /** @param Builder<InstallmentPlan> $query */
    #[Scope]
    protected function forOwner(Builder $query, int|string $userId): void
    {
        $query->where('user_id', $userId);
    }
}
