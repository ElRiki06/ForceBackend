<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CancelCustomerOrderRequest;
use App\Http\Requests\ListCustomerOrdersRequest;
use App\Http\Requests\StoreCustomerOrderRequest;
use App\Http\Resources\DemoOrderResource;
use App\Models\DemoOrder;
use App\Services\CustomerCancellationService;
use App\Services\DemoOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CustomerOrderController extends Controller
{
    public function cancel(CancelCustomerOrderRequest $request, string $id, CustomerCancellationService $cancellation): DemoOrderResource
    {
        return new DemoOrderResource($cancellation->cancel($request->attributes->get('customer_id'), $id, $request->validated()));
    }

    public function store(StoreCustomerOrderRequest $request, DemoOrderService $orders): JsonResponse
    {
        $result = $orders->createCustomer($request->attributes->get('customer_identity'), $request->validated());

        return response()->json(['data' => (new DemoOrderResource($result['order']))->resolve($request),
            'meta' => ['is_demo' => true, 'replayed' => $result['replayed']]], $result['replayed'] ? 200 : 201);
    }

    public function index(ListCustomerOrdersRequest $request): JsonResponse
    {
        $page = DemoOrder::query()->where('customer_id', $request->attributes->get('customer_id'))->where('is_demo', true)
            ->orderByDesc('created_at')->orderBy('id')->paginate($request->validated('per_page', 20));

        return response()->json(['data' => DemoOrderResource::collection($page->items())->resolve($request),
            'meta' => ['is_demo' => true, 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function show(Request $request, string $id): DemoOrderResource
    {
        return new DemoOrderResource(DemoOrder::query()->where('customer_id', $request->attributes->get('customer_id'))
            ->where('is_demo', true)->with('items')->findOrFail($id));
    }
}
