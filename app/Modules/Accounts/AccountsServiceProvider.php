<?php

namespace App\Modules\Accounts;

use App\Modules\Accounts\PublicApi\MovementAccounts;
use App\Modules\Entries\PublicApi\EntryAccounts;
use Illuminate\Support\ServiceProvider;

final class AccountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(EntryAccounts::class, MovementAccounts::class);
    }
}
