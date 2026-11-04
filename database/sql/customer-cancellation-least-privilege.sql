-- Incremental cancellation only. Owner, after the targeted migration. No policies/roles changed.
BEGIN;
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';
SELECT pg_advisory_xact_lock(707246831091001);
DO $$ DECLARE runtime_oid oid; BEGIN
    SELECT oid INTO runtime_oid FROM pg_roles WHERE rolname='force_api';
    IF current_user='force_api' OR runtime_oid IS NULL THEN
        RAISE EXCEPTION 'Existing restricted force_api and an owner connection required';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE oid=runtime_oid AND
        (rolsuper OR rolinherit OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls OR rolconfig IS NOT NULL))
        OR EXISTS (SELECT 1 FROM pg_db_role_setting WHERE setrole=runtime_oid)
        OR EXISTS (SELECT 1 FROM pg_auth_members WHERE member=runtime_oid)
        OR EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid=m.member
            WHERE m.roleid=runtime_oid AND r.rolname NOT IN (current_user,'postgres'))
        OR EXISTS (SELECT 1 FROM pg_shdepend WHERE refclassid='pg_authid'::regclass AND refobjid=runtime_oid AND deptype='o') THEN
        RAISE EXCEPTION 'force_api role attributes, memberships, settings or ownership require review';
    END IF;
    IF has_database_privilege(runtime_oid,current_database(),'CREATE')
        OR has_schema_privilege(runtime_oid,'public','USAGE WITH GRANT OPTION')
        OR has_schema_privilege(runtime_oid,'force_backend','USAGE WITH GRANT OPTION')
        OR EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
            WHERE n.nspname IN ('public','force_backend')
            AND CASE WHEN c.relkind='S' THEN has_sequence_privilege(runtime_oid,c.oid,'USAGE,SELECT,UPDATE') ELSE false END)
        OR EXISTS (SELECT 1 FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname<>'information_schema'
            AND has_schema_privilege(runtime_oid,oid,'CREATE'))
        OR EXISTS (SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname IN ('public','force_backend') AND p.prosecdef AND has_function_privilege(runtime_oid,p.oid,'EXECUTE')) THEN
        RAISE EXCEPTION 'force_api has unexpected effective creation or SECURITY DEFINER privileges';
    END IF;
    IF to_regclass('public.customer_profiles') IS NULL OR to_regclass('public.customer_addresses') IS NULL
        OR to_regclass('force_backend.customer_idempotency_keys') IS NULL THEN
        RAISE EXCEPTION 'Customer migration required first';
    END IF;
END $$;
DO $$ DECLARE col text; BEGIN
    FOREACH col IN ARRAY ARRAY['customer_cancellation_reason','customer_cancellation_note','customer_cancelled_at'] LOOP
        IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid='public.demo_orders'::regclass AND attname=col AND NOT attisdropped) THEN
            RAISE EXCEPTION 'Cancellation migration required first';
        END IF;
    END LOOP;
END $$;
-- Fail closed on manually applied / incompatible schemas; never infer success from names alone.
DO $$ DECLARE expected_definition text := $expected$CHECK ((((customer_cancellation_reason IS NULL) AND (customer_cancellation_note IS NULL) AND (customer_cancelled_at IS NULL)) OR ((customer_cancellation_reason IS NOT NULL) AND (customer_cancelled_at IS NOT NULL) AND (customer_id IS NOT NULL) AND is_demo AND (status = 'cancelled'::text) AND (payment_status <> 'verified'::text) AND (customer_cancellation_reason = ANY (ARRAY['change_selection'::text, 'change_delivery'::text, 'registered_by_mistake'::text, 'no_longer_needed'::text, 'other'::text])) AND ((customer_cancellation_note IS NULL) OR (char_length(customer_cancellation_note) <= 500)) AND ((customer_cancellation_reason <> 'other'::text) OR (COALESCE(char_length(btrim(customer_cancellation_note)), 0) > 0)))))$expected$;
BEGIN
    IF (SELECT count(*) FROM pg_attribute a JOIN (VALUES
        ('customer_cancellation_reason','text'),('customer_cancellation_note','text'),('customer_cancelled_at','timestamp with time zone')
        ) AS expected(column_name,column_type) ON a.attname=expected.column_name
        WHERE a.attrelid='public.demo_orders'::regclass AND NOT a.attisdropped AND NOT a.attnotnull
        AND a.attgenerated='' AND format_type(a.atttypid,a.atttypmod)=expected.column_type)<>3 THEN
        RAISE EXCEPTION 'Cancellation column structure requires review';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='public.demo_orders'::regclass
        AND conname='demo_orders_customer_cancellation_check' AND contype='c' AND convalidated AND conislocal
        AND regexp_replace(pg_get_constraintdef(oid),'\s','','g')=regexp_replace(expected_definition,'\s','','g')) THEN
        RAISE EXCEPTION 'Cancellation constraint requires review';
    END IF;
END $$;
GRANT UPDATE (customer_cancellation_reason,customer_cancellation_note,customer_cancelled_at) ON public.demo_orders TO force_api;
-- Reject unexpected grants, including PUBLIC, table/column grants and grant options.
-- Do not silently repair existing permissions or weaken unrelated administrative policies.
DO $$
DECLARE relation record; attribute record; qualified text; actor text; permission text;
    ins text[]; upd text[]; readable boolean; deletable boolean;
BEGIN
    FOR relation IN SELECT c.oid,c.relname,n.nspname,c.relrowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
        WHERE n.nspname IN ('public','force_backend') AND c.relkind IN ('r','p','v','m','f') LOOP
        qualified := relation.nspname||'.'||relation.relname;
        readable := qualified=ANY(ARRAY['public.admin_users','public.demo_catalog_products','public.demo_catalog_variants',
            'public.demo_orders','public.demo_order_items','force_backend.idempotency_keys','force_backend.cache','force_backend.cache_locks',
            'public.customer_profiles','public.customer_addresses','force_backend.customer_idempotency_keys']);
        ins := CASE qualified
            WHEN 'public.demo_orders' THEN ARRAY['id','reference','customer_name','customer_email','department','municipality','delivery_address','delivery_notes','currency','subtotal','status','payment_status','is_demo','customer_id','customer_phone']
            WHEN 'public.demo_order_items' THEN ARRAY['id','order_id','product_id','product_name','variant_id','color','shoe_size','quantity','unit_price']
            WHEN 'force_backend.idempotency_keys' THEN ARRAY['admin_id','key','payload_hash','order_id','created_at']
            WHEN 'force_backend.cache' THEN ARRAY['key','value','expiration']
            WHEN 'force_backend.cache_locks' THEN ARRAY['key','owner','expiration']
            WHEN 'public.customer_profiles' THEN ARRAY['user_id','full_name','phone']
            WHEN 'public.customer_addresses' THEN ARRAY['id','user_id','label','department','municipality','address','notes','is_default']
            WHEN 'force_backend.customer_idempotency_keys' THEN ARRAY['customer_id','key','payload_hash','order_id']
            ELSE ARRAY[]::text[] END;
        upd := CASE qualified
            WHEN 'public.demo_orders' THEN ARRAY['status','payment_status','updated_at','customer_cancellation_reason','customer_cancellation_note','customer_cancelled_at']
            WHEN 'force_backend.cache' THEN ARRAY['key','value','expiration']
            WHEN 'force_backend.cache_locks' THEN ARRAY['key','owner','expiration']
            WHEN 'public.customer_profiles' THEN ARRAY['full_name','phone','updated_at']
            WHEN 'public.customer_addresses' THEN ARRAY['label','department','municipality','address','notes','is_default','updated_at']
            ELSE ARRAY[]::text[] END;
        deletable := qualified=ANY(ARRAY['force_backend.cache','force_backend.cache_locks','public.customer_addresses']);
        IF readable AND NOT relation.relrowsecurity THEN
            RAISE EXCEPTION 'RLS required on %',qualified;
        END IF;
        IF (has_table_privilege('force_api',relation.oid,'DELETE') AND NOT deletable)
            OR has_table_privilege('force_api',relation.oid,'TRUNCATE,REFERENCES,TRIGGER')
            OR EXISTS (SELECT 1 FROM pg_class c, LATERAL aclexplode(c.relacl) a
                WHERE c.oid=relation.oid AND a.grantee IN (0,'force_api'::regrole) AND a.privilege_type='MAINTAIN') THEN
            RAISE EXCEPTION 'force_api has unexpected privileges on %',qualified;
        END IF;
        FOREACH permission IN ARRAY ARRAY['SELECT','INSERT','UPDATE','DELETE'] LOOP
            IF has_table_privilege('force_api',relation.oid,permission||' WITH GRANT OPTION') THEN
                RAISE EXCEPTION 'force_api must not delegate privileges on %',qualified;
            END IF;
        END LOOP;
        FOR attribute IN SELECT attnum,attname FROM pg_attribute WHERE attrelid=relation.oid AND attnum>0 AND NOT attisdropped LOOP
            IF (has_column_privilege('force_api',relation.oid,attribute.attnum,'SELECT') AND NOT readable)
                OR (has_column_privilege('force_api',relation.oid,attribute.attnum,'INSERT') AND NOT attribute.attname=ANY(ins))
                OR (has_column_privilege('force_api',relation.oid,attribute.attnum,'UPDATE') AND NOT attribute.attname=ANY(upd))
                OR has_column_privilege('force_api',relation.oid,attribute.attnum,'REFERENCES') THEN
                RAISE EXCEPTION 'force_api has unexpected column privileges on %.%',qualified,attribute.attname;
            END IF;
            FOREACH permission IN ARRAY ARRAY['SELECT','INSERT','UPDATE','REFERENCES'] LOOP
                IF has_column_privilege('force_api',relation.oid,attribute.attnum,permission||' WITH GRANT OPTION') THEN
                    RAISE EXCEPTION 'force_api must not delegate column privileges on %.%',qualified,attribute.attname;
                END IF;
            END LOOP;
            IF qualified=ANY(ARRAY['public.demo_orders','public.customer_profiles','public.customer_addresses','force_backend.customer_idempotency_keys']) THEN
                FOREACH actor IN ARRAY ARRAY['anon','authenticated'] LOOP
                    IF has_column_privilege(actor,relation.oid,attribute.attnum,'SELECT,INSERT,UPDATE,REFERENCES')
                        OR has_table_privilege(actor,relation.oid,'DELETE,TRUNCATE,TRIGGER') THEN
                        RAISE EXCEPTION 'Unexpected direct customer access for % on %',actor,qualified;
                    END IF;
                END LOOP;
            END IF;
        END LOOP;
    END LOOP;
END $$;
COMMIT;
