<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = config('database.connections.pgsql');
echo json_encode([
    'isolated' => app()->environment('testing') && $db['host'] === '127.0.0.1' && (string) $db['port'] === '55439'
        && $db['database'] === 'force_backend_test' && $db['username'] === 'force_test' && empty($db['url'])
        && $db['password'] === '' && $db['sslmode'] === 'disable' && empty($db['sslrootcert'])
        && config('force.supabase_url') === 'https://supabase.invalid' && !$app->configurationIsCached(),
], JSON_THROW_ON_ERROR);
