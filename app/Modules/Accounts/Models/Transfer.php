<?php

namespace App\Modules\Accounts\Models;

use App\Support\OwnedByUser;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $source_account_id
 * @property int $destination_account_id
 * @property string $amount
 * @property string $operation_date
 */
final class Transfer extends Model
{
    use OwnedByUser;

    protected $fillable = ['source_account_id', 'destination_account_id', 'amount', 'operation_date'];

    protected function casts(): array
    {
        return ['source_account_id' => 'integer', 'destination_account_id' => 'integer', 'amount' => 'decimal:2'];
    }
}
