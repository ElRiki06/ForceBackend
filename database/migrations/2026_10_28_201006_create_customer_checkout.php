<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Customer checkout requires PostgreSQL.');
        }
        DB::transaction(fn () => DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';
SELECT pg_advisory_xact_lock(707246831091001);
DO $$ DECLARE expected record; BEGIN
    IF to_regclass('public.customer_profiles') IS NOT NULL
        OR to_regclass('public.customer_addresses') IS NOT NULL
        OR to_regclass('force_backend.customer_idempotency_keys') IS NOT NULL
        OR EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid='public.demo_orders'::regclass
            AND attname IN ('customer_id','customer_phone') AND NOT attisdropped) THEN
        RAISE EXCEPTION 'Customer schema already exists without this migration record; review history and structure';
    END IF;
    IF to_regclass('force_backend.idempotency_keys') IS NULL OR to_regclass('auth.users') IS NULL THEN
        RAISE EXCEPTION 'Validated backend runtime and Supabase identity schema required';
    END IF;
    FOR expected IN SELECT * FROM (VALUES
        ('id','uuid',true), ('reference','text',true), ('customer_name','text',true), ('customer_email','text',true),
        ('department','text',true), ('municipality','text',true), ('delivery_address','text',true), ('delivery_notes','text',false),
        ('currency','text',true), ('subtotal','numeric(12,2)',true), ('status','text',true), ('payment_status','text',true),
        ('is_demo','boolean',true), ('created_at','timestamp with time zone',true), ('updated_at','timestamp with time zone',true)
    ) AS baseline(column_name, column_type, required) LOOP
        IF NOT EXISTS (SELECT 1 FROM pg_attribute a WHERE a.attrelid='public.demo_orders'::regclass
            AND a.attname=expected.column_name AND format_type(a.atttypid,a.atttypmod)=expected.column_type
            AND a.attnotnull=expected.required AND a.attgenerated='' AND NOT a.attisdropped) THEN
            RAISE EXCEPTION 'Incompatible commercial baseline: demo_orders.%',expected.column_name;
        END IF;
    END LOOP;
    IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid='auth.users'::regclass AND attname='id'
        AND atttypid='uuid'::regtype AND attnotnull AND NOT attisdropped) THEN
        RAISE EXCEPTION 'Incompatible identity baseline';
    END IF;
END $$;
CREATE TABLE public.customer_profiles (
    user_id uuid PRIMARY KEY REFERENCES auth.users(id) ON DELETE RESTRICT,
    full_name varchar(120) NOT NULL CHECK (length(btrim(full_name)) BETWEEN 2 AND 120),
    phone varchar(16) CHECK (phone ~ '^\+[1-9][0-9]{7,14}$'),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE public.customer_addresses (
    id uuid PRIMARY KEY,
    user_id uuid NOT NULL REFERENCES public.customer_profiles(user_id) ON DELETE CASCADE,
    label varchar(60) CHECK (label IS NULL OR length(btrim(label)) BETWEEN 1 AND 60),
    department varchar(100) NOT NULL CHECK (length(btrim(department)) BETWEEN 2 AND 100),
    municipality varchar(100) NOT NULL CHECK (length(btrim(municipality)) BETWEEN 2 AND 100),
    address varchar(500) NOT NULL CHECK (length(btrim(address)) BETWEEN 3 AND 500),
    notes varchar(500),
    is_default boolean NOT NULL DEFAULT false,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX customer_addresses_owner ON public.customer_addresses(user_id, created_at, id);
CREATE UNIQUE INDEX customer_addresses_one_default ON public.customer_addresses(user_id) WHERE is_default;
ALTER TABLE public.demo_orders
    ADD COLUMN customer_id uuid REFERENCES public.customer_profiles(user_id) ON DELETE RESTRICT,
    ADD COLUMN customer_phone varchar(16) CHECK (customer_phone ~ '^\+[1-9][0-9]{7,14}$'),
    ADD CONSTRAINT demo_orders_customer_phone_required CHECK (customer_id IS NULL OR customer_phone IS NOT NULL),
    ADD CONSTRAINT demo_orders_customer_identity UNIQUE(id, customer_id);
CREATE INDEX demo_orders_customer_history ON public.demo_orders(customer_id, created_at DESC, id);
CREATE TABLE force_backend.customer_idempotency_keys (
    customer_id uuid NOT NULL REFERENCES public.customer_profiles(user_id) ON DELETE RESTRICT,
    key uuid NOT NULL,
    payload_hash char(64) NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    order_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY(customer_id, key),
    FOREIGN KEY(order_id, customer_id) REFERENCES public.demo_orders(id, customer_id) ON DELETE RESTRICT
);
CREATE INDEX customer_idempotency_order ON force_backend.customer_idempotency_keys(order_id, customer_id);
ALTER TABLE public.customer_profiles ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.customer_addresses ENABLE ROW LEVEL SECURITY;
ALTER TABLE force_backend.customer_idempotency_keys ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.customer_profiles, public.customer_addresses, force_backend.customer_idempotency_keys FROM PUBLIC;
DO $$ DECLARE api_role text; BEGIN
    FOR api_role IN SELECT rolname FROM pg_roles WHERE rolname IN ('anon','authenticated') LOOP
        EXECUTE format('REVOKE ALL ON public.customer_profiles, public.customer_addresses, force_backend.customer_idempotency_keys FROM %I', api_role);
    END LOOP;
END $$;
SQL));
    }

    public function down(): void
    {
        throw new LogicException('Forward-only customer migration: review privacy, orders and idempotency before any rollback.');
    }
};
