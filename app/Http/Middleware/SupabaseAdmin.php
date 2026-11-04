<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Services\SupabaseIdentityVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SupabaseAdmin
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
        $id = $this->identity->verify($token);
        if (!AdminUser::query()->where('user_id', $id)->exists()) {
            throw new HttpException(403, 'Administrator access required.');
        }
        $request->attributes->set('admin_id', $id);
        return $next($request);
    }
}
