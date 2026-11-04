# FORCÉ backend architecture and security decisions

## Scope / compatibility

Stage 10A explicitly authorizes a backend despite prototype-only prohibitions in the root architecture/AGENTS documents. Changes stay in backend/. Next.js, its contracts, cart, animations, catalog and checkout are untouched. Laravel 13 installed directly in the previously empty backend directory. No Blade routes, frontend build, auth scaffolding, passwords or public order creation. PHP 8.5 tested; PostgreSQL 18 isolated tests; Supabase's real schema inspected read-only.

## Request flow

JSON boundary (size/type/parser) → persistent pre-auth IP limiter → Supabase HTTPS /auth/v1/user validation → issuer/subject/expiry/audience checks → admin_users lookup → per-admin limiter → strict FormRequest → service transaction → Eloquent/API Resource. Controllers map HTTP requests/results only. No repository wrapper around Eloquent where it adds no value. Unknown inputs cannot mass-assign models. All monetary operands come from PostgreSQL and BCMath computes exact 2-place decimal strings.

## Existing schema

See docs/schema-baseline.json, captured from pg_catalog, and tests/schema.sql for the isolated replica. Products PK product_id:text; variants PK(product_id,variant_id) and unique(product_id,color,shoe_size); admins PK user_id:uuid FK auth.users(id); orders/items PK id:uuid; items.order_id FK demo_orders with cascade. unit_price/subtotal/line_total numeric(12,2); line_total GENERATED ALWAYS stored; created_at/updated_at timestamptz. No timestamps invented for variants/items. Existing checks enforce USD, DEMO, quantity1–99 and status enumerations.

Models explicitly map keys/timestamps/casts. Composite variants are read-only and always queried by both identifiers; no fictitious numeric id and no misleading single-key belongsTo from order items. Product/variant information is copied into immutable order item snapshots. No catalog writes or stock reservation.

## Atomicity / concurrency

DB::transaction wraps header, all item snapshots, and private idempotency record. PostgreSQL pg_advisory_xact_lock on administrator+key serializes contenders; PK(admin_id,key) adds a durable uniqueness invariant. Fingerprint is SHA256 of recursively key-sorted validated content, with lines sorted by pair. Replay returns the original persisted order; changed payload gives409. Distinct admins have independent keys. Hash collisions on advisory lock can only serialize unrelated requests, not mix them. No raw contact JSON stored in idempotency. Keys have no expiry in 10A, avoiding delayed duplicate orders.

Read-only catalog reads use SELECT, no FOR SHARE because PostgreSQL requires UPDATE privileges even for shared row locks. This does not remove idempotency locks. Prices/active flags are validated when read; stage10A does not promise reservation against catalog changes. Status updates use SELECT FOR UPDATE + transition validation so concurrent updates cannot bypass the state machine.

## Trust boundaries

Supabase Auth is the sole identity authority; local decoding is supplementary only after successful provider validation. No JWT secrets/service keys. An upstream outage fails closed503; invalid sessions401; missing membership403. One Auth request per protected HTTP request, no stale admin/token caching. No user_metadata roles. Direct PDO has no auth.uid context: dedicated SQL policies authorize the trusted server role; HTTP middleware authorizes individuals. Server role credentials are therefore sensitive and never sent to clients.

CORS is an explicit origin list and not authentication. Routes remain bearer-only/admin-only. No cookies/session auth or public signup. Rate counters default to PostgreSQL shared private tables, and production fails if array/file cache or weak TLS/debug is configured. Health is rate-limited but exposes no version, SQL or secrets. Generic errors and sanitized exception-type logs. PII exists only in authorized DEMO records/responses; no bodies/tokens/SQL in application logs. No third-party telemetry introduced.

## Manual changes / no production mutation

A forward-only incremental Laravel migration creates only new private runtime tables. The separate SQL grant/policy script is idempotent and reviewable; it is not run on Supabase by the agent. No remote schema reset, public table recreation, seed, write or migration. No remote credentials configured locally. Production owner/migration account and runtime force_api account must remain distinct. Existing permissive/custom policies must be reviewed in deployment as projects evolve; this implementation does not assume remote grants were applied merely because scripts exist.

## Verification boundaries

Feature tests use real isolated PostgreSQL and fake the HTTPS identity provider. They cover allowed/denied auth, exact calculations, malicious inputs, rollback, repeated keys, listing and states. A two-process integration test covers simultaneous identical requests; a separate test applies reviewed permission SQL only inside local test transaction and creates an order under SET LOCAL ROLE force_api. No real Supabase user session or remote PDO round trip is claimed. Production TLS, dedicated password, Auth token, domain/CORS and migration deployment remain manual checks.
