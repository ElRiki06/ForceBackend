<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->environment('production') && (config('app.debug') || config('cache.default') !== 'database' || config('database.connections.pgsql.sslmode') !== 'verify-full')) {
            throw new LogicException('Production requires debug off, shared database cache and verified TLS.');
        }
        RateLimiter::for('health', fn (Request $r) => Limit::perMinute(60)->by('health:'.$r->ip()));
        RateLimiter::for('identity', fn (Request $r) => Limit::perMinute(30)->by('identity:'.$r->ip()));
        RateLimiter::for('admin', fn (Request $r) => Limit::perMinute(120)->by('admin:'.$r->attributes->get('admin_id')));
        RateLimiter::for('create-order', fn (Request $r) => Limit::perMinute(10)->by('create:'.$r->attributes->get('admin_id')));
        RateLimiter::for('customer', fn (Request $r) => Limit::perMinute(120)->by('customer:'.$r->attributes->get('customer_id')));
        RateLimiter::for('customer-create-order', fn (Request $r) => [
            Limit::perMinute(10)->by('customer-create:user:'.$r->attributes->get('customer_id')),
            Limit::perMinute(20)->by('customer-create:ip:'.$r->ip()),
        ]);
    }
}
