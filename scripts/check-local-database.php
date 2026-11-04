<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;

// Read-only local integration check. Never print exception messages or credentials.
try {
    require dirname(__DIR__).'/vendor/autoload.php';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $config = config('database.connections.pgsql');
    $direct = $config['host'] === 'db.nnhfynhgyikaimconqwr.supabase.co' && $config['username'] === 'force_api';
    $session = preg_match('/^[a-z0-9-]+\.pooler\.supabase\.com$/i', $config['host']) === 1
        && $config['username'] === 'force_api.nnhfynhgyikaimconqwr';
    if (! $app->environment('local') || config('app.debug') || config('database.default') !== 'pgsql'
        || ! empty($config['url']) || $config['sslmode'] !== 'verify-full'
        || (string) $config['port'] !== '5432' || $config['database'] !== 'postgres' || (! $direct && ! $session)) {
        throw new LogicException('Unexpected local connection policy.');
    }
    $connection = $app->make('db')->connection('pgsql');
    $pdo = $connection->getPdo();
    $pdo->beginTransaction();
    try {
        $pdo->exec('SET TRANSACTION READ ONLY');
        $row = $pdo->query('SELECT current_user AS role, current_database() AS database,
            (SELECT count(*) FROM public.demo_catalog_products) AS products,
            (SELECT count(*) FROM public.demo_catalog_variants) AS variants')->fetch(PDO::FETCH_ASSOC);
    } finally {
        $pdo->rollBack();
    }
    if ($row['role'] !== 'force_api' || $row['database'] !== 'postgres'
        || (int) $row['products'] !== 10 || (int) $row['variants'] !== 96) {
        throw new LogicException('Unexpected database identity or catalog counts.');
    }
    echo json_encode(['verified' => true, ...$row], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    $message = $exception->getMessage();
    $reason = match (true) {
        str_contains($message, 'root certificate file') => 'CA certificate missing or unreadable; configure DB_SSLROOTCERT.',
        str_contains($message, 'certificate verify failed'), str_contains($message, 'does not match host name') => 'TLS certificate or hostname verification failed.',
        str_contains($message, 'password authentication failed') => 'Database authentication rejected; check the private role password.',
        str_contains($message, 'could not translate host name') => 'Database hostname DNS resolution failed.',
        default => 'Connection or verification failed ('.get_class($exception).'); inspect privately.',
    };
    fwrite(STDERR, $reason.PHP_EOL);
    exit(1);
}
