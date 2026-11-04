<?php

declare(strict_types=1);

use App\Http\Controllers\CustomerAddressController;
use App\Http\Controllers\CustomerOrderController;
use App\Http\Controllers\CustomerProfileController;
use App\Http\Controllers\DemoOrderController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('health', fn () => response()->json(['data' => ['status' => 'ok', 'service' => 'FORCE API', 'is_demo' => true]]))->middleware('throttle:health');
    Route::prefix('customer')->middleware(['throttle:identity', 'supabase.customer', 'authenticated.throttle:customer'])->group(function (): void {
        Route::get('me', [CustomerProfileController::class, 'show']);
        Route::put('me', [CustomerProfileController::class, 'save']);
        Route::patch('me', [CustomerProfileController::class, 'save']);
        Route::get('addresses', [CustomerAddressController::class, 'index']);
        Route::post('addresses', [CustomerAddressController::class, 'store']);
        Route::patch('addresses/{id}', [CustomerAddressController::class, 'update'])->whereUuid('id');
        Route::delete('addresses/{id}', [CustomerAddressController::class, 'destroy'])->whereUuid('id');
        Route::get('orders', [CustomerOrderController::class, 'index']);
        Route::get('orders/{id}', [CustomerOrderController::class, 'show'])->whereUuid('id');
        Route::patch('orders/{id}/cancel', [CustomerOrderController::class, 'cancel'])->whereUuid('id');
        Route::post('orders', [CustomerOrderController::class, 'store'])->middleware('authenticated.throttle:customer-create-order');
    });
    Route::middleware(['throttle:identity', 'supabase.admin', 'authenticated.throttle:admin'])->group(function (): void {
        Route::post('demo-orders', [DemoOrderController::class, 'store'])->middleware('authenticated.throttle:create-order');
        Route::prefix('admin')->group(function (): void {
            Route::get('me', fn (Request $request) => response()->json(['data' => ['user_id' => $request->attributes->get('admin_id'), 'is_admin' => true, 'is_demo' => true]]));
            Route::get('dashboard', [DemoOrderController::class, 'dashboard']);
            Route::get('orders', [DemoOrderController::class, 'index']);
            Route::get('orders/{id}', [DemoOrderController::class, 'show'])->whereUuid('id');
            Route::patch('orders/{id}/status', [DemoOrderController::class, 'status'])->whereUuid('id');
            Route::patch('orders/{id}/payment-status', [DemoOrderController::class, 'paymentStatus'])->whereUuid('id');
        });
    });
});
