<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\CustomerAccessException;
use App\Http\Requests\SaveCustomerAddressRequest;
use App\Http\Resources\CustomerAddressResource;
use App\Models\CustomerAddress;
use App\Models\CustomerProfile;
use App\Services\CustomerAddressService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final class CustomerAddressController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $id = $request->attributes->get('customer_id');
        if (!CustomerProfile::query()->whereKey($id)->exists()) {
            throw new CustomerAccessException(409, 'profile_required', 'Create your profile before saving addresses.');
        }
        return CustomerAddressResource::collection(CustomerAddress::query()->where('user_id', $id)->orderBy('created_at')->orderBy('id')->get());
    }

    public function store(SaveCustomerAddressRequest $request, CustomerAddressService $addresses): JsonResponse
    {
        $address = $addresses->save($request->attributes->get('customer_id'), $request->validated());
        return response()->json(['data' => (new CustomerAddressResource($address))->resolve($request)], 201);
    }

    public function update(SaveCustomerAddressRequest $request, string $id, CustomerAddressService $addresses): CustomerAddressResource
    {
        return new CustomerAddressResource($addresses->save($request->attributes->get('customer_id'), $request->validated(), $id));
    }

    public function destroy(Request $request, string $id, CustomerAddressService $addresses): Response
    {
        $addresses->delete($request->attributes->get('customer_id'), $id);
        return response()->noContent();
    }
}
