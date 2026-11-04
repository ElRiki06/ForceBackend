<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

// Authorized controlled integration only. Bearer arrives through stdin, never argv/files.
try {
    require dirname(__DIR__).'/vendor/autoload.php';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (! $app->environment('local') || config('app.debug') || config('database.connections.pgsql.sslmode') !== 'verify-full') {
        throw new LogicException('Unexpected runtime policy.');
    }
    $token = trim(stream_get_contents(STDIN));
    if ($token === '' || strlen($token) > 8192) {
        throw new LogicException('An authentic admin token is required through stdin.');
    }
    $http = Http::baseUrl('http://127.0.0.1:18080')->acceptJson()
        ->withToken($token)->connectTimeout(3)->timeout(30)->withoutRedirecting();
    $me = $http->get('/api/v1/admin/me');
    if ($me->status() !== 200 || $me->json('data.is_admin') !== true) {
        throw new LogicException('Administrator verification failed.');
    }
    $admin = $me->json('data.user_id');
    $db = $app->make('db')->connection('pgsql');
    $identity = $db->selectOne('SELECT current_user AS role, current_database() AS database');
    if ($identity->role !== 'force_api' || $identity->database !== 'postgres') {
        throw new LogicException('Unexpected database identity.');
    }
    $payload = json_decode(file_get_contents(dirname(__DIR__).'/docs/F03_DEMO_REQUEST.json'), true, flags: JSON_THROW_ON_ERROR);
    if ($db->table('force_backend.idempotency_keys')->where('admin_id', $admin)->where('key', $payload['idempotency_key'])->exists()) {
        throw new LogicException('Integration key already exists. Inspect its order; do not create a new key.');
    }
    $catalog = $db->selectOne('SELECT p.unit_price::text AS price FROM public.demo_catalog_products p
        JOIN public.demo_catalog_variants v ON v.product_id=p.product_id
        WHERE p.product_id=? AND v.variant_id=? AND p.is_active AND p.is_demo AND v.is_active',
        [$payload['items'][0]['product_id'], $payload['items'][0]['variant_id']]);
    if (! $catalog || $payload['items'][0]['quantity'] !== 1 || count($payload['items']) !== 1) {
        throw new LogicException('Unexpected test catalog or quantity.');
    }
    $counts = fn (): array => [
        'orders' => $db->table('public.demo_orders')->count(),
        'items' => $db->table('public.demo_order_items')->count(),
        'keys' => $db->table('force_backend.idempotency_keys')->count(),
    ];
    $before = $counts();
    $first = $http->post('/api/v1/demo-orders', $payload);
    $id = $first->json('data.id');
    if ($first->status() !== 201 || ! Str::isUuid($id ?? '') || $first->json('meta.replayed') !== false) {
        throw new LogicException('Initial creation did not match contract; inspect before retrying.');
    }
    $replay = $http->post('/api/v1/demo-orders', $payload);
    $changed = $payload;
    $changed['items'][0]['quantity'] = 2;
    $conflict = $http->post('/api/v1/demo-orders', $changed);
    $detail = $http->get('/api/v1/admin/orders/'.$id);
    $order = $db->table('public.demo_orders')->where('id', $id)->first();
    $items = $db->table('public.demo_order_items')->where('order_id', $id)->get();
    $keyCount = $db->table('force_backend.idempotency_keys')->where('admin_id', $admin)
        ->where('key', $payload['idempotency_key'])->where('order_id', $id)->count();
    $after = $counts();
    $checks = [
        'replayed' => $replay->status() === 200 && $replay->json('meta.replayed') === true && $replay->json('data.id') === $id,
        'conflict' => $conflict->status() === 409,
        'retrieved' => $detail->status() === 200 && $detail->json('data.id') === $id,
        'reference_demo' => $order && str_starts_with($order->reference, 'DEMO-'),
        'states_demo' => $order && $order->is_demo && $order->status === 'new' && $order->payment_status === 'unverified' && $order->currency === 'USD',
        'prices_from_database' => $order && count($items) === 1 && (int) $items[0]->quantity === 1
            && bccomp((string) $items[0]->unit_price, $catalog->price, 2) === 0
            && bccomp((string) $items[0]->line_total, $catalog->price, 2) === 0
            && bccomp((string) $order->subtotal, $catalog->price, 2) === 0,
        'one_persistent_key' => $keyCount === 1,
        'no_duplicates' => $after === ['orders' => $before['orders'] + 1, 'items' => $before['items'] + 1, 'keys' => $before['keys'] + 1],
    ];
    $evidence = ['verified' => ! in_array(false, $checks, true), 'order_id' => $id, 'reference' => $order?->reference,
        'expected_unit_price' => $catalog->price, 'http' => [$first->status(), $replay->status(), $conflict->status(), $detail->status()],
        'before' => $before, 'after' => $after, 'checks' => $checks];
    // Safe evidence only: no bearer, identity claims or customer payload.
    if (file_put_contents(dirname(__DIR__).'/docs/F03_ORDER_EVIDENCE.json', json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL) === false) {
        throw new RuntimeException('Safe evidence could not be saved; inspect the existing order before any retry.');
    }
    echo json_encode($evidence, JSON_THROW_ON_ERROR).PHP_EOL;
    exit($evidence['verified'] ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, 'Order verification stopped. Do not change the key or delete records; inspect the prepared integration state. Private details suppressed.'.PHP_EOL);
    exit(1);
}
