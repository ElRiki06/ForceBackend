<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DemoOrder extends Model
{
    protected $table = 'demo_orders';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['subtotal' => 'decimal:2', 'is_demo' => 'boolean', 'status' => OrderStatus::class, 'payment_status' => PaymentStatus::class, 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime', 'customer_cancelled_at' => 'immutable_datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(DemoOrderItem::class, 'order_id');
    }
}
