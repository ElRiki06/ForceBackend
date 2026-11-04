<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CatalogVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ApiTest extends TestCase
{
    private const ADMIN = '11111111-1111-4111-8111-111111111111';
    private const OTHER = '22222222-2222-4222-8222-222222222222';
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('force_backend_test', DB::connection()->getDatabaseName());
        DB::beginTransaction();
        DB::table('auth.users')->insert(['id' => self::ADMIN]);
        DB::table('admin_users')->insert(['user_id' => self::ADMIN]);
        DB::table('demo_catalog_products')->insert(['product_id' => 'martina','product_name' => 'Martina','category_slug' => 'sandalias-planas','unit_price' => '32.10']);
        DB::table('demo_catalog_variants')->insert([
            ['product_id' => 'martina','variant_id' => 'gold-7','color' => 'Dorado','shoe_size' => '7','is_active' => true],
            ['product_id' => 'martina','variant_id' => 'black-8','color' => 'Negro','shoe_size' => '8','is_active' => false],
        ]);
        Http::preventStrayRequests();
        $this->fakeHttp(['*/auth/v1/user' => Http::response(['id' => self::ADMIN,'is_anonymous' => false])]);
    }
    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }
    private function auth(string $id = self::ADMIN, array $extra = []): self
    {
        $encode = fn (array $p): string => rtrim(strtr(base64_encode(json_encode($p)), '+/', '-_'), '=');
        $claims = [...['sub' => $id,'iss' => config('force.supabase_url').'/auth/v1','aud' => 'authenticated','exp' => time() + 300],...$extra];
        return $this->withToken($encode(['alg' => 'RS256']).'.'.$encode($claims).'.test-signature');
    }
    private function fakeHttp(array $responses): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake($responses);
    }
    private function payload(): array
    {
        return ['idempotency_key' => (string)Str::uuid(),'contact' => ['name' => 'Example User','email' => 'test@example.com'],
            'delivery' => ['department' => 'San Salvador','municipality' => 'San Salvador Centro','address' => 'Example address 123'],
            'items' => [['product_id' => 'martina','variant_id' => 'gold-7','quantity' => 3]]];
    }
    public function test_health_and_missing_session(): void
    {
        $this->getJson('/api/v1/health')->assertOk();
        $this->getJson('/api/v1/admin/me')->assertUnauthorized();
        Http::assertNothingSent();
    }
    public function test_invalid_expired_and_wrong_issuer_sessions(): void
    {
        $this->fakeHttp(['*/auth/v1/user' => Http::response([], 401)]);
        $this->auth()->getJson('/api/v1/admin/me')->assertUnauthorized();
        $this->fakeHttp(['*/auth/v1/user' => Http::response(['id' => self::ADMIN])]);
        foreach ([['exp' => time() - 1],['iss' => 'https://attacker.test/auth/v1'],['aud' => 'service_role']] as $claims) {
            $this->auth(extra:$claims)->getJson('/api/v1/admin/me')->assertUnauthorized();
        }
    }
    public function test_authenticated_non_admin_is_forbidden(): void
    {
        $this->fakeHttp(['*/auth/v1/user' => Http::response(['id' => self::OTHER])]);
        $id = (string) Str::uuid();
        foreach (['me', 'dashboard', 'orders', 'orders/'.$id] as $path) {
            $this->auth(self::OTHER)->getJson('/api/v1/admin/'.$path)->assertForbidden();
        }
        $this->auth(self::OTHER)->patchJson('/api/v1/admin/orders/'.$id.'/status', ['status' => 'contacted'])->assertForbidden();
        $this->auth(self::OTHER)->patchJson('/api/v1/admin/orders/'.$id.'/payment-status', ['payment_status' => 'pending'])->assertForbidden();
        $this->auth(self::OTHER)->postJson('/api/v1/demo-orders', $this->payload())->assertForbidden();
    }
    public function test_removed_administrator_is_rejected_on_the_next_request(): void
    {
        $this->auth()->getJson('/api/v1/admin/me')->assertOk();
        DB::table('admin_users')->where('user_id', self::ADMIN)->delete();
        $this->auth()->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $this->auth()->postJson('/api/v1/demo-orders', $this->payload())->assertForbidden();
        $this->assertSame(0, DB::table('demo_orders')->count());
    }
    public function test_future_not_before_mismatched_subject_and_anonymous_identity_are_rejected(): void
    {
        foreach ([['nbf' => time() + 300], ['sub' => self::OTHER], ['exp' => (string) (time() + 300)]] as $claims) {
            $this->auth(extra: $claims)->getJson('/api/v1/admin/me')->assertUnauthorized();
        }
        $this->fakeHttp(['*/auth/v1/user' => Http::response(['id' => self::ADMIN, 'is_anonymous' => true])]);
        $this->auth()->getJson('/api/v1/admin/me')->assertUnauthorized();
    }
    public function test_admin_identity_and_upstream_failure(): void
    {
        $this->auth()->getJson('/api/v1/admin/me')->assertOk()->assertJsonPath('data.user_id', self::ADMIN);
        $this->fakeHttp(['*/auth/v1/user' => Http::response([], 500)]);
        $this->auth()->getJson('/api/v1/admin/me')->assertStatus(503)->assertDontSee('SQL');
    }
    public function test_exact_calculation_snapshot_and_idempotency(): void
    {
        $p = $this->payload();
        $r = $this->auth()->postJson('/api/v1/demo-orders', $p)->assertCreated()->assertJsonPath('data.subtotal', '96.30')->assertJsonPath('data.items.0.line_total', '96.30');
        $id = $r->json('data.id');
        $this->auth()->postJson('/api/v1/demo-orders', $p)->assertOk()->assertJsonPath('meta.replayed', true)->assertJsonPath('data.id', $id);
        $p['items'][0]['quantity'] = 4;
        $this->auth()->postJson('/api/v1/demo-orders', $p)->assertConflict();
        $this->assertSame(1, DB::table('demo_orders')->count());
        $this->auth()->getJson('/api/v1/admin/orders/'.$id)->assertOk()->assertJsonPath('data.items.0.color', 'Dorado');
    }
    public function test_invalid_products_variants_and_quantities(): void
    {
        foreach ([['product_id','missing'],['variant_id','missing'],['variant_id','black-8'],['quantity',0],['quantity',100],['quantity',1.5]] as [$k,$v]) {
            $p = $this->payload();
            $p['items'][0][$k] = $v;
            $this->auth()->postJson('/api/v1/demo-orders', $p)->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('demo_orders')->count());
    }
    public function test_tampered_prices_unknown_fields_and_duplicate_lines(): void
    {
        foreach (['unit_price','subtotal','status'] as $k) {
            $p = $this->payload();
            $p[$k] = 1;
            $this->auth()->postJson('/api/v1/demo-orders', $p)->assertUnprocessable();
        }
        $p = $this->payload();
        $p['items'][0]['unit_price'] = 0;
        $this->auth()->postJson('/api/v1/demo-orders', $p)->assertUnprocessable();
        unset($p['items'][0]['unit_price']);
        $p['items'][] = $p['items'][0];
        $this->auth()->postJson('/api/v1/demo-orders', $p)->assertUnprocessable();
    }
    public function test_failed_transaction_leaves_no_partial_rows(): void
    {
        DB::unprepared("CREATE FUNCTION pg_temp.reject_item() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'simulated failure'; END $$");
        DB::unprepared('CREATE TRIGGER test_failure BEFORE INSERT ON demo_order_items FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_item()');
        $this->auth()->postJson('/api/v1/demo-orders', $this->payload())->assertStatus(500)->assertDontSee('simulated failure');
        foreach (['demo_orders','demo_order_items','force_backend.idempotency_keys'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }
    public function test_status_payment_transitions_and_field_restrictions(): void
    {
        $id = $this->auth()->postJson('/api/v1/demo-orders', $this->payload())->json('data.id');
        $this->auth()->patchJson("/api/v1/admin/orders/$id/status", ['status' => 'delivered'])->assertConflict();
        foreach (['contacted','confirmed','shipped','delivered'] as $status) {
            $this->auth()->patchJson("/api/v1/admin/orders/$id/status", compact('status'))->assertOk()->assertJsonPath('data.status', $status);
        }
        $this->auth()->patchJson("/api/v1/admin/orders/$id/status", ['status' => 'new'])->assertConflict();
        $this->auth()->patchJson("/api/v1/admin/orders/$id/payment-status", ['payment_status' => 'verified'])->assertConflict();
        foreach (['pending','verified'] as $payment_status) {
            $this->auth()->patchJson("/api/v1/admin/orders/$id/payment-status", compact('payment_status'))->assertOk();
        }
        $this->auth()->patchJson("/api/v1/admin/orders/$id/status", ['status' => 'new','subtotal' => 0])->assertUnprocessable();
    }
    public function test_filters_pagination_dashboard_and_missing_id(): void
    {
        $this->auth()->postJson('/api/v1/demo-orders', $this->payload())->assertCreated();
        $this->auth()->getJson('/api/v1/admin/orders?status=new&per_page=1&sort=-subtotal')->assertOk()->assertJsonPath('meta.total', 1);
        $this->auth()->getJson('/api/v1/admin/orders?status=cancelled')->assertOk()->assertJsonPath('meta.total', 0);
        $this->auth()->getJson('/api/v1/admin/orders?sort=customer_email')->assertUnprocessable();
        $this->auth()->getJson('/api/v1/admin/orders?reference=DEMO-%27')->assertUnprocessable();
        $this->auth()->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('data.requests', 1);
        $this->auth()->getJson('/api/v1/admin/orders/'.Str::uuid())->assertNotFound();
    }
    public function test_dashboard_counts_are_json_integers(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $id = $this->auth()->postJson('/api/v1/demo-orders', $this->payload())->assertCreated()->json('data.id');
            if ($i === 3) {
                $this->auth()->patchJson("/api/v1/admin/orders/$id/status", ['status' => 'contacted'])->assertOk();
            }
        }

        $data = $this->auth()->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');
        $this->assertSame(4, $data['requests']);
        $this->assertSame(3, $data['by_status']['new']);
        $this->assertSame(1, $data['by_status']['contacted']);
        $this->assertSame(4, $data['by_payment_status']['unverified']);
        $this->assertSame(4, $data['by_status']['new'] + $data['by_status']['contacted']);
    }

    public function test_json_cors_and_rate_limit(): void
    {
        $this->auth()->call('POST', '/api/v1/demo-orders', server:['CONTENT_TYPE' => 'application/json'], content:'{oops')->assertStatus(400);
        $this->options('/api/v1/admin/me', [], ['Origin' => 'https://attacker.test','Access-Control-Request-Method' => 'GET'])->assertHeaderMissing('Access-Control-Allow-Origin');
        for ($i = 0;$i < 31;$i++) {
            $response = $this->getJson('/api/v1/admin/me');
        }
        $response->assertStatus(429);
    }
    public function test_readonly_composite_model(): void
    {
        $this->expectException(\LogicException::class);
        CatalogVariant::query()->first()->save();
    }
}
