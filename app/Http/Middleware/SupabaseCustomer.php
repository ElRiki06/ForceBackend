<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SupabaseIdentityVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SupabaseCustomer
{
    public function __construct(private readonly SupabaseIdentityVerifier $identity)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        if (!$token || strlen($token) > 8192) {
            throw new HttpException(401, 'Bearer session required.');
        }
        $identity = $this->identity->verifiedCustomer($token);
        $request->attributes->set('customer_identity', $identity);
        $request->attributes->set('customer_id', $identity->id);
        return $next($request);
    }
}
