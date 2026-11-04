<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/** Keep user limits after identity; Laravel prioritizes the built-in IP throttle earlier. */
final class AuthenticatedThrottle
{
    public function __construct(private readonly ThrottleRequests $throttle)
    {
    }

    public function handle(Request $request, Closure $next, string $limiter): Response
    {
        return $this->throttle->handle($request, $next, $limiter);
    }
}
