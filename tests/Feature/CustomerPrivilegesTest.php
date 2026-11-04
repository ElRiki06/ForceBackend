<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CustomerAddressService;
use App\Services\CustomerProfileService;
use App\Services\DemoOrderService;
use App\Services\VerifiedCustomerIdentity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CustomerPrivilegesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        DB::unprepared("DO $$ BEGIN IF NOT EXISTS(SELECT 1 FROM pg_roles WHERE rolname='anon') THEN CREATE ROLE anon NOLOGIN; END IF; IF NOT EXISTS(SELECT 1 FROM pg_roles WHERE rolname='authenticated') THEN CREATE ROLE authenticated NOLOGIN; END IF; END $$;");
        $this->apply('least-privilege.sql');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function apply(string $file = 'customer-least-privilege.sql'): void
    {
        DB::transaction(fn () => DB::unprepared(preg_replace('/^BEGIN;|^COMMIT;/m', '', file_get_contents(base_path('database/sql/'.$file)))));
    }

    public function test_runtime_can_manage_customers_and_create_order_without_elevated_rights(): void
    {
        DB::statement('ALTER ROLE force_api LOGIN');
        $this->apply();
        $this->apply();
        $id = (string) Str::uuid();
        DB::table('auth.users')->insert(['id' => $id]);
        DB::table('demo_catalog_products')->insert(['product_id' => 'customer-priv', 'product_name' => 'Privilege test', 'category_slug' => 'test', 'unit_price' => '0.10']);
        DB::table('demo_catalog_variants')->insert(['product_id' => 'customer-priv', 'variant_id' => 'v', 'color' => 'Gold', 'shoe_size' => '7']);
        DB::statement('SET LOCAL ROLE force_api');
        $profiles = app(CustomerProfileService::class);
        $profiles->save($id, ['full_name' => 'Customer Example', 'phone' => '+50370000000'], true);
        $profiles->save($id, ['full_name' => 'Customer Updated'], false);
        $addresses = app(CustomerAddressService::class);
        $delivery = ['department' => 'Example', 'municipality' => 'Example', 'address' => 'Fictitious address'];
        $a = $addresses->save($id, [...$delivery, 'is_default' => true]);
        $b = $addresses->save($id, [...$delivery, 'is_default' => true]);
        $addresses->save($id, ['is_default' => true], $a->id);
        $addresses->save($id, ['is_default' => true], $a->id);
        $this->assertSame(1, DB::table('customer_addresses')->where('is_default', true)->count());
        $order = app(DemoOrderService::class)->createCustomer(new VerifiedCustomerIdentity($id, 'customer@example.com'), [
            'idempotency_key' => (string) Str::uuid(), 'address_id' => $a->id,
            'items' => [['product_id' => 'customer-priv', 'variant_id' => 'v', 'quantity' => 3]],
        ])['order'];
        $this->assertSame('0.30', $order->subtotal);
        $this->assertSame('+50370000000', $order->customer_phone);
        $addresses->delete($id, $b->id);
        foreach ([['customer_profiles', 'user_id'], ['customer_addresses', 'user_id'], ['demo_orders', 'customer_id'], ['demo_orders', 'customer_phone'], ['demo_orders', 'subtotal'], ['admin_users', 'user_id'], ['demo_catalog_products', 'unit_price']] as [$table, $column]) {
            $this->assertFalse(DB::selectOne('SELECT has_column_privilege(current_user, ?, ?, ?) AS allowed', [$table, $column, 'UPDATE'])->allowed);
        }
        foreach (['customer_profiles', 'demo_orders', 'force_backend.customer_idempotency_keys'] as $table) {
            $this->assertFalse(DB::selectOne('SELECT has_table_privilege(current_user, ?, ?) AS allowed', [$table, 'DELETE'])->allowed);
        }
        $this->assertFalse(DB::selectOne("SELECT rolbypassrls FROM pg_roles WHERE rolname=current_user")->rolbypassrls);
        DB::statement('RESET ROLE');
        foreach (['anon', 'authenticated'] as $role) {
            foreach (['customer_profiles', 'customer_addresses', 'force_backend.customer_idempotency_keys'] as $table) {
                $this->assertFalse(DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS allowed', [$role, $table, 'SELECT,INSERT,UPDATE,DELETE'])->allowed);
            }
        }
    }

    public static function poisons(): array
    {
        return [
            ['GRANT pg_read_all_data TO force_api'],
            ['ALTER ROLE force_api BYPASSRLS'],
            ['GRANT UPDATE (subtotal) ON public.demo_orders TO PUBLIC'],
            ['GRANT UPDATE (user_id) ON public.customer_addresses TO force_api'],
            ['GRANT SELECT (phone) ON public.customer_profiles TO authenticated'],
            ['GRANT DELETE ON force_backend.customer_idempotency_keys TO force_api'],
            ['GRANT force_api TO authenticated'],
            ['ALTER TABLE public.customer_profiles DISABLE ROW LEVEL SECURITY'],
            ['CREATE SEQUENCE public.customer_audit_sequence; GRANT USAGE ON SEQUENCE public.customer_audit_sequence TO force_api'],
            ['GRANT USAGE ON SCHEMA public TO force_api WITH GRANT OPTION'],
        ];
    }

    #[DataProvider('poisons')]
    public function test_incremental_script_rejects_unexpected_effective_permissions(string $sql): void
    {
        DB::unprepared($sql);
        try {
            $this->apply();
            $this->fail('Unsafe effective permission was accepted.');
        } catch (QueryException $exception) {
            $this->assertMatchesRegularExpression('/ERROR:\s+(force_api|RLS required|Unexpected direct customer access)/', $exception->getPrevious()->getMessage());
        }
    }

    public function test_database_rejects_a_second_default_even_outside_application(): void
    {
        $id = (string) Str::uuid();
        DB::table('auth.users')->insert(['id' => $id]);
        app(CustomerProfileService::class)->save($id, ['full_name' => 'Example'], true);
        $data = ['user_id' => $id, 'department' => 'Test', 'municipality' => 'Test', 'address' => 'Test address', 'is_default' => true];
        DB::table('customer_addresses')->insert(['id' => (string) Str::uuid(), ...$data]);
        $this->expectException(QueryException::class);
        DB::table('customer_addresses')->insert(['id' => (string) Str::uuid(), ...$data]);
    }
}
