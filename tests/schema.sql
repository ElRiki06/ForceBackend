-- ISOLATED TEST DATABASE ONLY. Never apply this baseline to Supabase.
CREATE SCHEMA IF NOT EXISTS auth;
CREATE TABLE IF NOT EXISTS auth.users (id uuid PRIMARY KEY);
CREATE TABLE IF NOT EXISTS public.demo_catalog_products (
"product_id" text NOT NULL,
"product_name" text NOT NULL,
"category_slug" text NOT NULL,
"unit_price" numeric(12,2) NOT NULL,
"is_active" boolean DEFAULT true NOT NULL,
"is_demo" boolean DEFAULT true NOT NULL,
"updated_at" timestamp with time zone DEFAULT now() NOT NULL,
CONSTRAINT "demo_catalog_products_category_slug_check" CHECK (((length(TRIM(BOTH FROM category_slug)) >= 1) AND (length(TRIM(BOTH FROM category_slug)) <= 120))),
CONSTRAINT "demo_catalog_products_is_demo_check" CHECK ((is_demo = true)),
CONSTRAINT "demo_catalog_products_pkey" PRIMARY KEY (product_id),
CONSTRAINT "demo_catalog_products_product_id_check" CHECK (((length(TRIM(BOTH FROM product_id)) >= 1) AND (length(TRIM(BOTH FROM product_id)) <= 120))),
CONSTRAINT "demo_catalog_products_product_name_check" CHECK (((length(TRIM(BOTH FROM product_name)) >= 1) AND (length(TRIM(BOTH FROM product_name)) <= 200))),
CONSTRAINT "demo_catalog_products_unit_price_check" CHECK ((unit_price >= (0)::numeric))
);
CREATE TABLE IF NOT EXISTS public.demo_catalog_variants (
"product_id" text NOT NULL,
"variant_id" text NOT NULL,
"color" text NOT NULL,
"shoe_size" text NOT NULL,
"is_active" boolean DEFAULT true NOT NULL,
CONSTRAINT "demo_catalog_variants_color_check" CHECK (((length(TRIM(BOTH FROM color)) >= 1) AND (length(TRIM(BOTH FROM color)) <= 100))),
CONSTRAINT "demo_catalog_variants_pkey" PRIMARY KEY (product_id, variant_id),
CONSTRAINT "demo_catalog_variants_product_id_color_shoe_size_key" UNIQUE (product_id, color, shoe_size),
CONSTRAINT "demo_catalog_variants_product_id_fkey" FOREIGN KEY (product_id) REFERENCES demo_catalog_products(product_id) ON DELETE CASCADE,
CONSTRAINT "demo_catalog_variants_shoe_size_check" CHECK (((length(TRIM(BOTH FROM shoe_size)) >= 1) AND (length(TRIM(BOTH FROM shoe_size)) <= 20))),
CONSTRAINT "demo_catalog_variants_variant_id_check" CHECK (((length(TRIM(BOTH FROM variant_id)) >= 1) AND (length(TRIM(BOTH FROM variant_id)) <= 120)))
);
CREATE TABLE IF NOT EXISTS public.demo_orders (
"id" uuid DEFAULT gen_random_uuid() NOT NULL,
"reference" text DEFAULT ('DEMO-'::text || upper(substr(replace((gen_random_uuid())::text, '-'::text, ''::text), 1, 10))) NOT NULL,
"customer_name" text NOT NULL,
"customer_email" text NOT NULL,
"department" text NOT NULL,
"municipality" text NOT NULL,
"delivery_address" text NOT NULL,
"delivery_notes" text,
"currency" text DEFAULT 'USD'::text NOT NULL,
"subtotal" numeric(12,2) NOT NULL,
"status" text DEFAULT 'new'::text NOT NULL,
"payment_status" text DEFAULT 'unverified'::text NOT NULL,
"is_demo" boolean DEFAULT true NOT NULL,
"created_at" timestamp with time zone DEFAULT now() NOT NULL,
"updated_at" timestamp with time zone DEFAULT now() NOT NULL,
CONSTRAINT "demo_orders_currency_check" CHECK ((currency = 'USD'::text)),
CONSTRAINT "demo_orders_customer_email_check" CHECK (((char_length(customer_email) >= 3) AND (char_length(customer_email) <= 254))),
CONSTRAINT "demo_orders_customer_name_check" CHECK (((char_length(TRIM(BOTH FROM customer_name)) >= 2) AND (char_length(TRIM(BOTH FROM customer_name)) <= 120))),
CONSTRAINT "demo_orders_delivery_address_check" CHECK (((char_length(TRIM(BOTH FROM delivery_address)) >= 3) AND (char_length(TRIM(BOTH FROM delivery_address)) <= 500))),
CONSTRAINT "demo_orders_delivery_notes_check" CHECK (((delivery_notes IS NULL) OR (char_length(delivery_notes) <= 500))),
CONSTRAINT "demo_orders_department_check" CHECK (((char_length(TRIM(BOTH FROM department)) >= 2) AND (char_length(TRIM(BOTH FROM department)) <= 100))),
CONSTRAINT "demo_orders_is_demo_check" CHECK ((is_demo = true)),
CONSTRAINT "demo_orders_municipality_check" CHECK (((char_length(TRIM(BOTH FROM municipality)) >= 2) AND (char_length(TRIM(BOTH FROM municipality)) <= 100))),
CONSTRAINT "demo_orders_payment_status_check" CHECK ((payment_status = ANY (ARRAY['unverified'::text, 'pending'::text, 'verified'::text]))),
CONSTRAINT "demo_orders_pkey" PRIMARY KEY (id),
CONSTRAINT "demo_orders_reference_key" UNIQUE (reference),
CONSTRAINT "demo_orders_status_check" CHECK ((status = ANY (ARRAY['new'::text, 'contacted'::text, 'confirmed'::text, 'shipped'::text, 'delivered'::text, 'cancelled'::text]))),
CONSTRAINT "demo_orders_subtotal_check" CHECK ((subtotal >= (0)::numeric))
);
CREATE TABLE IF NOT EXISTS public.demo_order_items (
"id" uuid DEFAULT gen_random_uuid() NOT NULL,
"order_id" uuid NOT NULL,
"product_id" text NOT NULL,
"product_name" text NOT NULL,
"variant_id" text NOT NULL,
"color" text NOT NULL,
"shoe_size" text NOT NULL,
"quantity" integer NOT NULL,
"unit_price" numeric(12,2) NOT NULL,
"line_total" numeric(12,2) GENERATED ALWAYS AS (round((unit_price * (quantity)::numeric), 2)) STORED,
CONSTRAINT "demo_order_items_order_id_fkey" FOREIGN KEY (order_id) REFERENCES demo_orders(id) ON DELETE CASCADE,
CONSTRAINT "demo_order_items_pkey" PRIMARY KEY (id),
CONSTRAINT "demo_order_items_product_id_check" CHECK ((char_length(TRIM(BOTH FROM product_id)) > 0)),
CONSTRAINT "demo_order_items_product_name_check" CHECK ((char_length(TRIM(BOTH FROM product_name)) > 0)),
CONSTRAINT "demo_order_items_quantity_check" CHECK (((quantity >= 1) AND (quantity <= 99))),
CONSTRAINT "demo_order_items_unit_price_check" CHECK ((unit_price >= (0)::numeric)),
CONSTRAINT "demo_order_items_variant_id_check" CHECK ((char_length(TRIM(BOTH FROM variant_id)) > 0))
);
CREATE TABLE IF NOT EXISTS public.admin_users (
"user_id" uuid NOT NULL,
"created_at" timestamp with time zone DEFAULT now() NOT NULL,
CONSTRAINT "admin_users_pkey" PRIMARY KEY (user_id),
CONSTRAINT "admin_users_user_id_fkey" FOREIGN KEY (user_id) REFERENCES auth.users(id) ON DELETE CASCADE
);
