<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DemoOrderService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CustomerMigrationTest extends TestCase
{
    private const MIGRATION = '2026_10_28_201006_create_customer_checkout';

    protected function setUp(): void
    {
        parent::setUp();
        // Only the asserted isolated database; all DDL is rolled back in tearDown.
        DB::beginTransaction();
        DB::unprepared('DROP TABLE force_backend.customer_idempotency_keys, public.customer_addresses');
        DB::unprepared('ALTER TABLE public.demo_orders DROP COLUMN customer_id CASCADE, DROP COLUMN customer_phone CASCADE');
        DB::unprepared('DROP TABLE public.customer_profiles');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_incremental_migration_preserves_catalog_admin_order_items_and_keys(): void
    {
        $id = (string) Str::uuid();
        DB::table('auth.users')->insert(['id' => $id]);
        DB::table('admin_users')->insert(['user_id' => $id]);
        for ($i = 0; $i < 10; $i++) {
            DB::table('demo_catalog_products')->insert(['product_id' => 'migration-'.$i, 'product_name' => 'Preserved '.$i, 'category_slug' => 'test', 'unit_price' => '12.34']);
        }
        for ($i = 0; $i < 96; $i++) {
            DB::table('demo_catalog_variants')->insert(['product_id' => 'migration-'.($i % 10), 'variant_id' => 'v'.$i, 'color' => 'c'.$i, 'shoe_size' => '7']);
        }
        $order = app(DemoOrderService::class)->create($id, [
            'idempotency_key' => (string) Str::uuid(), 'contact' => ['name' => 'Historic Example', 'email' => 'historic@example.com'],
            'delivery' => ['department' => 'Example', 'municipality' => 'Example', 'address' => 'Fictitious historic address'],
            'items' => [['product_id' => 'migration-0', 'variant_id' => 'v0', 'quantity' => 3]],
        ])['order'];
        $tables = ['admin_users', 'demo_catalog_products', 'demo_catalog_variants', 'demo_order_items', 'force_backend.idempotency_keys'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->orderByRaw('1')->get()->toJson();
        }
        $oldOrder = (array) DB::table('demo_orders')->where('id', $order->id)->first();
        $this->migration()->up();
        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->orderByRaw('1')->get()->toJson());
        }
        $newOrder = (array) DB::table('demo_orders')->where('id', $order->id)->first();
        $this->assertNull($newOrder['customer_id']);
        $this->assertNull($newOrder['customer_phone']);
        unset($newOrder['customer_id'], $newOrder['customer_phone']);
        $this->assertSame($oldOrder, $newOrder);
        $this->assertSame(10, DB::table('demo_catalog_products')->count());
        $this->assertSame(96, DB::table('demo_catalog_variants')->count());
        foreach (['customer_profiles', 'customer_addresses', 'force_backend.customer_idempotency_keys'] as $table) {
            $this->assertTrue(DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid=?::regclass', [$table])->relrowsecurity);
        }
    }

    public function test_targeted_artisan_run_registers_customer_migration_once(): void
    {
        config(['database.migrations.table' => 'force_backend.customer_test_migrations']);
        $arguments = ['--path' => 'database/migrations/'.self::MIGRATION.'.php',
            '--schema-path' => '.runtime/no-customer-test-dump.sql', '--no-interaction' => true];
        $this->artisan('migrate', $arguments)->assertExitCode(0);
        $this->artisan('migrate', $arguments)->assertExitCode(0);
        $this->assertSame(1, DB::table('force_backend.customer_test_migrations')->where('migration', self::MIGRATION)->count());
    }

    public function test_unrecorded_existing_customer_structure_aborts_instead_of_accepting_drift(): void
    {
        DB::unprepared('CREATE TABLE public.customer_profiles (arbitrary text)');
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Customer schema already exists');
        $this->migration()->up();
    }

    public function test_automatic_rollback_cannot_erase_customer_history(): void
    {
        $this->expectException(\LogicException::class);
        $this->migration()->down();
    }

    public function test_baseline_type_drift_aborts_before_creating_customer_tables(): void
    {
        DB::unprepared('ALTER TABLE public.demo_orders ALTER COLUMN customer_email TYPE varchar(254)');
        try {
            $this->migration()->up();
            $this->fail('Baseline drift was accepted.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Incompatible commercial baseline', $exception->getMessage());
            $this->assertNull(DB::selectOne("SELECT to_regclass('public.customer_profiles') AS name")->name);
        }
    }

    private function migration(): \Illuminate\Database\Migrations\Migration
    {
        return require base_path('database/migrations/'.self::MIGRATION.'.php');
    }
}
