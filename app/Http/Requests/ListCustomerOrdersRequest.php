<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class ListCustomerOrdersRequest extends CustomerRequest
{
    public function rules(): array
    {
        return ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }
}
