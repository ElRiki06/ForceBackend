<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Validation\Validator;

final class SaveCustomerAddressRequest extends CustomerRequest
{
    public static function deliveryRules(): array
    {
        return [
            'department' => ['required', 'string', 'min:2', 'max:100'],
            'municipality' => ['required', 'string', 'min:2', 'max:100'],
            'address' => ['required', 'string', 'min:3', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function rules(): array
    {
        $rules = [
            ...self::deliveryRules(), 'label' => ['nullable', 'string', 'min:1', 'max:60'],
            'is_default' => ['sometimes', 'boolean'],
        ];
        if ($this->isMethod('PATCH')) {
            foreach ($rules as &$rule) {
                array_unshift($rule, 'sometimes');
            }
        }
        return $rules;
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
