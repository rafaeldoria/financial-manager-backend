<?php

use App\Modules\Accounts\AccountsServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    AccountsServiceProvider::class,
    IdentityServiceProvider::class,
];
