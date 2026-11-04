<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\CustomerCancellationReason;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class CancelCustomerOrderRequest extends CustomerRequest
{
    public function rules(): array
    {
        return ['reason' => ['required', Rule::enum(CustomerCancellationReason::class)],
            'comment' => ['required_if:reason,other', 'nullable', 'string', 'max:500']];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['reason', 'comment']) as $field) {
                $validator->errors()->add($field, 'Este dato no puede modificarse al cancelar.');
            }
        }];
    }
}
