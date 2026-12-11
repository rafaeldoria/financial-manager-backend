<?php

use Laravel\Sanctum\Sanctum;

return [
    // The current request host is always stateful; SANCTUM_STATEFUL_DOMAINS adds comma-separated extra domains.
    'stateful' => array_values(array_filter([
        Sanctum::$currentRequestHostPlaceholder,
        ...array_map('trim', explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS', ''))),
    ])),
];
