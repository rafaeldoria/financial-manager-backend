<?php

namespace App\Modules\Accounts\Models;

use App\Support\OwnedByUser;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $opening_balance
 * @property bool $archived
 */
final class Account extends Model
{
    use OwnedByUser;

    protected $fillable = ['name', 'opening_balance'];

    protected function casts(): array
    {
        return ['opening_balance' => 'decimal:2', 'archived' => 'boolean'];
    }

    public function balanceWith(string $entryTotal): BigDecimal
    {
        return BigDecimal::of($this->opening_balance)->plus($entryTotal);
    }
}
