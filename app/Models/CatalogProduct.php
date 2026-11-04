<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class CatalogProduct extends Model
{
    protected $table = 'demo_catalog_products';
    protected $primaryKey = 'product_id';
    public $incrementing = false;
    protected $keyType = 'string';
    public $timestamps = false;
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:2', 'is_active' => 'boolean', 'is_demo' => 'boolean', 'updated_at' => 'immutable_datetime'];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(CatalogVariant::class, 'product_id', 'product_id');
    }
}
