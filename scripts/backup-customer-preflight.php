<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
use Symfony\Component\Process\Process;

try {
    $root = dirname(__DIR__);
    $env = Dotenv\Dotenv::createArrayBacked($root, '.env.preparation')->load();
    if (($env['DB_DATABASE'] ?? '') !== 'postgres' || ($env['DB_SSLMODE'] ?? '') !== 'verify-full'
        || !is_file($env['DB_SSLROOTCERT'] ?? '') || !empty($env['DB_URL'])
        || !in_array($env['DB_USERNAME'] ?? '', ['postgres', 'postgres.nnhfynhgyikaimconqwr'], true)
        || !preg_match('/^(db\.nnhfynhgyikaimconqwr\.supabase\.co|[a-z0-9-]+\.pooler\.supabase\.com)$/', $env['DB_HOST'] ?? '')) {
        throw new RuntimeException('Preparation policy rejected.');
    }
    $pdo = new PDO('pgsql:host='.$env['DB_HOST'].';port='.$env['DB_PORT'].';dbname=postgres;sslmode=verify-full;sslrootcert='.$env['DB_SSLROOTCERT'], $env['DB_USERNAME'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $identity = $pdo->query('SELECT current_user, current_database()')->fetch(PDO::FETCH_ASSOC);
    if ($identity['current_user'] !== 'postgres') { throw new RuntimeException('Owner identity rejected.'); }
    $folder = $root.'/.runtime/backups';
    if (!is_dir($folder)) { mkdir($folder, 0700, true); }
    $prefix = $folder.'/force-10c1-before-'.gmdate('Ymd-His');
    $process = new Process(['pg_dump', '--format=custom', '--schema=public', '--schema=force_backend', '--file='.$prefix.'.dump', '--no-password', '--lock-wait-timeout=10000'], $root, [
        'PGHOST' => $env['DB_HOST'], 'PGPORT' => $env['DB_PORT'], 'PGDATABASE' => 'postgres',
        'PGUSER' => $env['DB_USERNAME'], 'PGPASSWORD' => $env['DB_PASSWORD'],
        'PGSSLMODE' => 'verify-full', 'PGSSLROOTCERT' => $env['DB_SSLROOTCERT'], 'PGCONNECT_TIMEOUT' => '15',
    ], null, 120);
    $process->run();
    if (!$process->isSuccessful()) { throw new RuntimeException('Backup export failed; details suppressed.'); }
    $list = new Process(['pg_restore', '--list', $prefix.'.dump'], $root);
    $list->mustRun();
    file_put_contents($prefix.'.toc', $list->getOutput());
    $fingerprints = $pdo->query("SELECT c.relname, (SELECT count(*) FROM public.demo_catalog_products) AS products FROM pg_class c WHERE c.oid='public.demo_orders'::regclass")->fetchAll(PDO::FETCH_ASSOC);
    $source = [];
    foreach (['admin_users','demo_catalog_products','demo_catalog_variants','demo_orders','demo_order_items'] as $table) {
        $source[$table] = $pdo->query("SELECT count(*) AS rows, md5(coalesce(string_agg(row_to_json(t)::text,E'\n' ORDER BY row_to_json(t)::text),'')) AS hash FROM public.$table t")->fetch(PDO::FETCH_ASSOC);
    }
    $authIds = $pdo->query('SELECT user_id FROM public.admin_users')->fetchAll(PDO::FETCH_COLUMN);
    file_put_contents($prefix.'.auth-reference-ids.json', json_encode($authIds, JSON_THROW_ON_ERROR));
    file_put_contents($prefix.'.fingerprints.json', json_encode($source, JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
    $metadata = ['file' => basename($prefix.'.dump'), 'sha256' => hash_file('sha256', $prefix.'.dump'), 'bytes' => filesize($prefix.'.dump'), 'export_ok' => true, 'restore_verified' => false, 'scope' => ['public','force_backend'], 'auth_backup' => false];
    file_put_contents($folder.'/latest-customer-backup.json', json_encode($metadata, JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
    echo json_encode($metadata, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup preflight failed: '.get_class($e).'; details suppressed.'.PHP_EOL);
    exit(1);
}
