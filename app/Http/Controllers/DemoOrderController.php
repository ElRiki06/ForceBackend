<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Requests\ListOrdersRequest;
use App\Http\Requests\StoreDemoOrderRequest;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Http\Requests\UpdatePaymentStatusRequest;
use App\Http\Resources\DemoOrderResource;
use App\Models\DemoOrder;
use App\Services\DemoOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DemoOrderController extends Controller
{
    public function __construct(private readonly DemoOrderService $orders)
    {
    }

    public function store(StoreDemoOrderRequest $request): JsonResponse
    {
        $result = $this->orders->create($request->attributes->get('admin_id'), $request->validated());
        return response()->json(['data' => (new DemoOrderResource($result['order']))->resolve($request), 'meta' => ['is_demo' => true, 'replayed' => $result['replayed']]], $result['replayed'] ? 200 : 201);
    }

    public function index(ListOrdersRequest $request): JsonResponse
    {
        $input = $request->validated();
        $query = DemoOrder::query()->where('is_demo', true);
        foreach (['status', 'payment_status'] as $field) {
            if (isset($input[$field])) {
                $query->where($field, $input[$field]);
            }
        }
        if (isset($input['reference'])) {
            $query->where('reference', 'like', $input['reference'].'%');
        }
        $sort = $input['sort'] ?? '-created_at';
        $page = $query->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id')->paginate($input['per_page'] ?? 20);
        return response()->json(['data' => DemoOrderResource::collection($page->items())->resolve($request), 'meta' => ['is_demo' => true, 'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function show(Request $request, string $id): DemoOrderResource
    {
        return new DemoOrderResource(DemoOrder::query()->where('is_demo', true)->with('items')->findOrFail($id));
    }

    public function status(UpdateOrderStatusRequest $request, string $id): DemoOrderResource
    {
        return new DemoOrderResource($this->orders->transition($id, OrderStatus::from($request->validated('status'))));
    }

    public function paymentStatus(UpdatePaymentStatusRequest $request, string $id): DemoOrderResource
    {
        return new DemoOrderResource($this->orders->transition($id, PaymentStatus::from($request->validated('payment_status'))));
    }

    public function dashboard(): JsonResponse
    {
        $base = DemoOrder::query()->where('is_demo', true);
        return response()->json(['data' => ['is_demo' => true, 'requests' => (clone $base)->count(),
            'by_status' => (clone $base)->selectRaw('status, count(*) as count')->groupBy('status')->pluck('count', 'status')->map(static fn ($count): int => (int) $count),
            'by_payment_status' => (clone $base)->selectRaw('payment_status, count(*) as count')->groupBy('payment_status')->pluck('count', 'payment_status')->map(static fn ($count): int => (int) $count),
            'requested_subtotal' => (string) (clone $base)->sum('subtotal'), 'currency' => 'USD']]);
    }
}
