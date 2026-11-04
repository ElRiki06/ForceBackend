<?php

declare(strict_types=1);

// Manual, read-only PDO probe. Never invoke with the preparation/owner environment.
try {
    require dirname(__DIR__).'/vendor/autoload.php';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $connection = config('database.connections.pgsql');
    $direct = ($connection['host'] ?? '') === 'db.nnhfynhgyikaimconqwr.supabase.co'
        && ($connection['username'] ?? '') === 'force_api';
    $session = preg_match('/^[a-z0-9-]+\.pooler\.supabase\.com$/i', (string) ($connection['host'] ?? '')) === 1
        && ($connection['username'] ?? '') === 'force_api.nnhfynhgyikaimconqwr';
    if (!app()->environment('production') || config('app.debug') || config('database.default') !== 'pgsql'
        || !empty($connection['url']) || ($connection['sslmode'] ?? null) !== 'verify-full'
        || !is_readable((string) ($connection['sslrootcert'] ?? ''))
        || (string) ($connection['port'] ?? '') !== '5432'
        || ($connection['database'] ?? '') !== 'postgres' || (!$direct && !$session)) {
        throw new LogicException('Use the reviewed production runtime configuration with verified TLS.');
    }
    $database = $app->make('db')->connection('pgsql');
    $row = $database->selectOne('SELECT current_database() AS database, current_user AS role, ?::text AS probe', ['pdo-parameter-ok']);
    if ($row->database !== 'postgres' || $row->role !== 'force_api'
        || $row->probe !== 'pdo-parameter-ok' || $database->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES)) {
        throw new LogicException('Unexpected database, role or prepared statement mode.');
    }
    echo json_encode(['verified' => true, 'database' => $row->database, 'role' => $row->role,
        'probe' => $row->probe, 'native_prepares' => true], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    // No exception message/trace: PDO failures can include connection details.
    fwrite(STDERR, 'Runtime verification failed ('.get_class($exception).'). Check the private configuration and psql diagnostics.'.PHP_EOL);
    exit(1);
}
