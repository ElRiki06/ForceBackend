#!/bin/sh
set -eu

fail() { echo "FORCE runtime: $1" >&2; exit 1; }

# Fail closed; configuration is injected by Render, never copied from .env.
[ "${APP_ENV:-}" = production ] || fail 'APP_ENV must be production.'
[ "${APP_DEBUG:-}" = false ] || fail 'APP_DEBUG must be false.'
[ -n "${APP_KEY:-}" ] || fail 'APP_KEY must be persistent and configured.'
case "${APP_URL:-}" in https://*) ;; *) fail 'APP_URL must use HTTPS.' ;; esac
[ "${CACHE_STORE:-}" = database ] || fail 'Database cache is required.'
[ "${DB_CONNECTION:-}" = pgsql ] || fail 'PostgreSQL is required.'
[ "${DB_SSLMODE:-}" = verify-full ] || fail 'Verified TLS is required.'
[ -r "${DB_SSLROOTCERT:-}" ] || fail 'A readable PostgreSQL CA certificate is required.'
[ -z "${DB_URL:-}${DATABASE_URL:-}" ] || fail 'Use discrete DB variables; URL overrides are forbidden.'
[ "${DB_DATABASE:-}" = postgres ] || fail 'Use the existing Supabase database.'
[ "${DB_PORT:-}" = 5432 ] || fail 'Use direct or Session pooler on port 5432.'
case "${DB_HOST:-}:${DB_USERNAME:-}" in
    db.nnhfynhgyikaimconqwr.supabase.co:force_api) ;;
    *.pooler.supabase.com:force_api.nnhfynhgyikaimconqwr) ;;
    *) fail 'Use the reviewed project host and restricted force_api role.' ;;
esac
[ -n "${DB_PASSWORD:-}" ] || fail 'DB_PASSWORD is required.'
[ -n "${SUPABASE_PUBLISHABLE_KEY:-}" ] || fail 'Supabase publishable key is required.'
[ "${SUPABASE_URL:-}" = https://nnhfynhgyikaimconqwr.supabase.co ] || fail 'Use the existing Supabase Auth project.'
[ -n "${CORS_ALLOWED_ORIGINS:-}" ] || fail 'Configure exact frontend origins.'
case "$CORS_ALLOWED_ORIGINS" in *\**|*localhost*|*127.0.0.1*) fail 'Production CORS must use exact public origins.' ;; esac
php <<'PHP' || fail 'Production CORS must contain exact HTTPS origins without paths or credentials.'
<?php
foreach (explode(',', getenv('CORS_ALLOWED_ORIGINS')) as $origin) {
    $url = parse_url($origin);
    if (!filter_var($origin, FILTER_VALIDATE_URL) || !is_array($url)
        || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
        || isset($url['user']) || isset($url['pass'])
        || isset($url['path']) || isset($url['query']) || isset($url['fragment'])
        || preg_match('/\s/', $origin)) {
        exit(1);
    }
    $host = trim($url['host'], '[]');
    if (filter_var($host, FILTER_VALIDATE_IP)
        && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        exit(1);
    }
}
PHP
PORT=${PORT:-10000}
case "$PORT" in ''|*[!0-9]*) fail 'PORT must be numeric.' ;; esac
[ "$PORT" -ge 1024 ] && [ "$PORT" -le 65535 ] || fail 'PORT must be an unprivileged TCP port.'
export PORT

# No remote migrations, database probes, cache clearing or APP_KEY generation.
php artisan config:cache
php artisan route:cache
exec "$@"
