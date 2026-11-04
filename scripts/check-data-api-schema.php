<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
try {
    $response = Http::baseUrl('https://nnhfynhgyikaimconqwr.supabase.co')
        ->withHeaders(['apikey' => config('force.publishable_key'), 'Accept-Profile' => 'force_backend'])
        ->acceptJson()->connectTimeout(3)->timeout(10)->withoutRedirecting()
        ->get('/rest/v1/idempotency_keys', ['select' => 'key', 'limit' => 0]);
    $excluded = $response->status() === 406 && $response->json('code') === 'PGRST106';
    echo json_encode(['http' => $response->status(), 'schema_excluded' => $excluded], JSON_THROW_ON_ERROR).PHP_EOL;
    exit($excluded ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, 'Data API schema verification failed; private details suppressed.'.PHP_EOL);
    exit(1);
}
