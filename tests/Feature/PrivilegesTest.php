<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DemoOrderService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PrivilegesTest extends TestCase
{
    public function test_dedicated_role_can_create_but_cannot_edit_catalog_or_amounts(): void
    {
        $this->assertSame('force_backend_test', DB::connection()->getDatabaseName());
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        DB::beginTransaction();
        try {
            DB::unprepared("DO $$ BEGIN IF NOT EXISTS(SELECT 1 FROM pg_roles WHERE rolname='anon') THEN CREATE ROLE anon NOLOGIN; END IF; IF NOT EXISTS(SELECT 1 FROM pg_roles WHERE rolname='authenticated') THEN CREATE ROLE authenticated NOLOGIN; END IF; END $$;");
            $sql = file_get_contents(base_path('database/sql/least-privilege.sql'));
            $sql = preg_replace('/^BEGIN;|^COMMIT;/m', '', $sql);
            DB::unprepared($sql);
            $admin = (string)Str::uuid();
            DB::table('auth.users')->insert(['id' => $admin]);
            DB::table('admin_users')->insert(['user_id' => $admin]);
            DB::table('demo_catalog_products')->insert(['product_id' => 'privilege-test','product_name' => 'Test','category_slug' => 'test','unit_price' => '25.10']);
            DB::table('demo_catalog_variants')->insert(['product_id' => 'privilege-test','variant_id' => 'v1','color' => 'Test','shoe_size' => '7']);
            DB::statement('SET LOCAL ROLE force_api');
            $result = app(DemoOrderService::class)->create($admin, ['idempotency_key' => (string)Str::uuid(),'contact' => ['name' => 'Example','email' => 'test@example.com'],'delivery' => ['department' => 'Test','municipality' => 'Test','address' => 'Example address'],'items' => [['product_id' => 'privilege-test','variant_id' => 'v1','quantity' => 2]]]);
            $this->assertSame('50.20', $result['order']->subtotal);
            foreach ([['demo_catalog_products','unit_price'],['demo_orders','subtotal'],['admin_users','user_id']] as [$table,$column]) {
                $permission = DB::selectOne('select has_column_privilege(current_user, ?, ?, ?) as allowed', [$table,$column,'UPDATE']);
                $this->assertFalse($permission->allowed);
            }
            $this->assertFalse(DB::selectOne("select has_table_privilege('anon','demo_orders','INSERT') as allowed")->allowed);
            $cache = Cache::store('database');
            $this->assertTrue($cache->put('runtime-privilege-test', 'persisted', 60));
            $this->assertSame('persisted', $cache->get('runtime-privilege-test'));
            $this->assertTrue($cache->put('runtime-counter', 1, 60));
            $this->assertSame(2, $cache->increment('runtime-counter'));
            $lock = $cache->lock('runtime-privilege-lock', 30);
            $this->assertTrue($lock->get());
            $this->assertTrue(DB::table('force_backend.cache_locks')->where('owner', $lock->owner())->exists());
            $this->assertTrue($lock->release());
            $this->assertFalse(DB::table('force_backend.cache_locks')->where('owner', $lock->owner())->exists());
            $this->assertTrue($cache->forget('runtime-privilege-test'));
        } finally {
            DB::rollBack();
        }
    }
}
