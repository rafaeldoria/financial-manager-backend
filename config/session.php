<?php

return [
    // Browsers only send the session cookie over HTTPS in production.
    'secure' => env('SESSION_SECURE_COOKIE', env('APP_ENV') === 'production'),
];
