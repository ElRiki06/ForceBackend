<?php

declare(strict_types=1);

namespace App\Http\Requests;

abstract class CustomerRequest extends StrictRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('customer_identity');
    }
}
