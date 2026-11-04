<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CustomerAddress extends Model
{
    protected $table = 'customer_addresses';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(CustomerProfile::class, 'user_id', 'user_id');
    }
}
