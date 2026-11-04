<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
try {
    $response = Http::baseUrl(rtrim((string) config('force.supabase_url'), '/'))
        ->acceptJson()->withHeaders(['apikey' => config('force.publishable_key')])
        ->withToken('invalid-integration-token')->connectTimeout(3)->timeout(6)->withoutRedirecting()->get('/auth/v1/user');
    echo json_encode(['provider_status' => $response->status()], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(in_array($response->status(), [401, 403], true) ? 0 : 1);
} catch (Throwable $exception) {
    $previous = $exception->getPrevious();
    $context = $previous && method_exists($previous, 'getHandlerContext') ? $previous->getHandlerContext() : [];
    preg_match('/cURL error (\d+)/', $exception->getMessage(), $error);
    echo json_encode(['exception_class' => get_class($exception), 'curl_errno' => $context['errno'] ?? ($error[1] ?? null)], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(1);
}
