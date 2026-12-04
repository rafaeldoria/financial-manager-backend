<?php

use App\Modules\Identity\Models\User;

return [
    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => User::class,
        ],
    ],
];
