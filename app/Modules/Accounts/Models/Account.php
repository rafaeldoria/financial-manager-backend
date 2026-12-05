<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** @property string $opening_balance */
final class Account extends Model
{
    protected $fillable = ['name', 'opening_balance'];

    protected function casts(): array
    {
        return ['opening_balance' => 'decimal:2'];
    }

    #[Scope]
    protected function forOwner(Builder $query, int|string $userId): void
    {
        $query->where('user_id', $userId);
    }

    public function currentBalance(): string
    {
        return $this->opening_balance;
    }
}
