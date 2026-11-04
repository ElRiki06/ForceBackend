<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SaveCustomerProfileRequest;
use App\Http\Resources\CustomerProfileResource;
use App\Models\CustomerProfile;
use App\Services\CustomerProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CustomerProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->response($request, CustomerProfile::query()->find($request->attributes->get('customer_id')));
    }

    public function save(SaveCustomerProfileRequest $request, CustomerProfileService $profiles): JsonResponse
    {
        $profile = $profiles->save($request->attributes->get('customer_id'), $request->validated(), $request->isMethod('PUT'));
        return $this->response($request, $profile);
    }

    private function response(Request $request, ?CustomerProfile $profile): JsonResponse
    {
        $identity = $request->attributes->get('customer_identity');
        return response()->json(['data' => ['user_id' => $identity->id, 'email' => $identity->email,
            'email_verified' => true, 'profile_complete' => $profile?->complete() ?? false,
            'profile' => $profile ? (new CustomerProfileResource($profile))->resolve($request) : null]]);
    }
}
