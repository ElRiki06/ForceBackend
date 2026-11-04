-- MANUAL ONLY: run after the one-file Laravel runtime migration, with its owner account.
-- A failed guard rolls back this entire transaction. No passwords or LOGIN here.
BEGIN;
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';
SELECT pg_advisory_xact_lock(707246831091001);
DO $$
DECLARE runtime_oid oid;
BEGIN
    IF current_user='force_api' THEN
        RAISE EXCEPTION 'force_api cannot provision itself';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='force_api') THEN
        CREATE ROLE force_api NOLOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
    END IF;
    SELECT oid INTO runtime_oid FROM pg_roles WHERE rolname='force_api';
    IF EXISTS (SELECT 1 FROM pg_roles WHERE oid=runtime_oid
        AND (rolcanlogin OR rolinherit OR rolsuper OR rolbypassrls OR rolcreaterole OR rolcreatedb OR rolreplication OR rolconfig IS NOT NULL))
        OR EXISTS (SELECT 1 FROM pg_db_role_setting WHERE setrole=runtime_oid) THEN
        RAISE EXCEPTION 'force_api must be NOLOGIN NOINHERIT, unprivileged and without unreviewed role settings';
    END IF;
    -- Reject every outgoing membership, even INHERIT FALSE / SET TRUE on PostgreSQL 16+.
    -- With no direct membership there can be no inherited or SET ROLE chain.
    IF EXISTS (SELECT 1 FROM pg_auth_members WHERE member=runtime_oid) THEN
        RAISE EXCEPTION 'force_api must not be a member of another role';
    END IF;
    -- PostgreSQL may grant ADMIN to a CREATEROLE creator. Only provisioning admins are allowed.
    IF EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid=m.member
        WHERE m.roleid=runtime_oid AND r.rolname NOT IN (current_user,'postgres')) THEN
        RAISE EXCEPTION 'force_api has an untrusted member; review pg_auth_members';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_shdepend WHERE refclassid='pg_authid'::regclass
        AND refobjid=runtime_oid AND deptype='o') THEN
        RAISE EXCEPTION 'force_api must not own database objects';
    END IF;
    IF to_regclass('force_backend.idempotency_keys') IS NULL
        OR to_regclass('force_backend.cache') IS NULL OR to_regclass('force_backend.cache_locks') IS NULL THEN
        RAISE EXCEPTION 'force_api preparation requires the validated runtime migration first';
    END IF;
END $$;

GRANT USAGE ON SCHEMA public, force_backend TO force_api;
GRANT SELECT ON public.admin_users, public.demo_catalog_products, public.demo_catalog_variants, public.demo_orders, public.demo_order_items TO force_api;
GRANT INSERT (id,reference,customer_name,customer_email,department,municipality,delivery_address,delivery_notes,currency,subtotal,status,payment_status,is_demo) ON public.demo_orders TO force_api;
GRANT UPDATE (status,payment_status,updated_at) ON public.demo_orders TO force_api;
GRANT INSERT (id,order_id,product_id,product_name,variant_id,color,shoe_size,quantity,unit_price) ON public.demo_order_items TO force_api;
GRANT SELECT, INSERT ON force_backend.idempotency_keys TO force_api;
GRANT SELECT, INSERT, UPDATE, DELETE ON force_backend.cache, force_backend.cache_locks TO force_api;
REVOKE INSERT ON public.demo_orders, public.demo_order_items FROM anon, authenticated;

-- Replace only policies owned by this preparation, preserving the existing admin policies.
DO $$ DECLARE t text; BEGIN
    FOREACH t IN ARRAY ARRAY['admin_users','demo_catalog_products','demo_catalog_variants','demo_orders','demo_order_items'] LOOP
        EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY',t);
        EXECUTE format('DROP POLICY IF EXISTS force_api_read ON public.%I',t);
        EXECUTE format('CREATE POLICY force_api_read ON public.%I FOR SELECT TO force_api USING (true)',t);
    END LOOP;
END $$;
DROP POLICY IF EXISTS force_api_insert ON public.demo_orders;
CREATE POLICY force_api_insert ON public.demo_orders FOR INSERT TO force_api WITH CHECK (is_demo);
DROP POLICY IF EXISTS force_api_insert ON public.demo_order_items;
CREATE POLICY force_api_insert ON public.demo_order_items FOR INSERT TO force_api WITH CHECK
    (EXISTS (SELECT 1 FROM public.demo_orders o WHERE o.id=order_id AND o.is_demo));
DROP POLICY IF EXISTS force_api_update ON public.demo_orders;
CREATE POLICY force_api_update ON public.demo_orders FOR UPDATE TO force_api USING (is_demo) WITH CHECK (is_demo);
DROP POLICY IF EXISTS force_api_runtime ON force_backend.idempotency_keys;
DROP POLICY IF EXISTS force_api_read ON force_backend.idempotency_keys;
DROP POLICY IF EXISTS force_api_insert ON force_backend.idempotency_keys;
CREATE POLICY force_api_read ON force_backend.idempotency_keys FOR SELECT TO force_api USING (true);
CREATE POLICY force_api_insert ON force_backend.idempotency_keys FOR INSERT TO force_api WITH CHECK (true);
DO $$ DECLARE t text; BEGIN
    FOREACH t IN ARRAY ARRAY['cache','cache_locks'] LOOP
        EXECUTE format('DROP POLICY IF EXISTS force_api_runtime ON force_backend.%I',t);
        EXECUTE format('CREATE POLICY force_api_runtime ON force_backend.%I TO force_api USING (true) WITH CHECK (true)',t);
    END LOOP;
END $$;

-- Check effective permissions, including PUBLIC and existing column-level grants.
-- Never silently remove unknown permissions from an existing role: stop for owner review instead.
DO $$
DECLARE
    runtime_oid oid := 'force_api'::regrole;
    relation record;
    attribute record;
    qualified text;
    readable boolean;
    insertable text[];
    updatable text[];
    deletable boolean;
    permission text;
BEGIN
    IF has_database_privilege(runtime_oid,current_database(),'CREATE') THEN
        RAISE EXCEPTION 'force_api has effective database CREATE privilege';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname<>'information_schema'
        AND has_schema_privilege(runtime_oid,oid,'CREATE')) THEN
        RAISE EXCEPTION 'force_api has effective schema CREATE privilege (possibly PUBLIC)';
    END IF;
    IF has_schema_privilege(runtime_oid,'public','USAGE WITH GRANT OPTION')
        OR has_schema_privilege(runtime_oid,'force_backend','USAGE WITH GRANT OPTION') THEN
        RAISE EXCEPTION 'force_api must not delegate schema privileges';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
        WHERE n.nspname IN ('public','force_backend') AND p.prosecdef
        AND has_function_privilege(runtime_oid,p.oid,'EXECUTE')) THEN
        RAISE EXCEPTION 'force_api can execute an unreviewed SECURITY DEFINER routine';
    END IF;
    FOR relation IN SELECT c.oid,c.relname,n.nspname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
        WHERE n.nspname IN ('public','force_backend') AND c.relkind IN ('r','p','v','m','f','S')
    LOOP
        qualified := relation.nspname||'.'||relation.relname;
        IF EXISTS (SELECT 1 FROM pg_class WHERE oid=relation.oid AND relkind='S') THEN
            IF has_sequence_privilege(runtime_oid,relation.oid,'USAGE,SELECT,UPDATE') THEN
                RAISE EXCEPTION 'force_api has unexpected sequence privileges on %',qualified;
            END IF;
            CONTINUE;
        END IF;
        readable := qualified=ANY(ARRAY['public.admin_users','public.demo_catalog_products','public.demo_catalog_variants',
            'public.demo_orders','public.demo_order_items','force_backend.idempotency_keys','force_backend.cache','force_backend.cache_locks']);
        insertable := CASE qualified
            WHEN 'public.demo_orders' THEN ARRAY['id','reference','customer_name','customer_email','department','municipality','delivery_address','delivery_notes','currency','subtotal','status','payment_status','is_demo']
            WHEN 'public.demo_order_items' THEN ARRAY['id','order_id','product_id','product_name','variant_id','color','shoe_size','quantity','unit_price']
            WHEN 'force_backend.idempotency_keys' THEN ARRAY['admin_id','key','payload_hash','order_id','created_at']
            WHEN 'force_backend.cache' THEN ARRAY['key','value','expiration']
            WHEN 'force_backend.cache_locks' THEN ARRAY['key','owner','expiration']
            ELSE ARRAY[]::text[] END;
        updatable := CASE qualified
            WHEN 'public.demo_orders' THEN ARRAY['status','payment_status','updated_at']
            WHEN 'force_backend.cache' THEN ARRAY['key','value','expiration']
            WHEN 'force_backend.cache_locks' THEN ARRAY['key','owner','expiration']
            ELSE ARRAY[]::text[] END;
        deletable := qualified=ANY(ARRAY['force_backend.cache','force_backend.cache_locks']);
        IF (has_table_privilege(runtime_oid,relation.oid,'DELETE') AND NOT deletable)
            OR has_table_privilege(runtime_oid,relation.oid,'TRUNCATE,REFERENCES,TRIGGER')
            OR EXISTS (SELECT 1 FROM pg_class c, LATERAL aclexplode(c.relacl) a
                WHERE c.oid=relation.oid AND a.grantee IN (0,runtime_oid) AND a.privilege_type='MAINTAIN') THEN
            RAISE EXCEPTION 'force_api has unexpected table privileges on %',qualified;
        END IF;
        FOREACH permission IN ARRAY ARRAY['SELECT','INSERT','UPDATE','DELETE'] LOOP
            IF has_table_privilege(runtime_oid,relation.oid,permission||' WITH GRANT OPTION') THEN
                RAISE EXCEPTION 'force_api must not delegate table privileges on %',qualified;
            END IF;
        END LOOP;
        FOR attribute IN SELECT attnum,attname FROM pg_attribute WHERE attrelid=relation.oid AND attnum>0 AND NOT attisdropped LOOP
            IF (has_column_privilege(runtime_oid,relation.oid,attribute.attnum,'SELECT') AND NOT readable)
                OR (has_column_privilege(runtime_oid,relation.oid,attribute.attnum,'INSERT') AND NOT attribute.attname=ANY(insertable))
                OR (has_column_privilege(runtime_oid,relation.oid,attribute.attnum,'UPDATE') AND NOT attribute.attname=ANY(updatable))
                OR has_column_privilege(runtime_oid,relation.oid,attribute.attnum,'REFERENCES') THEN
                RAISE EXCEPTION 'force_api has unexpected column privileges on %.%',qualified,attribute.attname;
            END IF;
            FOREACH permission IN ARRAY ARRAY['SELECT','INSERT','UPDATE','REFERENCES'] LOOP
                IF has_column_privilege(runtime_oid,relation.oid,attribute.attnum,permission||' WITH GRANT OPTION') THEN
                    RAISE EXCEPTION 'force_api must not delegate column privileges on %.%',qualified,attribute.attname;
                END IF;
            END LOOP;
        END LOOP;
    END LOOP;
END $$;
COMMIT;
-- Next, separately in psql: SET password_encryption='scram-sha-256'; then \password force_api.
-- Only after review and password assignment: ALTER ROLE force_api LOGIN;
-- Never grant force_api another role or grant it to authenticator/anon/authenticated/service_role.
