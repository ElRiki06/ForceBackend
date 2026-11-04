<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DemoOrderItem extends Model
{
    protected $table = 'demo_order_items';
    public $incrementing = false;
    protected $keyType = 'string';
    public $timestamps = false;
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_price' => 'decimal:2', 'line_total' => 'decimal:2'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(DemoOrder::class, 'order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogProduct::class, 'product_id', 'product_id');
    }

    public function catalogVariant(): ?CatalogVariant
    {
        return CatalogVariant::query()->where('product_id', $this->product_id)->where('variant_id', $this->variant_id)->first();
    }
}
