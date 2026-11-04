<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';
putenv('APP_ENV=testing');
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.connections.pgsql.host') !== '127.0.0.1' || config('database.connections.pgsql.port') !== '55439' || config('database.connections.pgsql.database') !== 'force_backend_test') {
    throw new RuntimeException('Isolated test database required.');
}
[$script, $admin, $product, $key, $gate, $worker] = $argv;
file_put_contents($gate.'.'.$worker, 'ready');
$until = microtime(true) + 10;
while (!file_exists($gate)) {
    if (microtime(true) > $until) {
        throw new RuntimeException('Test gate timeout.');
    }
    usleep(10000);
}
$result = app(App\Services\DemoOrderService::class)->create($admin, [
    'idempotency_key' => $key, 'contact' => ['name' => 'Concurrent Example', 'email' => 'test@example.com'],
    'delivery' => ['department' => 'Test', 'municipality' => 'Test', 'address' => 'Example address'],
    'items' => [['product_id' => $product, 'variant_id' => 'v1', 'quantity' => 2]],
]);
echo json_encode(['id' => $result['order']->id, 'replayed' => $result['replayed']], JSON_THROW_ON_ERROR);
