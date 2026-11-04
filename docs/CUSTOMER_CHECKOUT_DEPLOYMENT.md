# 10C.1 — Ejecución remota manual, todavía NO autorizada

No se aplicó esta preparación en Force.sv. La suite automática escribe únicamente en PostgreSQL local. Esta guía es un procedimiento revisable; no ejecutarla hasta autorizar explícitamente los cambios remotos.

## Archivos y orden

1. Migración nueva `database/migrations/2026_10_28_201006_create_customer_checkout.php`: DDL incremental, RLS, revocaciones de tablas nuevas, columna propietario/teléfono y restricciones/índices. Transaccional y forward-only; conserva los pedidos antiguos con customer_id/customer_phone NULL.
2. `database/sql/customer-least-privilege.sql`: grants y políticas del rol runtime para las operaciones nuevas, con revisión de permisos efectivos y abortar ante deriva.
3. Backend con nuevas rutas; frontend todavía sin integrar.

**No reaplicar** `database/sql/least-privilege.sql`: fue preparación inicial y deliberadamente rechaza rol LOGIN/nuevos permisos. No editar/repetir la migración runtime original ni ejecutar migrate general.

## 1. Preflight de solo lectura

Revisar respaldo recuperable y ventana de ejecución. Confirmar proyecto Force.sv / nnhfynhgyikaimconqwr, catálogo esperado10/96, admin autorizado y conteos de pedidos/ítems/claves actuales. No asumir que siga habiendo un solo pedido: conservar todo lo que exista.

Guardar únicamente hashes/conteos y salida de esquema/grants sin PII ni secretos. Reutilizar `database/sql/public-data-fingerprint.sql` para datos públicos y añadir inventario de tablas/journal. No guardar snapshots personales completos en archivos de evidencia.

Conexión runtime debe seguir siendo force_api, base postgres, TLS verify-full y CA existente. Conexión de preparación es temporal de propietario del esquema; no reemplazar credenciales del servidor HTTP.

El propietario revisa en Dashboard: email confirmation habilitada, Auth no anónimo para checkout, Security Advisor, Data API sin force_backend, límites/SMTP y políticas administrativas existentes. La guía no cambia esas configuraciones.

## 2. Preparar entorno temporal privado

Desde backend, preparar `.env.preparation` de forma privada siguiendo el patrón existente de FIRST_RUNTIME_PREPARATION.md. Completar manualmente la conexión temporal de propietario usando los datos de Connect; no poner credenciales en CLI, Git, capturas o chat.

Debe contener APP_ENV=local, APP_DEBUG=false, CACHE_STORE=database, DB_CONNECTION=pgsql, DB_DATABASE=postgres, DB_URL vacío, DB_SSLMODE=verify-full, CA absoluta válida y DB_MIGRATIONS_TABLE=force_backend.migrations. Host/puerto/username según conexión directa o Session Pooler del proyecto; contraseña del propietario solo en el archivo privado temporal. No alterar `.env` del runtime.

Revisar nombres/presencia de variables del proceso que puedan sobrescribir dotenv; comprobar que no hay config cache reutilizada. `artisan config:clear --env=preparation` es local, pero su arranque debe superar el guard intacto. No imprimir config:show/database ni el archivo completo.

La tabla `force_backend.migrations` debe existir ya, con la migración runtime registrada y la de clientes ausente. Revisarla mediante psql con la conexión propietaria. Si no coincide, detenerse; no insertar filas arbitrariamente ni ejecutar migrate:install como reparación automática.

## 3. Aplicación dirigida mediante Laravel

Confirmar que `.runtime/no-customer-schema.sql` **no existe**, para impedir carga de schema dumps, y que no hay variables APP_CONFIG_CACHE/APP_ENV/DB_URL o DB_* externas interfiriendo. Los comandos siguientes están destinados al propietario, tras la autorización remota:

```powershell
# Desde backend; no ejecutar durante las pruebas locales.
.\scripts\php.ps1 -PhpArguments @('artisan','config:clear','--env=preparation')
.\scripts\php.ps1 -PhpArguments @('artisan','migrate','--env=preparation','--path=database/migrations/2026_10_28_201006_create_customer_checkout.php','--schema-path=.runtime/no-customer-schema.sql','--no-interaction')
```

No usar --pretend como garantía de cero escrituras: migrator puede crear journal si falta. El preflight exige journal existente. Si la app fue configurada como production, el guard debe permanecer intacto; no usar --force para saltar una discrepancia del entorno sin revisar.

La migración aborta si ya existen tablas/columnas de clientes sin registro coherente; también comprueba tipos críticos del baseline. No borra estructuras para forzar el avance. Una ejecución posterior con journal correcto queda omitida normalmente por Laravel.

## 4. Grants por psql

Usar psql con host/puerto/base/usuario propietario especificados mediante variables PG* privadas de proceso, TLS verify-full y PGSSLROOTCERT. No incluir contraseñas ni URL en la línea de comando; para contraseña utilizar el prompt oculto `-W`. No usar usuario force_api para preparar su propio acceso.

```powershell
psql -X -W -v ON_ERROR_STOP=1 -f database/sql/customer-least-privilege.sql
```

Ejecutar solo cuando PGHOST/PGPORT/PGDATABASE/PGUSER/PGSSLMODE/PGSSLROOTCERT apunten a la conexión propietaria revisada. No crear otro rol ni modificar LOGIN, password, membresías o RLS administrativo. Si los guards rechazan permisos inesperados, detener y revisar el resultado; no ampliar permisos para conseguir que pase.

La migración y los grants son dos transacciones separadas. Si falla el segundo paso, no hay exposición pública de las tablas nuevas; mantener el checkout cliente sin publicar, resolver la causa y repetir solo el script incremental. No retirar la migración ni borrar datos.

## 5. Comprobaciones posteriores, de solo lectura

```sql
SELECT current_user, current_database();
SELECT migration, batch FROM force_backend.migrations
 WHERE migration IN ('2026_10_23_000001_create_backend_runtime','2026_10_28_201006_create_customer_checkout');
SELECT count(*) FROM public.demo_catalog_products;
SELECT count(*) FROM public.demo_catalog_variants;
SELECT customer_id IS NULL AS legacy_unlinked, count(*) FROM public.demo_orders GROUP BY 1;
SELECT n.nspname,c.relname,c.relrowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
 WHERE c.oid IN ('public.customer_profiles'::regclass,'public.customer_addresses'::regclass,'force_backend.customer_idempotency_keys'::regclass);
SELECT has_column_privilege('force_api','public.demo_orders','customer_id','INSERT') AS can_associate,
 has_column_privilege('force_api','public.demo_orders','customer_id','UPDATE') AS cannot_reassign,
 has_column_privilege('force_api','public.demo_orders','subtotal','UPDATE') AS cannot_change_amount;
```

Esperado en la última fila: true/false/false. Contrastar fingerprints públicos con preflight; incluir admin/catálogo/pedidos/artículos. Las nuevas columnas no alteran hashes de las columnas históricas, pero el fingerprint debe seleccionar las mismas columnas antes/después.

Reconectar como runtime para verificar current_user=force_api y base postgres. Bajo force_api comprobar SELECT de nuevas tablas y permisos mínimos; no usar resultados de una conexión propietaria como prueba de PDO runtime. Confirmar que force_backend.migrations continúa inaccesible para runtime y roles públicos.

## 6. Integración Auth/checkout real posterior

No utilizar el script de F-03 para crear otro pedido administrativo. Con dos identidades reales propias, confirmar correo y obtener access tokens mediante prompts ocultos/cliente local sin persistir tokens. Verificar 401 sin token/inválido/expirado; 403 para correo sin confirmar; GET /me200 para cliente confirmado sin perfil; crear perfil/dirección y comprobar no acceso de otra identidad.

**Crear perfil, dirección o pedido son escrituras remotas nuevas y requieren autorización explícita**, indicando filas previstas. No se autorizan por aprobar el código local. No registrar cuentas nuevas ni cambiar flags Auth automáticamente para producir un resultado positivo.

Después de autorización acotada: un pedido cliente ficticio, un replay y un conflicto; comprobar propietario/teléfono/precio/snapshot y visualización en Studio, sin duplicados. No borrar el pedido ni su idempotencia. Verificar RLS/Data API sin lectura de datos de otro cliente.

## 7. Cierre

Eliminar de forma segura el archivo privado de preparación y retirar variables temporales; no copiarlo al runtime. Conservar evidencia sanitizada y separación de tests locales/Auth simulado frente a Auth/DB reales. No declarar integración remota completa hasta comprobar este procedimiento con autorización.
