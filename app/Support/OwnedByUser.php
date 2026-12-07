<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;

/** Restricts a user-owned model to the rows of one user. */
trait OwnedByUser
{
    /** @param Builder<static> $query */
    #[Scope]
    protected function forOwner(Builder $query, int|string $userId): void
    {
        $query->where($this->qualifyColumn('user_id'), $userId);
    }
}
