<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Services\DemoOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class CustomerCancellationTest extends TestCase
{
    private string $owner;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        config(['force.customer_cancellation_enabled' => true]);
        DB::beginTransaction();
        $this->owner = (string) Str::uuid();
        $this->id = (string) Str::uuid();
        DB::table('auth.users')->insert(['id' => $this->owner]);
        DB::table('customer_profiles')->insert(['user_id' => $this->owner, 'full_name' => 'Fixture Customer', 'phone' => '+50370000000']);
        DB::table('demo_orders')->insert([
            'id' => $this->id, 'reference' => 'DEMO-'.Str::uuid(), 'customer_id' => $this->owner,
            'customer_name' => 'Fixture Customer', 'customer_email' => 'fixture@example.test', 'customer_phone' => '+50370000000',
            'department' => 'San Salvador', 'municipality' => 'San Salvador Centro',
            'delivery_address' => 'Fixture address', 'subtotal' => '12.34',
        ]);
        Http::fake(['https://supabase.invalid/auth/v1/user' => Http::response([
            'id' => $this->owner, 'email' => 'fixture@example.test', 'email_confirmed_at' => '2026-01-01T00:00:00Z', 'is_anonymous' => false,
        ])]);
        $encode = fn (array $value): string => rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');
        $this->withToken($encode(['alg' => 'RS256']).'.'.$encode(['sub' => $this->owner, 'iss' => 'https://supabase.invalid/auth/v1', 'aud' => 'authenticated', 'exp' => time() + 300]).'.fixture');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public static function states(): array
    {
        $cases = [];
        foreach (['new', 'contacted', 'confirmed', 'shipped', 'delivered', 'cancelled'] as $state) {
            foreach (['unverified', 'pending', 'verified'] as $payment) {
                $cases[] = [$state, $payment, in_array($state, ['new', 'contacted', 'confirmed'], true) && $payment !== 'verified'];
            }
        }

        return $cases;
    }

    #[DataProvider('states')]
    public function test_authoritative_state_matrix(string $state, string $payment, bool $allowed): void
    {
        DB::table('demo_orders')->where('id', $this->id)->update(['status' => $state, 'payment_status' => $payment]);
        $response = $this->patchJson('/api/v1/customer/orders/'.$this->id.'/cancel', ['reason' => 'no_longer_needed']);
        $response->assertStatus($allowed ? 200 : 409);
        $this->assertSame($allowed ? 'cancelled' : $state, DB::table('demo_orders')->where('id', $this->id)->value('status'));
        $this->assertSame($payment, DB::table('demo_orders')->where('id', $this->id)->value('payment_status'));
    }

    public function test_replay_preserves_original_reason_time_and_money(): void
    {
        $body = ['reason' => 'other', 'comment' => 'A fixture explanation'];
        $url = '/api/v1/customer/orders/'.$this->id.'/cancel';
        $first = $this->patchJson($url, $body)->assertOk()->assertJsonPath('data.cancellation.can_cancel', false)->json();
        $second = $this->patchJson($url, $body)->assertOk()->json();
        $this->assertSame($first, $second);
        $this->assertSame('12.34', $second['data']['subtotal']);
        $this->patchJson($url, ['reason' => 'change_selection'])->assertConflict();
        $this->assertSame(1, DB::table('demo_orders')->count());
        try {
            app(DemoOrderService::class)->transition($this->id, PaymentStatus::Pending);
            app(DemoOrderService::class)->transition($this->id, PaymentStatus::Verified);
            $this->fail('Verification must be blocked');
        } catch (ConflictHttpException) {
            $this->assertTrue(true);
        }
    }

    public function test_ownership_auth_feature_flag_and_input_whitelist(): void
    {
        $url = '/api/v1/customer/orders/'.$this->id.'/cancel';
        foreach ([[], ['reason' => 'unknown'], ['reason' => 'other', 'comment' => '   '], ['reason' => 'other', 'comment' => str_repeat('a', 501)], ['reason' => 'no_longer_needed', 'status' => 'cancelled'], ['reason' => 'no_longer_needed', 'customer_id' => $this->owner]] as $body) {
            $this->patchJson($url, $body)->assertStatus($body === [] ? 400 : 422);
        }
        $other = (string) Str::uuid();
        DB::table('auth.users')->insert(['id' => $other]);
        DB::table('customer_profiles')->insert(['user_id' => $other, 'full_name' => 'Other Customer']);
        DB::table('demo_orders')->where('id', $this->id)->update(['customer_id' => $other]);
        $this->patchJson($url, ['reason' => 'no_longer_needed'])->assertNotFound();
        $this->patchJson('/api/v1/customer/orders/'.Str::uuid().'/cancel', ['reason' => 'no_longer_needed'])->assertNotFound();
        $this->flushHeaders();
        $this->patchJson($url, ['reason' => 'no_longer_needed'])->assertUnauthorized();
    }

    public function test_disabled_flag_hides_capability_and_does_not_write(): void
    {
        config(['force.customer_cancellation_enabled' => false]);
        $this->getJson('/api/v1/customer/orders/'.$this->id)->assertOk()->assertJsonMissingPath('data.cancellation');
        $this->patchJson('/api/v1/customer/orders/'.$this->id.'/cancel', ['reason' => 'no_longer_needed'])->assertStatus(503);
        $this->assertSame('new', DB::table('demo_orders')->where('id', $this->id)->value('status'));
    }

    public function test_cancel_preserves_items_idempotency_and_commercial_snapshot(): void
    {
        DB::table('demo_catalog_products')->insert(['product_id' => 'cancel-fixture', 'product_name' => 'Fixture', 'category_slug' => 'test', 'unit_price' => '12.34']);
        DB::table('demo_catalog_variants')->insert(['product_id' => 'cancel-fixture', 'variant_id' => 'v', 'color' => 'Gold', 'shoe_size' => '7']);
        DB::table('demo_order_items')->insert(['id' => (string) Str::uuid(), 'order_id' => $this->id, 'product_id' => 'cancel-fixture', 'variant_id' => 'v', 'product_name' => 'Fixture', 'color' => 'Gold', 'shoe_size' => '7', 'quantity' => 1, 'unit_price' => '12.34']);
        DB::table('force_backend.customer_idempotency_keys')->insert(['customer_id' => $this->owner, 'key' => (string) Str::uuid(), 'order_id' => $this->id, 'payload_hash' => str_repeat('a', 64)]);
        $before = (array) DB::table('demo_orders')->where('id', $this->id)->first();
        $items = DB::table('demo_order_items')->get()->toJson();
        $keys = DB::table('force_backend.customer_idempotency_keys')->get()->toJson();
        $this->patchJson('/api/v1/customer/orders/'.$this->id.'/cancel', ['reason' => 'change_delivery'])->assertOk();
        $after = (array) DB::table('demo_orders')->where('id', $this->id)->first();
        foreach (['status', 'updated_at', 'customer_cancellation_reason', 'customer_cancellation_note', 'customer_cancelled_at'] as $field) {
            unset($before[$field],$after[$field]);
        }
        $this->assertSame($before, $after);
        $this->assertSame($items, DB::table('demo_order_items')->get()->toJson());
        $this->assertSame($keys, DB::table('force_backend.customer_idempotency_keys')->get()->toJson());
    }

    public function test_rate_limit_remains_effective_without_writes(): void
    {
        for ($i = 0; $i < 31; $i++) {
            $response = $this->patchJson('/api/v1/customer/orders/'.$this->id.'/cancel', ['reason' => 'invalid']);
        }
        $response->assertStatus(429);
        $this->assertSame('new', DB::table('demo_orders')->where('id', $this->id)->value('status'));
    }
}
