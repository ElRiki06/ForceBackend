<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';
[$script, $mode, $owner, $product, $key, $gate, $worker] = $argv;
if ($mode === 'rate') {
    putenv('CACHE_STORE=database');
    $_ENV['CACHE_STORE'] = $_SERVER['CACHE_STORE'] = 'database';
}
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.connections.pgsql.host') !== '127.0.0.1'
    || (string) config('database.connections.pgsql.port') !== '55439'
    || config('database.connections.pgsql.database') !== 'force_backend_test'
    || !empty(config('database.connections.pgsql.url'))) {
    throw new RuntimeException('Isolated database required.');
}
file_put_contents($gate.'.'.$worker, 'ready');
$deadline = microtime(true) + 10;
while (!is_file($gate)) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Worker gate timeout.');
    }
    usleep(10000);
}
$result = match ($mode) {
    'profile' => ['id' => app(App\Services\CustomerProfileService::class)->save($owner, ['full_name' => 'Concurrent Customer', 'phone' => '+50370000000'], true)->user_id],
    'address' => ['id' => app(App\Services\CustomerAddressService::class)->save($owner, [
        'department' => 'Test', 'municipality' => 'Test', 'address' => 'Fictitious concurrent address', 'is_default' => true,
    ])->id],
    'order' => (function () use ($owner, $product, $key): array {
        $r = app(App\Services\DemoOrderService::class)->createCustomer(new App\Services\VerifiedCustomerIdentity($owner, 'concurrent@example.com'), [
            'idempotency_key' => $key, 'delivery' => ['department' => 'Test', 'municipality' => 'Test', 'address' => 'Fictitious concurrent address'],
            'items' => [['product_id' => $product, 'variant_id' => 'v', 'quantity' => 3]],
        ]);
        return ['id' => $r['order']->id, 'replayed' => $r['replayed']];
    })(),
    'rate' => ['attempts' => Illuminate\Support\Facades\RateLimiter::hit($key, 60)],
    default => throw new RuntimeException('Unknown worker operation.'),
};
echo json_encode($result, JSON_THROW_ON_ERROR);
