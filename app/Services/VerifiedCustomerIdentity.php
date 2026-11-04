<?php

declare(strict_types=1);

namespace App\Services;

final readonly class VerifiedCustomerIdentity
{
    public function __construct(public string $id, public string $email)
    {
    }
}
