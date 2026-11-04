<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Read-only: Eloquent does not support the composite (product_id, variant_id) primary key. */
final class CatalogVariant extends Model
{
    protected $table = 'demo_catalog_variants';
    public $timestamps = false;
    public $incrementing = false;
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogProduct::class, 'product_id', 'product_id');
    }

    public function save(array $options = []): bool
    {
        throw new LogicException('Catalog variants are read-only in stage 10A.');
    }

    public function delete(): ?bool
    {
        throw new LogicException('Catalog variants are read-only in stage 10A.');
    }
}
