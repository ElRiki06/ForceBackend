-- F11-06: order-state writes must pass through Laravel's transition rules.
-- One atomic block. No row writes, policy replacement, role changes or CASCADE.
DO $hardening$
BEGIN
    PERFORM set_config('lock_timeout', '5s', true);
    PERFORM set_config('statement_timeout', '30s', true);
    IF current_user IN ('authenticated', 'anon', 'force_api') THEN
        RAISE EXCEPTION 'Use the reviewed owner connection for permission hardening';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_class WHERE oid = 'public.demo_orders'::regclass AND relrowsecurity) THEN
        RAISE EXCEPTION 'Expected existing order table with RLS enabled';
    END IF;
    IF has_table_privilege('authenticated', 'public.demo_orders', 'UPDATE')
        OR has_any_column_privilege('anon', 'public.demo_orders', 'UPDATE')
        OR EXISTS (
            SELECT 1 FROM pg_attribute
            WHERE attrelid = 'public.demo_orders'::regclass AND attnum > 0 AND NOT attisdropped
                AND attname NOT IN ('status', 'payment_status')
                AND has_column_privilege('authenticated', attrelid, attnum, 'UPDATE')
        ) THEN
        RAISE EXCEPTION 'Unexpected effective browser grants; review before changing permissions';
    END IF;
    IF NOT has_table_privilege('force_api', 'public.demo_orders', 'SELECT')
        OR NOT has_column_privilege('force_api', 'public.demo_orders', 'status', 'UPDATE')
        OR NOT has_column_privilege('force_api', 'public.demo_orders', 'payment_status', 'UPDATE')
        OR NOT has_column_privilege('force_api', 'public.demo_orders', 'updated_at', 'UPDATE') THEN
        RAISE EXCEPTION 'Expected Laravel runtime grants must exist before hardening';
    END IF;

    REVOKE UPDATE (status, payment_status) ON TABLE public.demo_orders FROM authenticated RESTRICT;

    IF has_any_column_privilege('authenticated', 'public.demo_orders', 'UPDATE')
        OR NOT has_column_privilege('force_api', 'public.demo_orders', 'status', 'UPDATE')
        OR NOT has_column_privilege('force_api', 'public.demo_orders', 'payment_status', 'UPDATE')
        OR NOT has_column_privilege('force_api', 'public.demo_orders', 'updated_at', 'UPDATE') THEN
        RAISE EXCEPTION 'Permission postcondition failed; roll back the complete block';
    END IF;
END
$hardening$;
