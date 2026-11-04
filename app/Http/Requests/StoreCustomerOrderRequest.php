<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class StoreCustomerOrderRequest extends CustomerRequest
{
    public function rules(): array
    {
        $rules = [
            'idempotency_key' => ['required', 'uuid'],
            'address_id' => ['required_without:delivery', 'prohibits:delivery', 'uuid'],
            'delivery' => ['required_without:address_id', 'prohibits:address_id', 'array:department,municipality,address,notes'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'items.*' => ['required', 'array:product_id,variant_id,quantity'],
            'items.*.product_id' => ['required', 'string', 'max:120'],
            'items.*.variant_id' => ['required', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
        ];
        foreach (SaveCustomerAddressRequest::deliveryRules() as $field => $rule) {
            $rules['delivery.'.$field] = [
                'exclude_without:delivery', ...$rule,
            ];
        }
        return $rules;
    }
}
