<?php

return [
    'timezone' => 'America/Sao_Paulo',

    // Comma-separated proxy addresses, or "*", trusted to report the client IP and scheme. Unset trusts none.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Header in which the hosting platform's proxy reports the connecting address. Unset keeps the connection address.
    'client_ip_header' => env('CLIENT_IP_HEADER'),

    // Shared with the web host that proxies the API. A request that carries it may name its visitor in X-Real-IP.
    'origin_secret' => env('ORIGIN_SECRET'),
];
