<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use Illuminate\Validation\Rule;

final class ListOrdersRequest extends StrictRequest
{
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'payment_status' => ['sometimes', Rule::enum(PaymentStatus::class)],
            'reference' => ['sometimes', 'string', 'max:40', 'regex:/^(FRC|DEMO)-[A-Z0-9-]*$/'],
            'sort' => ['sometimes', Rule::in(['created_at', '-created_at', 'subtotal', '-subtotal'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
