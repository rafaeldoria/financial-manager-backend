<?php

$database = (string) getenv('DB_TEST_DATABASE');
$username = (string) getenv('DB_TEST_USERNAME');
$password = (string) getenv('DB_TEST_PASSWORD');
$developmentDatabase = (string) (getenv('PHPUNIT_DEVELOPMENT_DATABASE') ?: getenv('DB_DATABASE'));
$developmentUsername = (string) (getenv('PHPUNIT_DEVELOPMENT_USERNAME') ?: getenv('DB_USERNAME'));

if ($database === '' || $username === '' || $password === '') {
    throw new RuntimeException('Set DB_TEST_DATABASE, DB_TEST_USERNAME and DB_TEST_PASSWORD for PHPUnit.');
}

if ($developmentDatabase === '' || $developmentUsername === '') {
    throw new RuntimeException('Set DB_DATABASE and DB_USERNAME so PHPUnit can check database isolation.');
}

if (strcasecmp($database, $developmentDatabase) === 0 || $username === $developmentUsername || strcasecmp($username, 'postgres') === 0) {
    throw new RuntimeException('PHPUnit requires a dedicated test database and a test account other than postgres.');
}

$configCache = __DIR__.'/../bootstrap/cache/config-testing.php';

if (file_exists($configCache)) {
    throw new RuntimeException('Remove the cached testing configuration before running PHPUnit.');
}

foreach ([
    // Isolated PHPUnit processes inherit the test connection and need the original names for the guard.
    'PHPUNIT_DEVELOPMENT_DATABASE' => $developmentDatabase,
    'PHPUNIT_DEVELOPMENT_USERNAME' => $developmentUsername,
    'APP_ENV' => 'testing',
    'APP_CONFIG_CACHE' => $configCache,
    'DB_CONNECTION' => 'pgsql',
    'DB_DATABASE' => $database,
    'DB_USERNAME' => $username,
    'DB_PASSWORD' => $password,
    'DB_URL' => '',
    'DB_SOCKET' => '',
] as $name => $value) {
    putenv("$name=$value");
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}

require_once __DIR__.'/../vendor/autoload.php';
