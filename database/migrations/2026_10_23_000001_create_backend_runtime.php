<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('The backend runtime requires PostgreSQL.');
        }
        DB::transaction(fn () => DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';
SELECT pg_advisory_xact_lock(707246831091001);
CREATE SCHEMA IF NOT EXISTS force_backend;
CREATE TABLE IF NOT EXISTS force_backend.idempotency_keys (
    admin_id uuid NOT NULL REFERENCES public.admin_users(user_id),
    key uuid NOT NULL,
    payload_hash char(64) NOT NULL,
    order_id uuid NOT NULL REFERENCES public.demo_orders(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (admin_id, key)
);
CREATE TABLE IF NOT EXISTS force_backend.cache (
    key varchar(255) PRIMARY KEY,
    value text NOT NULL,
    expiration integer NOT NULL
);
CREATE TABLE IF NOT EXISTS force_backend.cache_locks (
    key varchar(255) PRIMARY KEY,
    owner varchar(255) NOT NULL,
    expiration integer NOT NULL
);
-- IF NOT EXISTS never proves compatibility. Reject drift without repairing or dropping data.
DO $$
DECLARE
    expected record;
    relation oid;
    actual jsonb;
    expected_constraints integer;
BEGIN
    FOR expected IN
        SELECT * FROM (VALUES
            ('idempotency_keys', '[["admin_id","uuid",true,null,"",""],["key","uuid",true,null,"",""],["payload_hash","character(64)",true,null,"",""],["order_id","uuid",true,null,"",""],["created_at","timestamp with time zone",true,"now()","",""]]'::jsonb),
            ('cache', '[["key","character varying(255)",true,null,"",""],["value","text",true,null,"",""],["expiration","integer",true,null,"",""]]'::jsonb),
            ('cache_locks', '[["key","character varying(255)",true,null,"",""],["owner","character varying(255)",true,null,"",""],["expiration","integer",true,null,"",""]]'::jsonb)
        ) AS definition(table_name, columns)
    LOOP
        relation := to_regclass(format('force_backend.%I', expected.table_name));
        IF NOT EXISTS (SELECT 1 FROM pg_class WHERE oid=relation AND relkind='r' AND relpersistence='p' AND NOT relispartition)
            OR EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid=relation OR inhparent=relation)
            OR EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid=relation AND NOT tgisinternal)
            OR EXISTS (SELECT 1 FROM pg_rewrite WHERE ev_class=relation)
            OR EXISTS (SELECT 1 FROM pg_index WHERE indrelid=relation AND ((indisunique AND NOT indisprimary) OR NOT indisvalid OR NOT indisready)) THEN
            RAISE EXCEPTION 'Incompatible runtime table: % (relation, index, rule or trigger)', expected.table_name;
        END IF;
        SELECT jsonb_agg(jsonb_build_array(a.attname,format_type(a.atttypid,a.atttypmod),a.attnotnull,
                   pg_get_expr(d.adbin,d.adrelid),a.attgenerated::text,a.attidentity::text) ORDER BY a.attnum)
        INTO actual FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum
        WHERE a.attrelid=relation AND a.attnum>0 AND NOT a.attisdropped;
        IF actual IS DISTINCT FROM expected.columns THEN
            RAISE EXCEPTION 'Incompatible runtime table: % (columns/defaults)', expected.table_name;
        END IF;
        expected_constraints := CASE WHEN expected.table_name='idempotency_keys' THEN 3 ELSE 1 END;
        IF (SELECT count(*) FROM pg_constraint WHERE conrelid=relation AND contype<>'n') <> expected_constraints
            OR NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid=relation AND contype='p'
                AND conkey=CASE WHEN expected.table_name='idempotency_keys' THEN ARRAY[1,2]::smallint[] ELSE ARRAY[1]::smallint[] END
                AND convalidated AND NOT condeferrable) THEN
            RAISE EXCEPTION 'Incompatible runtime table: % (constraints/primary key)', expected.table_name;
        END IF;
        IF expected.table_name='idempotency_keys' AND (
            NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid=relation AND contype='f'
                AND conkey=ARRAY[1]::smallint[] AND confrelid='public.admin_users'::regclass
                AND confkey=ARRAY[1]::smallint[] AND confupdtype='a' AND confdeltype='a' AND confmatchtype='s'
                AND convalidated AND NOT condeferrable)
            OR NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid=relation AND contype='f'
                AND conkey=ARRAY[4]::smallint[] AND confrelid='public.demo_orders'::regclass
                AND confkey=ARRAY[1]::smallint[] AND confupdtype='a' AND confdeltype='a' AND confmatchtype='s'
                AND convalidated AND NOT condeferrable)) THEN
            RAISE EXCEPTION 'Incompatible runtime table: % (foreign keys)', expected.table_name;
        END IF;
    END LOOP;
END $$;
ALTER TABLE force_backend.idempotency_keys ENABLE ROW LEVEL SECURITY;
ALTER TABLE force_backend.cache ENABLE ROW LEVEL SECURITY;
ALTER TABLE force_backend.cache_locks ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON SCHEMA force_backend FROM PUBLIC;
REVOKE ALL ON force_backend.idempotency_keys, force_backend.cache, force_backend.cache_locks FROM PUBLIC;
DO $$ DECLARE api_role text; BEGIN
    FOR api_role IN SELECT rolname FROM pg_roles WHERE rolname IN ('anon','authenticated') LOOP
        EXECUTE format('REVOKE ALL ON SCHEMA force_backend FROM %I',api_role);
        EXECUTE format('REVOKE ALL ON force_backend.idempotency_keys, force_backend.cache, force_backend.cache_locks FROM %I',api_role);
    END LOOP;
END $$;
SQL));
    }

    public function down(): void
    {
        throw new LogicException('Forward-only migration. Review rollback manually; idempotency history must not be erased.');
    }
};
