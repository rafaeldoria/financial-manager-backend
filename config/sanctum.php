<?php

use Laravel\Sanctum\Sanctum;

return [
    'stateful' => [Sanctum::$currentRequestHostPlaceholder],
];
