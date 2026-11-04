<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class StoreDemoOrderRequest extends StrictRequest
{
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid'],
            'contact' => ['required', 'array:name,email'],
            'contact.name' => ['required', 'string', 'min:2', 'max:120'],
            'contact.email' => ['required', 'email:rfc', 'max:254', 'regex:/^[^@]+@example\.(com|org|net)$/i'],
            'delivery' => ['required', 'array:department,municipality,address,notes'],
            'delivery.department' => ['required', 'string', 'min:2', 'max:100'],
            'delivery.municipality' => ['required', 'string', 'min:2', 'max:100'],
            'delivery.address' => ['required', 'string', 'min:3', 'max:500'],
            'delivery.notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'items.*' => ['required', 'array:product_id,variant_id,quantity'],
            'items.*.product_id' => ['required', 'string', 'max:120'],
            'items.*.variant_id' => ['required', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
        ];
    }
}
