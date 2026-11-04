<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\PaymentStatus;
use Illuminate\Validation\Rule;

final class UpdatePaymentStatusRequest extends StrictRequest
{
    public function rules(): array
    {
        return ['payment_status' => ['required', Rule::enum(PaymentStatus::class)]];
    }
}
