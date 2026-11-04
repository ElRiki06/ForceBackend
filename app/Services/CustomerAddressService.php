<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CustomerAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CustomerAddressService
{
    public function __construct(private readonly CustomerProfileService $profiles)
    {
    }

    public function save(string $owner, array $data, ?string $id = null): CustomerAddress
    {
        return DB::transaction(function () use ($owner, $data, $id): CustomerAddress {
            $this->profiles->lock($owner);
            $query = CustomerAddress::query()->where('user_id', $owner);
            $address = $id ? (clone $query)->whereKey($id)->lockForUpdate()->firstOrFail() : null;
            if (!$id && (clone $query)->count() >= 20) {
                throw ValidationException::withMessages(['addresses' => ['A maximum of 20 saved addresses is allowed.']]);
            }
            if ($data['is_default'] ?? false) {
                (clone $query)->where('is_default', true)->when($id, fn ($q) => $q->where('id', '<>', $id))
                    ->update(['is_default' => false, 'updated_at' => now()]);
            }
            if (!$address) {
                $id = (string) Str::uuid();
                DB::table('customer_addresses')->insert([...$data, 'id' => $id, 'user_id' => $owner]);
            } else {
                foreach ($data as $field => $value) {
                    $address->$field = $value;
                }
                $address->save();
            }
            return CustomerAddress::query()->where('user_id', $owner)->findOrFail($id);
        }, 3);
    }

    public function delete(string $owner, string $id): void
    {
        DB::transaction(function () use ($owner, $id): void {
            $this->profiles->lock($owner);
            CustomerAddress::query()->where('user_id', $owner)->whereKey($id)->lockForUpdate()->firstOrFail()->delete();
        }, 3);
    }
}
