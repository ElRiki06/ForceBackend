<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class JsonBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        if (strlen($request->getContent()) > 32768) {
            throw new HttpException(413, 'Request body too large.');
        }
        if ($request->isMethod('DELETE') && $request->getContent() !== '') {
            throw new HttpException(400, 'DELETE does not accept a request body.');
        }
        if (in_array($request->method(), ['POST', 'PATCH', 'PUT'], true)) {
            if (!$request->isJson()) {
                throw new HttpException(415, 'JSON content type required.');
            }
            try {
                $value = json_decode($request->getContent(), false, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new HttpException(400, 'Malformed JSON.');
            }
            if (!$value instanceof \stdClass) {
                throw new HttpException(400, 'JSON object required.');
            }
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
