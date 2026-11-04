<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CustomerApiTest extends TestCase
{
    private const A = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const B = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const ADMIN = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        foreach ([self::A, self::B, self::ADMIN] as $id) {
            DB::table('auth.users')->insert(['id' => $id]);
        }
        DB::table('admin_users')->insert(['user_id' => self::ADMIN]);
        DB::table('demo_catalog_products')->insert(['product_id' => 'customer-test', 'product_name' => 'Original name', 'category_slug' => 'test', 'unit_price' => '32.10']);
        DB::table('demo_catalog_variants')->insert([
            ['product_id' => 'customer-test', 'variant_id' => 'active', 'color' => 'Gold', 'shoe_size' => '7', 'is_active' => true],
            ['product_id' => 'customer-test', 'variant_id' => 'inactive', 'color' => 'Black', 'shoe_size' => '8', 'is_active' => false],
        ]);
        $this->customerAuth();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function customerAuth(string $id = self::A, array $identity = [], array $claims = [], int $status = 200): self
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['https://supabase.invalid/auth/v1/user' => Http::response([
            'id' => $id, 'email' => 'verified@example.com', 'email_confirmed_at' => '2026-01-01T00:00:00Z',
            'is_anonymous' => false, ...$identity,
        ], $status)]);
        $encode = fn (array $data): string => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        return $this->withToken($encode(['alg' => 'RS256']).'.'.$encode([
            'sub' => $id, 'iss' => 'https://supabase.invalid/auth/v1', 'aud' => 'authenticated', 'exp' => time() + 300, ...$claims,
        ]).'.mock-signature');
    }

    private function profile(string $id = self::A, ?string $phone = '+50370000000'): void
    {
        $this->customerAuth($id)->putJson('/api/v1/customer/me', ['full_name' => 'Customer Example', 'phone' => $phone])->assertOk();
    }

    private function delivery(): array
    {
        return ['department' => 'San Salvador', 'municipality' => 'San Salvador Centro', 'address' => 'Fictitious address 123', 'notes' => null];
    }

    private function payload(): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'delivery' => $this->delivery(),
            'items' => [['product_id' => 'customer-test', 'variant_id' => 'active', 'quantity' => 3]]];
    }

    public function test_missing_session_never_reaches_auth_or_database_writes(): void
    {
        $this->flushHeaders();
        $this->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->postJson('/api/v1/customer/orders', $this->payload())->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_identity_rejects_invalid_expired_anonymous_unconfirmed_and_disabled_accounts(): void
    {
        $this->customerAuth(status: 401)->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->customerAuth(claims: ['exp' => time() - 1])->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->customerAuth(identity: ['is_anonymous' => true])->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->customerAuth(identity: ['is_anonymous' => null])->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->customerAuth(identity: ['email_confirmed_at' => null])->getJson('/api/v1/customer/me')->assertForbidden()->assertJsonPath('error.code', 'email_not_verified');
        $this->customerAuth(identity: ['email_confirmed_at' => 'not-a-date'])->getJson('/api/v1/customer/me')->assertForbidden();
        $this->customerAuth(identity: ['banned_until' => '2099-01-01T00:00:00Z'])->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->customerAuth(identity: ['deleted_at' => '2026-01-01T00:00:00Z'])->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->customerAuth(status: 403)->getJson('/api/v1/customer/me')->assertUnauthorized();
        $this->customerAuth(status: 500)->getJson('/api/v1/customer/me')->assertStatus(503);
    }

    public function test_email_confirmation_profile_completion_and_checkout_recovery(): void
    {
        $p = $this->payload();
        $this->customerAuth(identity: ['email_confirmed_at' => null, 'user_metadata' => ['email_verified' => true, 'role' => 'admin']])
            ->putJson('/api/v1/customer/me', ['full_name' => 'Example'])->assertForbidden();
        $this->assertSame(0, DB::table('customer_profiles')->count());
        $this->assertSame(0, DB::table('demo_orders')->count());
        $this->customerAuth()->getJson('/api/v1/customer/me')->assertOk()->assertJsonPath('data.profile', null)->assertJsonPath('data.profile_complete', false);
        $this->postJson('/api/v1/customer/orders', $p)->assertConflict()->assertJsonPath('error.code', 'profile_required');
        $this->putJson('/api/v1/customer/me', ['full_name' => 'x'])->assertUnprocessable();
        $this->profile(phone: null);
        $this->getJson('/api/v1/customer/me')->assertJsonPath('data.profile_complete', false);
        $this->postJson('/api/v1/customer/orders', $p)->assertConflict();
        $this->patchJson('/api/v1/customer/me', ['phone' => '+50370000000'])->assertOk()->assertJsonPath('data.profile_complete', true);
        $id = $this->postJson('/api/v1/customer/orders', $p)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/customer/orders', $p)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('meta.replayed', true);
        $this->assertSame(1, DB::table('customer_profiles')->count());
        $this->assertSame(1, DB::table('demo_orders')->count());
        $this->assertSame(1, DB::table('admin_users')->count());
    }

    public function test_profile_idempotence_owner_and_whitelist(): void
    {
        $this->profile();
        $this->profile();
        $this->assertSame(1, DB::table('customer_profiles')->count());
        foreach (['user_id', 'admin_id', 'email', 'password', 'role'] as $field) {
            $this->patchJson('/api/v1/customer/me', [$field => self::B])->assertUnprocessable();
        }
        $this->patchJson('/api/v1/customer/me', ['phone' => '7000-0000'])->assertUnprocessable();
        $this->patchJson('/api/v1/customer/me', ['phone' => '+012345678'])->assertUnprocessable();
        $this->patchJson('/api/v1/customer/me', [], options: JSON_FORCE_OBJECT)->assertUnprocessable();
        $this->customerAuth(self::B)->patchJson('/api/v1/customer/me', ['full_name' => 'Another'])->assertNotFound();
        $this->assertSame('Customer Example', DB::table('customer_profiles')->where('user_id', self::A)->value('full_name'));
    }

    public function test_phone_can_be_cleared_but_new_checkout_then_requires_completion(): void
    {
        $this->profile();
        $this->patchJson('/api/v1/customer/me', ['phone' => null])->assertOk()->assertJsonPath('data.profile.phone', null)->assertJsonPath('data.profile_complete', false);
        $this->postJson('/api/v1/customer/orders', $this->payload())->assertConflict();
    }

    public function test_addresses_crud_defaults_and_ownership(): void
    {
        $this->profile();
        $a = $this->postJson('/api/v1/customer/addresses', [...$this->delivery(), 'label' => 'Home', 'is_default' => true])->assertCreated()->json('data.id');
        $b = $this->postJson('/api/v1/customer/addresses', [...$this->delivery(), 'is_default' => true])->assertCreated()->json('data.id');
        $this->getJson('/api/v1/customer/addresses')->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(1, DB::table('customer_addresses')->where('is_default', true)->count());
        $this->assertFalse(DB::table('customer_addresses')->where('id', $a)->value('is_default'));
        $this->patchJson('/api/v1/customer/addresses/'.$a, ['label' => 'Work', 'is_default' => true])->assertOk();
        $this->profile(self::B);
        $this->getJson('/api/v1/customer/addresses')->assertJsonCount(0, 'data');
        $this->patchJson('/api/v1/customer/addresses/'.$a, ['address' => 'Intrusion'])->assertNotFound();
        $this->delete('/api/v1/customer/addresses/'.$a)->assertNotFound();
        $this->customerAuth()->delete('/api/v1/customer/addresses/'.$a)->assertNoContent();
        $this->delete('/api/v1/customer/addresses/'.$b)->assertNoContent();
        $this->assertSame(0, DB::table('customer_addresses')->count());
    }

    public function test_address_input_validation_and_profile_requirement(): void
    {
        $this->postJson('/api/v1/customer/addresses', $this->delivery())->assertConflict();
        $this->profile();
        foreach ([['user_id' => self::B], ['address' => 'x'], ['is_default' => 'yes'], ['label' => str_repeat('a', 61)]] as $changes) {
            $this->postJson('/api/v1/customer/addresses', [...$this->delivery(), ...$changes])->assertUnprocessable();
        }
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/customer/addresses', $this->delivery())->assertCreated();
        }
        $this->postJson('/api/v1/customer/addresses', $this->delivery())->assertUnprocessable();
    }

    public function test_order_exact_snapshot_owner_history_and_studio_compatibility(): void
    {
        $this->profile();
        $p = $this->payload();
        $r = $this->postJson('/api/v1/customer/orders', $p)->assertCreated()->assertJsonPath('data.subtotal', '96.30')->assertJsonPath('data.contact.phone', '+50370000000')->assertJsonPath('data.items.0.line_total', '96.30');
        $id = $r->json('data.id');
        $this->assertSame(self::A, DB::table('demo_orders')->where('id', $id)->value('customer_id'));
        $this->assertSame('verified@example.com', DB::table('demo_orders')->where('id', $id)->value('customer_email'));
        $this->getJson('/api/v1/customer/orders?per_page=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/customer/orders/'.$id)->assertOk();
        $this->profile(self::B);
        $this->getJson('/api/v1/customer/orders')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/customer/orders/'.$id)->assertNotFound();
        $this->patchJson('/api/v1/customer/orders/'.$id.'/status', ['status' => 'cancelled'])->assertNotFound();
        $this->getJson('/api/v1/admin/orders')->assertForbidden();
        $this->postJson('/api/v1/demo-orders', $p)->assertForbidden();
        $this->customerAuth(self::ADMIN)->getJson('/api/v1/admin/orders')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('data.requests', 1)->assertJsonPath('data.requested_subtotal', '96.30');
        $this->getJson('/api/v1/admin/orders/'.$id)->assertOk()->assertJsonPath('data.contact.phone', '+50370000000');
        $this->patchJson('/api/v1/admin/orders/'.$id.'/status', ['status' => 'contacted'])->assertOk();
        $this->patchJson('/api/v1/admin/orders/'.$id.'/payment-status', ['payment_status' => 'pending'])->assertOk();
    }

    public function test_replay_survives_mutable_profile_deleted_address_and_catalog(): void
    {
        $this->profile();
        $address = $this->postJson('/api/v1/customer/addresses', $this->delivery())->json('data.id');
        $p = $this->payload();
        unset($p['delivery']);
        $p['address_id'] = $address;
        $id = $this->postJson('/api/v1/customer/orders', $p)->assertCreated()->json('data.id');
        $this->patchJson('/api/v1/customer/me', ['full_name' => 'Changed name', 'phone' => '+50371111111'])->assertOk();
        $this->patchJson('/api/v1/customer/addresses/'.$address, ['address' => 'Changed address'])->assertOk();
        $this->delete('/api/v1/customer/addresses/'.$address)->assertNoContent();
        DB::table('demo_catalog_products')->where('product_id', 'customer-test')->update(['unit_price' => '999.99', 'is_active' => false]);
        $this->customerAuth(identity: ['email' => 'changed@example.com'])->postJson('/api/v1/customer/orders', $p)->assertOk()
            ->assertJsonPath('data.id', $id)->assertJsonPath('data.subtotal', '96.30')
            ->assertJsonPath('data.contact.name', 'Customer Example')->assertJsonPath('data.contact.phone', '+50370000000')
            ->assertJsonPath('data.contact.email', 'verified@example.com')->assertJsonPath('data.delivery.address', 'Fictitious address 123');
        $p['items'][0]['quantity'] = 4;
        $this->postJson('/api/v1/customer/orders', $p)->assertConflict();
        $this->assertSame(1, DB::table('demo_orders')->count());
        $this->assertSame(0, DB::table('customer_addresses')->count());
    }

    public function test_bad_products_quantities_prices_and_owner_are_rejected(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->withoutMiddleware(\App\Http\Middleware\AuthenticatedThrottle::class);
        $this->profile();
        foreach ([['product_id', 'missing'], ['variant_id', 'inactive'], ['quantity', 0], ['quantity', 100], ['quantity', 1.5], ['unit_price', 0]] as [$field, $value]) {
            $p = $this->payload();
            $p['items'][0][$field] = $value;
            $this->postJson('/api/v1/customer/orders', $p)->assertUnprocessable();
        }
        foreach (['customer_id', 'user_id', 'admin_id', 'subtotal', 'contact', 'phone', 'status'] as $field) {
            $this->postJson('/api/v1/customer/orders', [...$this->payload(), $field => self::B])->assertUnprocessable();
        }
        $p = $this->payload();
        $p['items'][] = $p['items'][0];
        $this->postJson('/api/v1/customer/orders', $p)->assertUnprocessable();
        $this->assertSame(0, DB::table('demo_orders')->count());
    }

    public function test_address_selection_must_be_exclusive_and_owned(): void
    {
        $this->profile(self::B);
        $address = $this->postJson('/api/v1/customer/addresses', $this->delivery())->json('data.id');
        $this->profile();
        $p = $this->payload();
        $this->postJson('/api/v1/customer/orders', [...$p, 'address_id' => $address])->assertUnprocessable();
        unset($p['delivery']);
        $this->postJson('/api/v1/customer/orders', $p)->assertUnprocessable();
        $this->postJson('/api/v1/customer/orders', [...$p, 'address_id' => $address])->assertNotFound();
        $this->assertSame(0, DB::table('demo_orders')->count());
    }

    public function test_failure_at_idempotency_insert_rolls_back_order_and_items(): void
    {
        $this->profile();
        DB::unprepared("CREATE FUNCTION pg_temp.reject_customer_key() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'test failure'; END $$");
        DB::unprepared('CREATE TRIGGER test_customer_failure BEFORE INSERT ON force_backend.customer_idempotency_keys FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_customer_key()');
        $this->postJson('/api/v1/customer/orders', $this->payload())->assertStatus(500)->assertDontSee('test failure');
        foreach (['demo_orders', 'demo_order_items', 'force_backend.customer_idempotency_keys'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    public function test_same_key_is_independent_for_different_customers(): void
    {
        $p = $this->payload();
        $this->profile();
        $a = $this->postJson('/api/v1/customer/orders', $p)->assertCreated()->json('data.id');
        $this->profile(self::B);
        $b = $this->postJson('/api/v1/customer/orders', $p)->assertCreated()->json('data.id');
        $this->assertNotSame($a, $b);
        $this->assertSame(2, DB::table('force_backend.customer_idempotency_keys')->count());
        $this->assertSame(0, DB::table('force_backend.idempotency_keys')->count());
    }

    public function test_json_put_delete_cors_and_rate_limits(): void
    {
        $this->call('PUT', '/api/v1/customer/me', server: ['CONTENT_TYPE' => 'application/json'], content: '{bad')->assertStatus(400);
        $this->call('PUT', '/api/v1/customer/me', server: ['CONTENT_TYPE' => 'text/plain'], content: '{}')->assertStatus(415);
        $this->putJson('/api/v1/customer/me', ['full_name' => str_repeat('a', 32769)])->assertStatus(413);
        $this->options('/api/v1/customer/me', [], ['Origin' => 'http://localhost:3000', 'Access-Control-Request-Method' => 'PUT'])->assertSuccessful()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');
        $this->options('/api/v1/customer/addresses/'.Str::uuid(), [], ['Origin' => 'https://evil.test', 'Access-Control-Request-Method' => 'DELETE'])->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->profile();
        for ($i = 0; $i < 11; $i++) {
            $r = $this->postJson('/api/v1/customer/orders', [], options: JSON_FORCE_OBJECT);
        }
        $r->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_checkout_ip_limit_applies_across_different_authenticated_users(): void
    {
        for ($i = 0; $i < 21; $i++) {
            $r = $this->customerAuth((string) Str::uuid())->postJson('/api/v1/customer/orders', [], options: JSON_FORCE_OBJECT);
            if ($i < 20) {
                $this->assertSame(422, $r->status(), 'Attempt '.($i + 1).': '.$r->content());
            }
        }
        $r->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_admin_creation_limits_are_scoped_after_verified_admin_identity(): void
    {
        DB::table('admin_users')->insert(['user_id' => self::A]);
        for ($i = 0; $i < 10; $i++) {
            $this->customerAuth(self::ADMIN)->postJson('/api/v1/demo-orders', [], options: JSON_FORCE_OBJECT)->assertUnprocessable();
        }
        $this->customerAuth(self::ADMIN)->postJson('/api/v1/demo-orders', [], options: JSON_FORCE_OBJECT)->assertStatus(429);
        $this->customerAuth(self::A)->postJson('/api/v1/demo-orders', [], options: JSON_FORCE_OBJECT)->assertUnprocessable();
    }
}
