<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CustomerProfileService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CustomerConcurrencyTest extends TestCase
{
    public static function modes(): array
    {
        return [['profile'], ['address'], ['order'], ['rate']];
    }

    #[DataProvider('modes')]
    public function test_independent_processes_preserve_customer_invariants(string $mode): void
    {
        $owner = (string) Str::uuid();
        $product = 'concurrent-customer-'.Str::uuid();
        $key = (string) Str::uuid();
        $gate = storage_path('framework/customer-test-'.Str::uuid());
        $workers = [];
        try {
            DB::table('auth.users')->insert(['id' => $owner]);
            if ($mode !== 'profile') {
                app(CustomerProfileService::class)->save($owner, ['full_name' => 'Concurrent Customer', 'phone' => '+50370000000'], true);
            }
            DB::table('demo_catalog_products')->insert(['product_id' => $product, 'product_name' => 'Concurrent Test', 'category_slug' => 'test', 'unit_price' => '0.10']);
            DB::table('demo_catalog_variants')->insert(['product_id' => $product, 'variant_id' => 'v', 'color' => 'Gold', 'shoe_size' => '7']);
            foreach (['a', 'b'] as $worker) {
                $process = new Process([PHP_BINARY, '-c', base_path('.runtime/php.ini'), base_path('tests/customer-concurrency-worker.php'), $mode, $owner, $product, $key, $gate, $worker], base_path(), null, null, 20);
                $process->start();
                $workers[] = $process;
            }
            $deadline = microtime(true) + 10;
            while (!is_file($gate.'.a') || !is_file($gate.'.b')) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('Worker start timeout: '.implode('\n', array_map(fn ($p) => $p->getErrorOutput().$p->getOutput(), $workers)));
                }
                usleep(10000);
            }
            file_put_contents($gate, 'go');
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertSame(1, DB::table('customer_profiles')->where('user_id', $owner)->count());
            if ($mode === 'profile') {
                $this->assertSame($owner, $results[0]['id']);
                $this->assertSame($owner, $results[1]['id']);
            } elseif ($mode === 'address') {
                $this->assertSame(2, DB::table('customer_addresses')->where('user_id', $owner)->count());
                $this->assertSame(1, DB::table('customer_addresses')->where('user_id', $owner)->where('is_default', true)->count());
            } elseif ($mode === 'order') {
                $this->assertSame($results[0]['id'], $results[1]['id']);
                $this->assertNotSame($results[0]['replayed'], $results[1]['replayed']);
                $this->assertSame(1, DB::table('demo_orders')->where('customer_id', $owner)->count());
                $this->assertSame(1, DB::table('force_backend.customer_idempotency_keys')->where('customer_id', $owner)->count());
                $this->assertSame(1, DB::table('demo_order_items')->where('product_id', $product)->count());
            } else {
                $attempts = array_column($results, 'attempts');
                sort($attempts);
                $this->assertSame([1, 2], $attempts);
                $this->assertSame(2, Cache::store('database')->get($key));
            }
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            DB::table('force_backend.customer_idempotency_keys')->where('customer_id', $owner)->delete();
            DB::table('demo_orders')->where('customer_id', $owner)->delete();
            DB::table('customer_addresses')->where('user_id', $owner)->delete();
            DB::table('customer_profiles')->where('user_id', $owner)->delete();
            DB::table('auth.users')->where('id', $owner)->delete();
            DB::table('demo_catalog_products')->where('product_id', $product)->delete();
            Cache::store('database')->forget($key);
            Cache::store('database')->forget($key.':timer');
            foreach ([$gate, $gate.'.a', $gate.'.b'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
