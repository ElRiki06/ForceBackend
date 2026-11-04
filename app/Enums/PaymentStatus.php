<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case Unverified = 'unverified';
    case Pending = 'pending';
    case Verified = 'verified';

    public function canTransitionTo(self $next): bool
    {
        return $this === $next || match ($this) {
            self::Unverified => $next === self::Pending,
            self::Pending => $next === self::Verified,
            self::Verified => false,
        };
    }
}
