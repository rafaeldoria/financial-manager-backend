<?php

namespace App\Modules\Accounts\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $opening_balance
 * @property bool $archived
 */
final class Account extends Model
{
    protected $fillable = ['name', 'opening_balance'];

    protected function casts(): array
    {
        return ['opening_balance' => 'decimal:2', 'archived' => 'boolean'];
    }

    #[Scope]
    protected function forOwner(Builder $query, int|string $userId): void
    {
        $query->where('user_id', $userId);
    }

    public function balanceWith(string $entryTotal): BigDecimal
    {
        return BigDecimal::of($this->opening_balance)->plus($entryTotal);
    }
}
