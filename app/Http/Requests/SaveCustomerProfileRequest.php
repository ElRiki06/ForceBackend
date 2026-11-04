<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Validation\Validator;

final class SaveCustomerProfileRequest extends CustomerRequest
{
    public function rules(): array
    {
        $patch = $this->isMethod('PATCH');
        return [
            'full_name' => [$patch ? 'sometimes' : 'required', 'required', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'],
        ];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator): void {
            if ($this->isMethod('PATCH') && $this->all() === []) {
                $validator->errors()->add('body', 'At least one editable field is required.');
            }
        }];
    }
}
