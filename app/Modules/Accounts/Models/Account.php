<?php

namespace App\Modules\Accounts\Models;

use App\Support\OwnedByUser;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $opening_balance
 * @property bool $archived
 * @property bool $has_credit_card
 * @property int|null $card_due_day
 * @property int|null $card_best_purchase_day
 */
final class Account extends Model
{
    use OwnedByUser;

    protected $fillable = ['name', 'opening_balance', 'has_credit_card', 'card_due_day', 'card_best_purchase_day'];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'archived' => 'boolean',
            'has_credit_card' => 'boolean',
            'card_due_day' => 'integer',
            'card_best_purchase_day' => 'integer',
        ];
    }

    public function balanceWith(string $entryTotal): BigDecimal
    {
        return BigDecimal::of($this->opening_balance)->plus($entryTotal);
    }
}
