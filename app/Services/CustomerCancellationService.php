<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\DemoOrder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class CustomerCancellationService
{
    public static function eligible(DemoOrder $order): bool
    {
        return $order->customer_id !== null && $order->is_demo
            && in_array($order->status, [OrderStatus::New, OrderStatus::Contacted, OrderStatus::Confirmed], true)
            && in_array($order->payment_status, [PaymentStatus::Unverified, PaymentStatus::Pending], true);
    }

    public function cancel(string $owner, string $id, array $input): DemoOrder
    {
        if (! config('force.customer_cancellation_enabled')) {
            throw new ServiceUnavailableHttpException(null, 'Customer cancellation is not enabled.');
        }

        return DB::transaction(function () use ($owner, $id, $input): DemoOrder {
            $order = DemoOrder::query()->where('customer_id', $owner)->where('is_demo', true)->whereKey($id)->lockForUpdate()->firstOrFail();
            $comment = isset($input['comment']) ? trim($input['comment']) : null;
            $comment = $comment === '' ? null : $comment;
            if ($order->status === OrderStatus::Cancelled && $order->customer_cancelled_at !== null) {
                if ($order->customer_cancellation_reason !== $input['reason'] || $order->customer_cancellation_note !== $comment) {
                    throw new ConflictHttpException('Cancellation already recorded with another reason.');
                }

                return $order->load('items');
            }
            if (! self::eligible($order)) {
                throw new ConflictHttpException('Order cannot be cancelled in its current state.');
            }
            // PostgreSQL owns the timestamp, including timezone and precision.
            // Re-read it so creation and replay serialize the identical instant.
            DB::table('demo_orders')->where('id', $id)->update([
                'status' => OrderStatus::Cancelled->value, 'customer_cancellation_reason' => $input['reason'],
                'customer_cancellation_note' => $comment, 'customer_cancelled_at' => DB::raw('CURRENT_TIMESTAMP'),
                'updated_at' => DB::raw('CURRENT_TIMESTAMP'),
            ]);

            return $order->refresh()->load('items');
        }, 3);
    }
}
