<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Symfony\Component\Process\Process;
try {
    $root = dirname(__DIR__);
    $env = Dotenv\Dotenv::createArrayBacked($root, '.env.preparation')->load();
    $backup = json_decode(file_get_contents($root.'/.runtime/backups/latest-customer-backup.json'), true, flags: JSON_THROW_ON_ERROR);
    if (empty($backup['restore_verified']) || ($env['DB_SSLMODE'] ?? '') !== 'verify-full'
        || ($env['DB_DATABASE'] ?? '') !== 'postgres' || ($env['DB_MIGRATIONS_TABLE'] ?? '') !== 'force_backend.migrations'
        || !empty($env['DB_URL']) || !in_array($env['DB_USERNAME'] ?? '', ['postgres','postgres.nnhfynhgyikaimconqwr'], true)
        || !preg_match('/^(db\.nnhfynhgyikaimconqwr\.supabase\.co|[a-z0-9-]+\.pooler\.supabase\.com)$/', $env['DB_HOST'] ?? '')
        || is_file($root.'/.runtime/no-customer-schema.sql')) { throw new RuntimeException('Deployment guard rejected.'); }
    $archive = $root.'/.runtime/backups/'.basename($backup['file']);
    if (hash_file('sha256', $archive) !== $backup['sha256']) { throw new RuntimeException('Backup digest changed.'); }
    $pdo = new PDO('pgsql:host='.$env['DB_HOST'].';port='.$env['DB_PORT'].';dbname=postgres;sslmode=verify-full;sslrootcert='.$env['DB_SSLROOTCERT'], $env['DB_USERNAME'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET TIME ZONE 'UTC'");
    if ($pdo->query('SELECT current_user')->fetchColumn() !== 'postgres') { throw new RuntimeException('Owner identity mismatch.'); }
    $expected = json_decode(file_get_contents(substr($archive,0,-5).'.fingerprints.json'),true,flags:JSON_THROW_ON_ERROR);
    $fingerprint = function (string $table) use ($pdo): array {
        $columns = $pdo->query("SELECT string_agg(quote_ident(attname),',' ORDER BY attnum) FROM pg_attribute WHERE attrelid='public.$table'::regclass AND attnum>0 AND NOT attisdropped AND attname NOT IN ('customer_id','customer_phone')")->fetchColumn();
        return $pdo->query("SELECT count(*) AS rows, md5(coalesce(string_agg(row_to_json(t)::text,E'\n' ORDER BY row_to_json(t)::text),'')) AS hash FROM (SELECT $columns FROM public.$table) t")->fetch(PDO::FETCH_ASSOC);
    };
    foreach ($expected as $table=>$value) { if ($fingerprint($table)!==$value) { throw new RuntimeException('Data changed since backup; stop for review.'); } }
    $migration='2026_10_28_201006_create_customer_checkout';
    $history=$pdo->query("SELECT migration FROM force_backend.migrations ORDER BY migration")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('2026_10_23_000001_create_backend_runtime',$history,true)) { throw new RuntimeException('Missing runtime journal.'); }
    $env['APP_ENV']='local'; $env['APP_DEBUG']='false'; $env['DB_URL']='';
    $env['APP_CONFIG_CACHE']=$root.'/.runtime/remote-preparation-no-cache.php';
    if(is_file($env['APP_CONFIG_CACHE'])) { throw new RuntimeException('Unexpected preparation cache.'); }
    $run=new Process([PHP_BINARY,'-c',$root.'/.runtime/php.ini',$root.'/artisan','migrate','--env=preparation','--path=database/migrations/'.$migration.'.php','--schema-path=.runtime/no-customer-schema.sql','--no-interaction'], $root,$env,null,90);
    $run->run();
    if(!$run->isSuccessful()) { throw new RuntimeException('Targeted migration failed; details suppressed.'); }
    echo "Targeted Laravel migration completed.\n";
    $pg=['PGHOST'=>$env['DB_HOST'],'PGPORT'=>$env['DB_PORT'],'PGDATABASE'=>'postgres','PGUSER'=>$env['DB_USERNAME'],'PGPASSWORD'=>$env['DB_PASSWORD'],'PGSSLMODE'=>'verify-full','PGSSLROOTCERT'=>$env['DB_SSLROOTCERT'],'PGCONNECT_TIMEOUT'=>'15'];
    $grants=new Process(['psql','-X','--no-password','-v','ON_ERROR_STOP=1','-f',$root.'/database/sql/customer-least-privilege.sql'],$root,$pg,null,60);
    $grants->run();
    if(!$grants->isSuccessful()) { throw new RuntimeException('Incremental grants failed; migration may already be recorded. Details suppressed.'); }
    $checks=[];
    foreach($expected as $table=>$value) { $checks[$table]=$fingerprint($table)===$value; }
    $count=(int)$pdo->query("SELECT count(*) FROM force_backend.migrations WHERE migration='$migration'")->fetchColumn();
    $evidence=['migration'=>$migration,'migration_records'=>$count,'grants_applied'=>true,'historical_data_unchanged'=>$checks,'backup_sha256'=>$backup['sha256'],'customer_auth_test'=>'pending real customer session','demo_order_created'=>false];
    file_put_contents($root.'/docs/CUSTOMER_CHECKOUT_REMOTE_EVIDENCE.json',json_encode($evidence,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    echo json_encode($evidence,JSON_THROW_ON_ERROR).PHP_EOL;
    if($count!==1 || in_array(false,$checks,true)) { throw new RuntimeException('Post-deployment verification mismatch.'); }
} catch(Throwable $e) { fwrite(STDERR,'Remote preparation stopped: '.get_class($e).'; '.($e instanceof RuntimeException && !$e instanceof PDOException ? $e->getMessage() : 'details suppressed').PHP_EOL); exit(1); }
