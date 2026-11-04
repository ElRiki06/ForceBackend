<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\CatalogProduct;
use App\Models\CatalogVariant;
use App\Models\CustomerAddress;
use App\Models\DemoOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DemoOrderService
{
    /** @return array{order: DemoOrder, replayed: bool} */
    public function create(string $adminId, array $data): array
    {
        return $this->createFor($adminId, $data);
    }

    /** @return array{order: DemoOrder, replayed: bool} */
    public function createCustomer(VerifiedCustomerIdentity $identity, array $data): array
    {
        if (isset($data['address_id'])) {
            $data['address_id'] = strtolower($data['address_id']);
        } else {
            $data['delivery']['notes'] ??= null;
        }
        foreach ($data['items'] as &$item) {
            $item['quantity'] = (int) $item['quantity'];
        }

        return $this->createFor($identity->id, $data, $identity);
    }

    /** @return array{order: DemoOrder, replayed: bool} */
    private function createFor(string $actorId, array $data, ?VerifiedCustomerIdentity $customer = null): array
    {
        $key = strtolower($data['idempotency_key']);
        unset($data['idempotency_key']);
        $pairs = [];
        foreach ($data['items'] as $item) {
            $pair = $item['product_id']."\0".$item['variant_id'];
            if (isset($pairs[$pair])) {
                throw ValidationException::withMessages(['items' => ['Duplicate product/variant pair.']]);
            }
            $pairs[$pair] = true;
        }
        usort($data['items'], fn (array $a, array $b): int => [$a['product_id'], $a['variant_id']] <=> [$b['product_id'], $b['variant_id']]);
        $canonical = $this->canonical($data);
        $hash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actorId, $key, $data, $hash, $customer): array {
            $table = $customer ? 'force_backend.customer_idempotency_keys' : 'force_backend.idempotency_keys';
            $actorColumn = $customer ? 'customer_id' : 'admin_id';
            // Cross-process lock; uniqueness below remains the durable final invariant.
            $lockKey = ($customer ? 'customer-order:' : '').$actorId.':'.$key;
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$lockKey]);
            $existing = DB::table($table)->where($actorColumn, $actorId)->where('key', $key)->first();
            if ($existing) {
                if (! hash_equals($existing->payload_hash, $hash)) {
                    throw new ConflictHttpException('Idempotency key already used with another request.');
                }
                $order = DemoOrder::query()->where('is_demo', true)->with('items');
                if ($customer) {
                    $order->where('customer_id', $actorId);
                }

                return ['order' => $order->findOrFail($existing->order_id), 'replayed' => true];
            }
            $ownership = [];
            if ($customer) {
                $profile = app(CustomerProfileService::class)->lock($actorId, requireComplete: true);
                $data['contact'] = ['name' => $profile->full_name, 'email' => $customer->email];
                $ownership = ['customer_id' => $actorId, 'customer_phone' => $profile->phone];
                if (isset($data['address_id'])) {
                    $address = CustomerAddress::query()->where('user_id', $actorId)->whereKey($data['address_id'])->lockForUpdate()->firstOrFail();
                    $data['delivery'] = ['department' => $address->department, 'municipality' => $address->municipality,
                        'address' => $address->address, 'notes' => $address->notes];
                }
            }
            $subtotal = '0.00';
            $rows = [];
            foreach ($data['items'] as $index => $item) {
                $product = CatalogProduct::query()->whereKey($item['product_id'])->where('is_active', true)->where('is_demo', true)->first();
                $variant = CatalogVariant::query()->where('product_id', $item['product_id'])->where('variant_id', $item['variant_id'])->where('is_active', true)->first();
                if (! $product || ! $variant) {
                    throw ValidationException::withMessages(["items.$index" => ['Unavailable product or variant.']]);
                }
                $lineTotal = bcmul($product->unit_price, (string) $item['quantity'], 2);
                $subtotal = bcadd($subtotal, $lineTotal, 2);
                if (bccomp($subtotal, '9999999999.99', 2) === 1) {
                    throw ValidationException::withMessages(['items' => ['Subtotal exceeds supported amount.']]);
                }
                $rows[] = ['id' => (string) Str::uuid(), 'product_id' => $product->product_id, 'product_name' => $product->product_name,
                    'variant_id' => $variant->variant_id, 'color' => $variant->color, 'shoe_size' => $variant->shoe_size,
                    'quantity' => (int) $item['quantity'], 'unit_price' => $product->unit_price];
            }
            $id = (string) Str::uuid();
            DB::table('demo_orders')->insert([
                ...$ownership,
                'id' => $id, 'reference' => 'FRC-'.strtoupper(str_replace('-', '', (string) Str::uuid())),
                'customer_name' => $data['contact']['name'], 'customer_email' => $data['contact']['email'],
                'department' => $data['delivery']['department'], 'municipality' => $data['delivery']['municipality'],
                'delivery_address' => $data['delivery']['address'], 'delivery_notes' => $data['delivery']['notes'] ?? null,
                'subtotal' => $subtotal, 'currency' => 'USD', 'status' => 'new', 'payment_status' => 'unverified', 'is_demo' => true,
            ]);
            foreach ($rows as $row) {
                // line_total is GENERATED ALWAYS in the existing PostgreSQL schema.
                DB::table('demo_order_items')->insert([...$row, 'order_id' => $id]);
            }
            DB::table($table)->insert([$actorColumn => $actorId, 'key' => $key, 'payload_hash' => $hash, 'order_id' => $id]);

            return ['order' => DemoOrder::query()->with('items')->findOrFail($id), 'replayed' => false];
        }, 3);
    }

    public function transition(string $id, OrderStatus|PaymentStatus $next): DemoOrder
    {
        return DB::transaction(function () use ($id, $next): DemoOrder {
            $order = DemoOrder::query()->where('is_demo', true)->lockForUpdate()->findOrFail($id);
            $field = $next instanceof OrderStatus ? 'status' : 'payment_status';
            if ($next === PaymentStatus::Verified && $order->status === OrderStatus::Cancelled && $order->customer_cancelled_at !== null) {
                throw new ConflictHttpException('A customer-cancelled request cannot be marked verified.');
            }
            if (! $order->$field->canTransitionTo($next)) {
                throw new ConflictHttpException('Transition not allowed.');
            }
            // Independent payment state; verified means a demo administrative mark, never a real charge.
            $order->$field = $next;
            $order->save();

            return $order->load('items');
        }, 3);
    }

    private function canonical(array $value): array
    {
        foreach ($value as $key => $entry) {
            if (is_array($entry)) {
                $value[$key] = $this->canonical($entry);
            }
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
