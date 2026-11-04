<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CustomerCancellationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CancellationPrivilegesTest extends TestCase
{
    public function test_incremental_permissions_are_column_scoped_and_reject_drift(): void
    {
        DB::beginTransaction();
        try {
            foreach (['least-privilege.sql', 'customer-least-privilege.sql', 'customer-cancellation-least-privilege.sql'] as $file) {
                DB::unprepared(preg_replace('/^BEGIN;|^COMMIT;/m', '', file_get_contents(base_path('database/sql/'.$file))));
            }
            foreach (['customer_cancellation_reason', 'customer_cancellation_note', 'customer_cancelled_at'] as $column) {
                $this->assertTrue(DB::selectOne("SELECT has_column_privilege('force_api','public.demo_orders',?,'UPDATE') AS allowed", [$column])->allowed);
                foreach (['anon', 'authenticated'] as $role) {
                    $this->assertFalse(DB::selectOne("SELECT has_column_privilege(?,'public.demo_orders',?,'SELECT,INSERT,UPDATE') AS allowed", [$role, $column])->allowed);
                }
            }
            foreach (['subtotal', 'customer_id', 'customer_phone'] as $column) {
                $this->assertFalse(DB::selectOne("SELECT has_column_privilege('force_api','public.demo_orders',?,'UPDATE') AS allowed", [$column])->allowed);
            }
            $this->assertFalse(DB::selectOne("SELECT has_table_privilege('force_api','public.demo_orders','UPDATE,DELETE') AS allowed")->allowed);
            $owner = (string) Str::uuid();
            $id = (string) Str::uuid();
            DB::table('auth.users')->insert(['id' => $owner]);
            DB::table('customer_profiles')->insert(['user_id' => $owner, 'full_name' => 'Privilege Fixture', 'phone' => '+50370000000']);
            DB::table('demo_orders')->insert(['id' => $id, 'reference' => 'DEMO-'.Str::uuid(), 'customer_id' => $owner, 'customer_phone' => '+50370000000', 'customer_name' => 'Fixture', 'customer_email' => 'fixture@example.test', 'department' => 'Test', 'municipality' => 'Test', 'delivery_address' => 'Fixture address', 'subtotal' => '1.00']);
            config(['force.customer_cancellation_enabled' => true]);
            DB::statement('SET LOCAL ROLE force_api');
            $cancelled = app(CustomerCancellationService::class)->cancel($owner, $id, ['reason' => 'no_longer_needed']);
            $this->assertSame('cancelled', $cancelled->status->value);
            $this->assertSame('1.00', $cancelled->subtotal);
            DB::statement('RESET ROLE');
            foreach ([
                'ALTER TABLE demo_orders DROP CONSTRAINT demo_orders_customer_cancellation_check',
                'ALTER TABLE demo_orders DROP CONSTRAINT demo_orders_customer_cancellation_check; ALTER TABLE demo_orders ADD CONSTRAINT demo_orders_customer_cancellation_check CHECK (true)',
                'ALTER TABLE demo_orders DROP CONSTRAINT demo_orders_customer_cancellation_check; ALTER TABLE demo_orders ALTER COLUMN customer_cancelled_at TYPE text',
                'GRANT UPDATE(subtotal) ON demo_orders TO PUBLIC',
                'GRANT pg_read_all_data TO force_api',
            ] as $poison) {
                try {
                    DB::transaction(function () use ($poison) {
                        DB::unprepared($poison);
                        DB::unprepared(preg_replace('/^BEGIN;|^COMMIT;/m', '', file_get_contents(base_path('database/sql/customer-cancellation-least-privilege.sql'))));
                    });
                    $this->fail('Schema or privilege drift accepted.');
                } catch (QueryException $exception) {
                    $this->assertMatchesRegularExpression('/Cancellation|force_api/', $exception->getPrevious()->getMessage());
                }
            }
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }
}
