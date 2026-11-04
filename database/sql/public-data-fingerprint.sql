-- Read-only before/after evidence. Run with the same owner account while writers are paused.
BEGIN READ ONLY;
SET LOCAL TIME ZONE 'UTC';
SELECT 'admin_users' AS table_name, count(*) AS rows,
    encode(sha256(convert_to(coalesce(string_agg(row_to_json(t)::text,E'\n' ORDER BY user_id),''),'UTF8')),'hex') AS sha256
FROM public.admin_users t
UNION ALL
SELECT 'demo_catalog_products', count(*),
    encode(sha256(convert_to(coalesce(string_agg(row_to_json(t)::text,E'\n' ORDER BY product_id),''),'UTF8')),'hex')
FROM public.demo_catalog_products t
UNION ALL
SELECT 'demo_catalog_variants', count(*),
    encode(sha256(convert_to(coalesce(string_agg(row_to_json(t)::text,E'\n' ORDER BY product_id,variant_id),''),'UTF8')),'hex')
FROM public.demo_catalog_variants t
UNION ALL
SELECT 'demo_orders', count(*),
    encode(sha256(convert_to(coalesce(string_agg(row_to_json(t)::text,E'\n' ORDER BY id),''),'UTF8')),'hex')
FROM public.demo_orders t
UNION ALL
SELECT 'demo_order_items', count(*),
    encode(sha256(convert_to(coalesce(string_agg(row_to_json(t)::text,E'\n' ORDER BY id),''),'UTF8')),'hex')
FROM public.demo_order_items t
ORDER BY table_name;
COMMIT;
