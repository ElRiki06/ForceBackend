<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CustomerAccessException;
use App\Models\CustomerProfile;
use Illuminate\Support\Facades\DB;

final class CustomerProfileService
{
    public function save(string $id, array $data, bool $replace): CustomerProfile
    {
        return DB::transaction(function () use ($id, $data, $replace): CustomerProfile {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['customer-profile:'.$id]);
            $profile = CustomerProfile::query()->whereKey($id)->lockForUpdate()->first();
            if (!$profile && !$replace) {
                return CustomerProfile::query()->whereKey($id)->firstOrFail();
            }
            if (!$profile) {
                DB::table('customer_profiles')->insert(['user_id' => $id, 'full_name' => $data['full_name'], 'phone' => $data['phone'] ?? null]);
                return CustomerProfile::query()->findOrFail($id);
            }
            if ($replace) {
                $data['phone'] ??= null;
            }
            foreach ($data as $field => $value) {
                $profile->$field = $value;
            }
            if ($profile->isDirty()) {
                $profile->save();
            }
            return $profile;
        }, 3);
    }

    // Call only inside the transaction that consumes this lock.
    public function lock(string $id, bool $requireComplete = false): CustomerProfile
    {
        $profile = CustomerProfile::query()->whereKey($id)->lockForUpdate()->first();
        if (!$profile || ($requireComplete && !$profile->complete())) {
            throw new CustomerAccessException(409, 'profile_required', 'Complete your profile with a valid contact phone before checkout.');
        }
        return $profile;
    }
}
