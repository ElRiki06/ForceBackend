<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ConcurrencyTest extends TestCase
{
    public function test_two_processes_commit_only_one_request(): void
    {
        $this->assertSame('force_backend_test', DB::connection()->getDatabaseName());
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $admin = (string)Str::uuid();
        $product = 'concurrent-'.Str::uuid();
        $key = (string)Str::uuid();
        $gate = storage_path('framework/testing-'.Str::uuid());
        $workers = [];
        try {
            DB::table('auth.users')->insert(['id' => $admin]);
            DB::table('admin_users')->insert(['user_id' => $admin]);
            DB::table('demo_catalog_products')->insert(['product_id' => $product,'product_name' => 'Concurrent Test','category_slug' => 'test','unit_price' => '12.34']);
            DB::table('demo_catalog_variants')->insert(['product_id' => $product,'variant_id' => 'v1','color' => 'Test','shoe_size' => '7']);
            foreach (['a','b'] as $worker) {
                $process = new Process([PHP_BINARY,'-c',base_path('.runtime/php.ini'),base_path('tests/concurrency-worker.php'),$admin,$product,$key,$gate,$worker], base_path(), null, null, 20);
                $process->start();
                $workers[] = $process;
            }
            $until = microtime(true) + 10;
            while (!file_exists($gate.'.a') || !file_exists($gate.'.b')) {
                if (microtime(true) > $until) {
                    throw new \RuntimeException(implode('\n', array_map(fn ($p) => $p->getErrorOutput().$p->getOutput(), $workers)));
                }
                usleep(10000);
            }
            file_put_contents($gate, 'go');
            $results = [];
            foreach ($workers as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                $results[] = json_decode($process->getOutput(), true, flags:JSON_THROW_ON_ERROR);
            }
            $this->assertSame($results[0]['id'], $results[1]['id']);
            $this->assertNotSame($results[0]['replayed'], $results[1]['replayed']);
            $this->assertSame(1, DB::table('force_backend.idempotency_keys')->where('admin_id', $admin)->count());
            $this->assertSame(1, DB::table('demo_order_items')->where('product_id', $product)->count());
        } finally {
            foreach ($workers as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            $ids = DB::table('force_backend.idempotency_keys')->where('admin_id', $admin)->pluck('order_id');
            DB::table('force_backend.idempotency_keys')->where('admin_id', $admin)->delete();
            DB::table('demo_orders')->whereIn('id', $ids)->delete();
            DB::table('demo_catalog_products')->where('product_id', $product)->delete();
            DB::table('auth.users')->where('id', $admin)->delete();
            foreach ([$gate,$gate.'.a',$gate.'.b'] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }
    }
}
