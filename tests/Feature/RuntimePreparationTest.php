<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class RuntimePreparationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        DB::unprepared("DO $$ BEGIN IF NOT EXISTS(SELECT 1 FROM pg_roles WHERE rolname='anon') THEN CREATE ROLE anon NOLOGIN; END IF; IF NOT EXISTS(SELECT 1 FROM pg_roles WHERE rolname='authenticated') THEN CREATE ROLE authenticated NOLOGIN; END IF; END $$;");
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public static function unsafeRoles(): array
    {
        return [
            'inherited role' => ['GRANT pg_read_all_data TO force_api'],
            'set role without inheritance' => ['GRANT pg_read_all_data TO force_api WITH INHERIT FALSE, SET TRUE'],
            'untrusted member' => ['GRANT force_api TO authenticated'],
            'replication' => ['ALTER ROLE force_api REPLICATION'],
            'active login' => ['ALTER ROLE force_api LOGIN'],
            'schema creation through PUBLIC' => ['GRANT CREATE ON SCHEMA public TO PUBLIC'],
            'direct monetary update' => ['GRANT UPDATE (subtotal) ON public.demo_orders TO force_api'],
            'PUBLIC monetary update' => ['GRANT UPDATE (subtotal) ON public.demo_orders TO PUBLIC'],
            'delegatable read' => ['GRANT SELECT ON public.admin_users TO force_api WITH GRANT OPTION'],
            'PUBLIC security definer' => ['CREATE FUNCTION public.audit_definer() RETURNS boolean LANGUAGE sql SECURITY DEFINER AS $$ SELECT true $$'],
            'table ownership' => ['CREATE TABLE public.audit_owned_by_runtime (id integer); ALTER TABLE public.audit_owned_by_runtime OWNER TO force_api'],
        ];
    }

    #[DataProvider('unsafeRoles')]
    public function test_preparation_rejects_unsafe_existing_role(string $poison): void
    {
        DB::unprepared('CREATE ROLE force_api NOLOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS');
        DB::unprepared($poison);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('force_api');
        $this->applyPrivileges();
    }

    public static function incompatibleTables(): array
    {
        return [
            'wrong type' => ['ALTER TABLE force_backend.idempotency_keys ALTER COLUMN payload_hash TYPE varchar(64)'],
            'missing primary key' => ['ALTER TABLE force_backend.cache_locks DROP CONSTRAINT cache_locks_pkey'],
            'cascading foreign key' => ['ALTER TABLE force_backend.idempotency_keys DROP CONSTRAINT idempotency_keys_order_id_fkey; ALTER TABLE force_backend.idempotency_keys ADD FOREIGN KEY (order_id) REFERENCES public.demo_orders(id) ON DELETE CASCADE'],
            'unexpected check' => ['ALTER TABLE force_backend.cache ADD CONSTRAINT audit_expiration CHECK (expiration > 0)'],
            'unexpected default' => ['ALTER TABLE force_backend.cache ALTER COLUMN expiration SET DEFAULT 0'],
            'nullable value' => ['ALTER TABLE force_backend.cache ALTER COLUMN value DROP NOT NULL'],
            'unlogged table' => ['ALTER TABLE force_backend.cache SET UNLOGGED'],
        ];
    }

    #[DataProvider('incompatibleTables')]
    public function test_migration_rejects_incompatible_existing_table(string $poison): void
    {
        DB::unprepared($poison);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Incompatible runtime table');
        $this->migration()->up();
    }

    public function test_repeated_preparation_preserves_public_data_and_existing_keys(): void
    {
        $admin = '33333333-3333-4333-8333-333333333333';
        DB::table('auth.users')->insert(['id' => $admin]);
        DB::table('admin_users')->insert(['user_id' => $admin]);
        for ($i = 0; $i < 10; $i++) {
            DB::table('demo_catalog_products')->insert(['product_id' => 'prepare-'.$i, 'product_name' => 'Preserved '.$i, 'category_slug' => 'test', 'unit_price' => '12.34']);
        }
        for ($i = 0; $i < 96; $i++) {
            DB::table('demo_catalog_variants')->insert(['product_id' => 'prepare-'.($i % 10), 'variant_id' => 'v'.$i, 'color' => 'c'.$i, 'shoe_size' => '7']);
        }
        $order = app(\App\Services\DemoOrderService::class)->create($admin, [
            'idempotency_key' => '44444444-4444-4444-8444-444444444444',
            'contact' => ['name' => 'Example', 'email' => 'test@example.com'],
            'delivery' => ['department' => 'Test', 'municipality' => 'Test', 'address' => 'Example address'],
            'items' => [['product_id' => 'prepare-0', 'variant_id' => 'v0', 'quantity' => 1]],
        ])['order'];
        $before = $this->dataSnapshot();
        $this->migration()->up();
        $this->applyPrivileges();
        $this->migration()->up();
        $this->applyPrivileges();
        $this->assertSame($before, $this->dataSnapshot());
        $this->assertTrue(DB::table('force_backend.idempotency_keys')->where('order_id', $order->id)->exists());
        $this->assertFalse(DB::selectOne("SELECT rolcanlogin FROM pg_roles WHERE rolname='force_api'")->rolcanlogin);
    }

    public function test_targeted_artisan_run_records_migration_once(): void
    {
        config(['database.migrations.table' => 'force_backend.audit_migrations']);
        $arguments = [
            '--path' => 'database/migrations/2026_10_23_000001_create_backend_runtime.php',
            '--schema-path' => '.runtime/nonexistent-audit-schema.sql',
            '--force' => true,
            '--no-interaction' => true,
        ];
        $this->artisan('migrate', $arguments)->assertExitCode(0);
        $this->artisan('migrate', $arguments)->assertExitCode(0);
        $this->assertSame(1, DB::table('force_backend.audit_migrations')->where('migration', '2026_10_23_000001_create_backend_runtime')->count());
    }

    public function test_fresh_runtime_creation_removes_public_table_access(): void
    {
        DB::unprepared('DROP TABLE force_backend.idempotency_keys, force_backend.cache, force_backend.cache_locks');
        $this->migration()->up();
        foreach (['idempotency_keys', 'cache', 'cache_locks'] as $table) {
            $this->assertNotNull(DB::selectOne('SELECT to_regclass(?) AS name', ['force_backend.'.$table])->name);
            $this->assertFalse(DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS allowed', ['anon', 'force_backend.'.$table, 'SELECT'])->allowed);
        }
    }

    public function test_preparation_works_for_a_non_superuser_owner_with_createrole(): void
    {
        DB::unprepared('CREATE ROLE audit_provisioner NOLOGIN CREATEROLE NOSUPERUSER NOBYPASSRLS');
        DB::unprepared('GRANT CREATE ON DATABASE force_backend_test TO audit_provisioner');
        DB::unprepared('GRANT USAGE ON SCHEMA public TO audit_provisioner; ALTER SCHEMA force_backend OWNER TO audit_provisioner');
        foreach (['public.admin_users', 'public.demo_catalog_products', 'public.demo_catalog_variants', 'public.demo_orders', 'public.demo_order_items', 'force_backend.idempotency_keys', 'force_backend.cache', 'force_backend.cache_locks'] as $table) {
            DB::statement('ALTER TABLE '.$table.' OWNER TO audit_provisioner');
        }
        DB::statement('SET LOCAL ROLE audit_provisioner');
        $this->migration()->up();
        $this->applyPrivileges();
        DB::statement('RESET ROLE');
        $this->assertFalse(DB::selectOne("SELECT rolsuper FROM pg_roles WHERE rolname='audit_provisioner'")->rolsuper);
        $this->assertTrue(DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_auth_members WHERE roleid='force_api'::regrole AND member='audit_provisioner'::regrole AND admin_option) AS allowed")->allowed);
    }

    private function migration(): \Illuminate\Database\Migrations\Migration
    {
        return require base_path('database/migrations/2026_10_23_000001_create_backend_runtime.php');
    }

    private function applyPrivileges(): void
    {
        DB::transaction(function (): void {
            $sql = file_get_contents(base_path('database/sql/least-privilege.sql'));
            DB::unprepared(preg_replace('/^BEGIN;|^COMMIT;/m', '', $sql));
        });
    }

    private function dataSnapshot(): array
    {
        $snapshot = [];
        foreach (['admin_users', 'demo_catalog_products', 'demo_catalog_variants', 'demo_orders', 'demo_order_items', 'force_backend.idempotency_keys'] as $table) {
            $snapshot[$table] = DB::table($table)->orderByRaw('1')->get()->toJson();
        }
        return $snapshot;
    }
}
