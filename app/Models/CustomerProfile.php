<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class CustomerProfile extends Model
{
    protected $table = 'customer_profiles';
    protected $primaryKey = 'user_id';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = ['*'];

    public function complete(): bool
    {
        return mb_strlen(trim($this->full_name)) >= 2 && is_string($this->phone)
            && preg_match('/^\+[1-9][0-9]{7,14}$/D', $this->phone) === 1;
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class, 'user_id', 'user_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(DemoOrder::class, 'customer_id', 'user_id');
    }
}
