<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $source_account_id
 * @property int $destination_account_id
 * @property string $amount
 * @property string $operation_date
 */
final class Transfer extends Model
{
    protected $fillable = ['source_account_id', 'destination_account_id', 'amount', 'operation_date'];

    protected function casts(): array
    {
        return ['source_account_id' => 'integer', 'destination_account_id' => 'integer', 'amount' => 'decimal:2'];
    }

    /** @param Builder<Transfer> $query */
    #[Scope]
    protected function forOwner(Builder $query, int|string $userId): void
    {
        $query->where('user_id', $userId);
    }
}
