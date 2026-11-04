<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\CustomerCancellationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class DemoOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'reference' => $this->reference, 'is_demo' => true,
            'contact' => ['name' => $this->customer_name, 'email' => $this->customer_email,
                ...($this->customer_phone !== null ? ['phone' => $this->customer_phone] : [])],
            'delivery' => ['department' => $this->department, 'municipality' => $this->municipality, 'address' => $this->delivery_address, 'notes' => $this->delivery_notes],
            'currency' => $this->currency, 'subtotal' => $this->subtotal, 'shipping' => ['status' => 'pending_confirmation', 'amount' => null],
            'status' => $this->status->value, 'payment_status' => $this->payment_status->value,
            'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString(),
            ...((config('force.customer_cancellation_enabled') || $this->customer_cancelled_at !== null) ? ['cancellation' => [
                'can_cancel' => (bool) config('force.customer_cancellation_enabled') && CustomerCancellationService::eligible($this->resource),
                'reason' => $this->customer_cancellation_reason, 'comment' => $this->customer_cancellation_note,
                'cancelled_at' => $this->customer_cancelled_at?->toISOString(),
            ]] : []),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                'id' => $item->id, 'product_id' => $item->product_id, 'product_name' => $item->product_name,
                'variant_id' => $item->variant_id, 'color' => $item->color, 'shoe_size' => $item->shoe_size,
                'quantity' => $item->quantity, 'unit_price' => $item->unit_price, 'line_total' => $item->line_total,
            ])),
        ];
    }
}
