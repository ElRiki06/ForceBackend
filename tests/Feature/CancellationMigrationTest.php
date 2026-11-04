<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CancellationMigrationTest extends TestCase
{
    public function test_incremental_migration_preserves_catalog_and_historic_order(): void
    {
        DB::beginTransaction();
        try {
            DB::statement('ALTER TABLE public.demo_orders DROP COLUMN customer_cancellation_reason CASCADE, DROP COLUMN customer_cancellation_note, DROP COLUMN customer_cancelled_at');
            for ($i = 0; $i < 10; $i++) {
                DB::table('demo_catalog_products')->insert(['product_id' => 'cancel-migrate-'.$i, 'product_name' => 'Fixture '.$i, 'category_slug' => 'test', 'unit_price' => '12.34']);
            }
            for ($i = 0; $i < 96; $i++) {
                DB::table('demo_catalog_variants')->insert(['product_id' => 'cancel-migrate-'.($i % 10), 'variant_id' => 'v'.$i, 'color' => 'c'.$i, 'shoe_size' => '7']);
            }
            $id = (string) Str::uuid();
            DB::table('demo_orders')->insert(['id' => $id, 'reference' => 'DEMO-'.Str::uuid(), 'customer_name' => 'Historic Fixture', 'customer_email' => 'fixture@example.test', 'department' => 'Test', 'municipality' => 'Test', 'delivery_address' => 'Fixture address', 'subtotal' => '12.34', 'status' => 'cancelled']);
            $before = (array) DB::table('demo_orders')->where('id', $id)->first();
            $tables = ['admin_users', 'demo_catalog_products', 'demo_catalog_variants', 'demo_order_items', 'force_backend.idempotency_keys', 'force_backend.customer_idempotency_keys'];
            $snapshots = [];
            foreach ($tables as $table) {
                $snapshots[$table] = DB::table($table)->orderByRaw('1')->get()->toJson();
            }
            (require database_path('migrations/2026_10_31_015042_add_customer_cancellation_to_demo_orders.php'))->up();
            $after = (array) DB::table('demo_orders')->where('id', $id)->first();
            foreach (['customer_cancellation_reason', 'customer_cancellation_note', 'customer_cancelled_at'] as $column) {
                $this->assertNull($after[$column]);
                unset($after[$column]);
            }
            $this->assertSame($before, $after);
            foreach ($tables as $table) {
                $this->assertSame($snapshots[$table], DB::table($table)->orderByRaw('1')->get()->toJson());
            }
            $this->assertSame(10, DB::table('demo_catalog_products')->count());
            $this->assertSame(96, DB::table('demo_catalog_variants')->count());
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }
}
