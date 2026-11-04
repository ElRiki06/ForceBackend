<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Symfony\Component\Process\Process;
try {
    $folder = dirname(__DIR__).'/.runtime/backups';
    $meta = json_decode(file_get_contents($folder.'/latest-customer-backup.json'), true, flags: JSON_THROW_ON_ERROR);
    $archive = $folder.'/'.basename($meta['file']);
    if (hash_file('sha256', $archive) !== $meta['sha256']) { throw new RuntimeException('Archive changed.'); }
    $db = 'force_restore_'.gmdate('Ymd_His');
    $admin = new PDO('pgsql:host=127.0.0.1;port=55439;dbname=postgres;sslmode=disable', 'force_test', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec('CREATE DATABASE '.$db);
    $local = new PDO('pgsql:host=127.0.0.1;port=55439;dbname='.$db.';sslmode=disable', 'force_test', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $local->exec("SET TIME ZONE 'UTC'");
    foreach (['anon','authenticated','force_api','service_role'] as $role) {
        if (!$local->query("SELECT 1 FROM pg_roles WHERE rolname='$role'")->fetchColumn()) { $local->exec("CREATE ROLE $role NOLOGIN NOINHERIT"); }
    }
    $local->exec("CREATE SCHEMA auth; CREATE TABLE auth.users(id uuid PRIMARY KEY); CREATE FUNCTION auth.uid() RETURNS uuid LANGUAGE sql AS 'SELECT NULL::uuid'; CREATE FUNCTION auth.role() RETURNS text LANGUAGE sql AS 'SELECT NULL::text'; CREATE FUNCTION auth.jwt() RETURNS jsonb LANGUAGE sql AS 'SELECT NULL::jsonb'");
    $prefix = substr($archive, 0, -5);
    // A new PostgreSQL database already contains public. Keep every object/data entry.
    $toc = file_get_contents($prefix.'.toc');
    $restoreList = $prefix.'.restore-list';
    file_put_contents($restoreList, preg_replace('/^\d+; \d+ \d+ SCHEMA - public .*$/m', '; public schema already exists in the new local database', $toc));
    $insert = $local->prepare('INSERT INTO auth.users(id) VALUES (?)');
    foreach (json_decode(file_get_contents($prefix.'.auth-reference-ids.json'), true, flags: JSON_THROW_ON_ERROR) as $id) { $insert->execute([$id]); }
    $process = new Process(['pg_restore','--exit-on-error','--no-owner','--no-privileges','--use-list='.$restoreList,'--host=127.0.0.1','--port=55439','--username=force_test','--dbname='.$db,$archive], dirname(__DIR__), ['PGPASSWORD'=>'','PGSSLMODE'=>'disable'], null, 90);
    $process->run();
    if (!$process->isSuccessful()) {
        $error = $process->getErrorOutput();
        echo json_encode(['restore_failed'=>true,'public_schema_exists'=>str_contains($error,'schema "public" already exists'), 'missing_role'=>str_contains($error,'does not exist'), 'permission_denied'=>str_contains($error,'permission denied')]).PHP_EOL;
        throw new RuntimeException('Restore failed; details suppressed.');
    }
    $expected = json_decode(file_get_contents($prefix.'.fingerprints.json'), true, flags: JSON_THROW_ON_ERROR);
    $checks = [];
    foreach ($expected as $table => $fingerprint) {
        $actual = $local->query("SELECT count(*) AS rows, md5(coalesce(string_agg(row_to_json(t)::text,E'\n' ORDER BY row_to_json(t)::text),'')) AS hash FROM public.$table t")->fetch(PDO::FETCH_ASSOC);
        $checks[$table] = $actual === $fingerprint;
        if (!$checks[$table]) { throw new RuntimeException('Restored data mismatch.'); }
    }
    $meta['restore_verified'] = true;
    $meta['restore_database'] = $db;
    $meta['public_data_checks'] = $checks;
    $meta['restore_scope_note'] = 'Local restore omits owner/ACL application; archive retains ACL. auth.users UUID stubs/functions only; NOT an Auth backup.';
    file_put_contents($folder.'/latest-customer-backup.json', json_encode($meta, JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    echo json_encode($meta, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR, 'Local backup verification failed: '.get_class($e).'; '.($e instanceof RuntimeException && !$e instanceof PDOException ? $e->getMessage() : 'details suppressed').PHP_EOL); exit(1); }
