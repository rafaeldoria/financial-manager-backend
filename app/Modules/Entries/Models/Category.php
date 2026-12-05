<?php

namespace App\Modules\Entries\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int|null $user_id
 * @property string $name
 * @property string $type
 */
final class Category extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'type'];

    /** @param Builder<Category> $query */
    #[Scope]
    protected function forOwner(Builder $query, int|string $userId): void
    {
        $query->where('user_id', $userId);
    }

    /** @param Builder<Category> $query */
    #[Scope]
    protected function visibleTo(Builder $query, int|string $userId): void
    {
        $query->where(fn (Builder $visible) => $visible->whereNull('user_id')->orWhere('user_id', $userId));
    }
}
