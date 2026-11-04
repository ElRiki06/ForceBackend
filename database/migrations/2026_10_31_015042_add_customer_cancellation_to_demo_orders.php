<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Cancellation requires PostgreSQL.');
        }
        DB::transaction(fn () => DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '30s';
SELECT pg_advisory_xact_lock(707246831091001);
DO $$ BEGIN
    IF to_regclass('public.customer_profiles') IS NULL OR NOT EXISTS (
        SELECT 1 FROM pg_attribute WHERE attrelid='public.demo_orders'::regclass
        AND attname='customer_id' AND atttypid='uuid'::regtype AND NOT attisdropped
    ) THEN RAISE EXCEPTION 'Validated customer checkout schema required'; END IF;
    IF EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid='public.demo_orders'::regclass
        AND attname IN ('customer_cancellation_reason','customer_cancellation_note','customer_cancelled_at') AND NOT attisdropped)
    THEN RAISE EXCEPTION 'Cancellation columns already exist; review migration history and structure'; END IF;
END $$;
ALTER TABLE public.demo_orders
    ADD COLUMN customer_cancellation_reason text,
    ADD COLUMN customer_cancellation_note text,
    ADD COLUMN customer_cancelled_at timestamp with time zone,
    ADD CONSTRAINT demo_orders_customer_cancellation_check CHECK (
        (customer_cancellation_reason IS NULL AND customer_cancellation_note IS NULL AND customer_cancelled_at IS NULL)
        OR (customer_cancellation_reason IS NOT NULL AND customer_cancelled_at IS NOT NULL
            AND customer_id IS NOT NULL AND is_demo AND status='cancelled' AND payment_status<>'verified'
            AND customer_cancellation_reason IN ('change_selection','change_delivery','registered_by_mistake','no_longer_needed','other')
            AND (customer_cancellation_note IS NULL OR char_length(customer_cancellation_note)<=500)
            AND (customer_cancellation_reason<>'other' OR coalesce(char_length(btrim(customer_cancellation_note)),0)>0))
    );
SQL));
    }

    public function down(): void
    {
        throw new LogicException('Cancellation history must be preserved. Rollback requires an individually reviewed procedure.');
    }
};
