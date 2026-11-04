<?php

declare(strict_types=1);

// Loaded before Laravel by PHPUnit, schema preparation and every worker.
// Never inherit a database URL, production config cache or Auth endpoint.
$testEnvironment = [
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false',
    'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    'APP_CONFIG_CACHE' => dirname(__DIR__).'/.runtime/forbidden-test-config-cache.php',
    'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '55439', 'DB_DATABASE' => 'force_backend_test',
    'DB_USERNAME' => 'force_test', 'DB_PASSWORD' => '', 'DB_SSLMODE' => 'disable',
    'DB_SSLROOTCERT' => '', 'DB_MIGRATIONS_TABLE' => 'migrations',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
    'SUPABASE_URL' => 'https://supabase.invalid', 'SUPABASE_PUBLISHABLE_KEY' => 'test-publishable',
];
if (is_file($testEnvironment['APP_CONFIG_CACHE'])) {
    throw new RuntimeException('Test configuration cache must not exist.');
}
foreach ($testEnvironment as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}
unset($testEnvironment, $name, $value);
