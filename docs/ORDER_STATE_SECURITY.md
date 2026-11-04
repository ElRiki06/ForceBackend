# Order-state writes: Laravel only

The browser's Supabase `authenticated` role must not update `public.demo_orders` directly, including when an admin RLS policy matches. Order and payment transitions go through Laravel, which checks the authenticated administrator and the permitted transition sequence.

`database/sql/restrict-direct-order-state-updates.sql` removes only the reviewed column grants for `status` and `payment_status` from `authenticated`. It refuses unexpected table-level/inherited grants or missing runtime privileges. The single atomic block preserves existing reads, RLS, policies and `force_api` writes; it changes no order rows and is safe to reapply. Do not restore direct browser writes or introduce a permissive policy as a workaround.

The SQL was applied to the existing Supabase project as the named migration `restrict_direct_order_state_updates`. This is separate from Laravel's migration journal. Do not run a general migration or the initial least-privilege preparation again to reproduce this targeted change. No migrations run at container startup.

`DirectOrderStatePrivilegesTest` uses disposable PostgreSQL to verify removal of the grants, actual PostgreSQL planning denial under `authenticated`, preserved `force_api` writes, unchanged reads/RLS and repeat application. Application tests continue to verify the allowed and rejected Laravel transitions. Remote verification uses effective-privilege catalog checks; it does not create or update commercial orders.

QA files and their configuration are intentionally local-only and excluded from Git at the owner's request; they are not included in a fresh clone or the runtime image.

Rollback is an exceptional owner decision: restoring the previous two column grants reopens the bypass. Do not automatically restore them on a frontend/backend rollback. Reassess consumers and obtain explicit authorization before changing them.
