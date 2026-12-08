<?php

namespace App\Modules\Entries\Models;

use App\Support\OwnedByUser;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $account_id
 * @property int $category_id
 * @property string $description
 * @property string $total_amount
 * @property int $installment_count
 * @property string $first_date
 * @property int $revision
 * @property bool $is_credit_card
 * @property string|null $purchase_date
 */
final class InstallmentPlan extends Model
{
    use OwnedByUser;

    protected $table = 'installment_plans';

    protected $fillable = ['account_id', 'category_id', 'description', 'total_amount', 'installment_count', 'first_date', 'is_credit_card', 'purchase_date'];

    protected function casts(): array
    {
        return ['account_id' => 'integer', 'category_id' => 'integer', 'total_amount' => 'decimal:2', 'installment_count' => 'integer', 'is_credit_card' => 'boolean', 'revision' => 'integer'];
    }
}
