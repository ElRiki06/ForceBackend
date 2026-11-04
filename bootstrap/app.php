<?php

declare(strict_types=1);

use App\Http\Middleware\JsonBoundary;
use App\Http\Middleware\SupabaseAdmin;
use App\Http\Middleware\SupabaseCustomer;
use App\Http\Middleware\AuthenticatedThrottle;
use App\Exceptions\CustomerAccessException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['supabase.admin' => SupabaseAdmin::class, 'supabase.customer' => SupabaseCustomer::class,
            'authenticated.throttle' => AuthenticatedThrottle::class]);
        $middleware->api(prepend: [JsonBoundary::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);
        $exceptions->dontFlash(['*']);
        $exceptions->report(function (Throwable $exception): bool {
            // Never log SQL, bindings, authorization headers or request bodies.
            Log::error('API operation failed.', ['type' => get_class($exception)]);
            return false;
        });
        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($exception instanceof CustomerAccessException) {
                return response()->json(['error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage()]], $exception->getStatusCode(), ['Cache-Control' => 'no-store']);
            }
            if ($exception instanceof ValidationException) {
                return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Invalid input.', 'fields' => $exception->errors()]], 422);
            }
            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;
            if ($exception instanceof Illuminate\Database\Eloquent\ModelNotFoundException) {
                $status = 404;
            }
            $message = match ($status) {
                400 => 'Malformed request.', 401 => 'Invalid or missing session.', 403 => 'Administrator access required.',
                404 => 'Resource not found.', 409 => 'Operation conflicts with current state or idempotency key.',
                413 => 'Request body too large.', 415 => 'JSON content type required.', 429 => 'Too many requests.',
                503 => 'Service temporarily unavailable.', default => 'Unable to process request.',
            };
            $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];
            return response()->json(['error' => ['code' => 'http_'.$status, 'message' => $message, 'request_id' => (string) Str::uuid()]], $status, [...$headers, 'Cache-Control' => 'no-store']);
        });
    })->create();
