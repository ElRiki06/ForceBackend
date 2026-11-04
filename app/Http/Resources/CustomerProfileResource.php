<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CustomerProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['full_name' => $this->full_name, 'phone' => $this->phone,
            'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString()];
    }
}
