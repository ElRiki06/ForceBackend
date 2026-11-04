# Cancelación de solicitudes — preparación manual pendiente

Implementación local del 30-10-2026. **Este documento no autoriza ejecutar cambios en Force.sv.** No se ha aplicado esta ampliación en Supabase ni se ha cancelado un pedido remoto.

## Archivos y activación

- Migración: `database/migrations/2026_10_31_015042_add_customer_cancellation_to_demo_orders.php`. El nombre fue generado por Artisan; conservarlo para mantener coherencia con su registro.
- Permisos: `database/sql/customer-cancellation-least-privilege.sql`.
- Configuración: `CUSTOMER_CANCELLATION_ENABLED=false` por defecto. No habilitar hasta verificar esquema y permisos con la conexión runtime.

La migración añade tres columnas anulables a `public.demo_orders`: motivo, comentario y fecha de cancelación de la clienta. No rellena cancelaciones históricas, modifica artículos o precios, ni elimina registros. La CHECK impide metadatos incompletos, motivos desconocidos, un «Otro» vacío o una cancelación de clienta con pago verificado.

El SQL concede únicamente UPDATE sobre esas tres columnas al `force_api` ya existente. No crea roles, cambia LOGIN, contraseñas o políticas RLS. Verifica atributos/membresías del rol, permisos efectivos y estructura/constraint antes de terminar. Su comparación canónica de la CHECK es fail-closed: si otro servidor deparsea una definición equivalente de forma diferente, detenerse y revisar; no quitar el control para forzar la ejecución.

## 1. Prerrequisitos y respaldo

Obtener autorización específica antes de proceder. Mantener la función desactivada durante toda la preparación. Confirmar Force.sv, referencia `nnhfynhgyikaimconqwr`, base `postgres`, usuario de preparación propietario y las migraciones anteriores registradas en `force_backend.migrations`.

Usar conexión directa o Session Pooler de la cuenta de mantenimiento, nunca el usuario runtime para migraciones. Mantener TLS `verify-full`, certificado CA y hostname verificados. Revisar variables externas `APP_*`, `DB_*`, `PG*` y ausencia de DB_URL/configuración cacheada que apunten a otra conexión. No imprimir contraseñas, URLs de conexión ni archivos dotenv.

Disponer de un respaldo restaurable aprobado. Como mínimo, preservar `public.demo_orders`, sus dependencias/datos asociados, historial de migraciones y las ACL/políticas actuales; usar el procedimiento de respaldo del proyecto y comprobar su restauración en una base separada. Guardarlo fuera del repositorio o en el directorio privado ignorado `.runtime/backups/`. Un archivo generado sin comprobar su restauración no constituye evidencia de respaldo verificado. No restaurar sobre Supabase como ensayo.

Antes de alterar nada, comprobar con SELECT los conteos acordados (10 productos, 96 variantes), conservar el administrador autorizado y revisar la estructura actual. La migración nueva debe estar ausente del historial y sus tres columnas no deben existir. Si ya existen columnas o registro de migración, detenerse y comparar estructura, constraint e historial; no insertar ni borrar filas de migrations manualmente.

## 2. Ejecutar solo la migración nueva

Desde `backend/`, con `.env.preparation` privado y verificado. Asegurar que `.runtime/no-cancellation-schema.sql` no existe para impedir importación de dumps. La configuración de preparación debe usar `DB_MIGRATIONS_TABLE=force_backend.migrations`.

```powershell
.\scripts\php.ps1 -PhpArguments @('artisan','config:clear','--env=preparation')
.\scripts\php.ps1 -PhpArguments @('artisan','migrate','--env=preparation','--path=database/migrations/2026_10_31_015042_add_customer_cancellation_to_demo_orders.php','--schema-path=.runtime/no-cancellation-schema.sql','--no-interaction')
```

Leer el resultado y detenerse ante cualquier error. Laravel debe registrar una sola fila de esta migración. No ejecutar `migrate` general, `migrate:fresh`, `db:wipe`, rollback automático ni scripts antiguos de privilegios.

Verificación de solo lectura desde la sesión propietaria:

```sql
SELECT migration, batch FROM force_backend.migrations
WHERE migration='2026_10_31_015042_add_customer_cancellation_to_demo_orders';
SELECT attname, format_type(atttypid,atttypmod), attnotnull
FROM pg_attribute WHERE attrelid='public.demo_orders'::regclass
AND attname IN ('customer_cancellation_reason','customer_cancellation_note','customer_cancelled_at')
AND NOT attisdropped;
SELECT convalidated, pg_get_constraintdef(oid) FROM pg_constraint
WHERE conrelid='public.demo_orders'::regclass AND conname='demo_orders_customer_cancellation_check';
```

## 3. Permisos incrementales

Con variables PG* privadas de proceso ya verificadas, sin password/URI en argumentos, y contraseña mediante prompt oculto:

```powershell
psql -X -W -v ON_ERROR_STOP=1 -f database/sql/customer-cancellation-least-privilege.sql
```

Debe terminar con COMMIT. Si rechaza deriva, mantener el flag desactivado y revisar; no ampliar grants ni reejecutar `least-privilege.sql` o `customer-least-privilege.sql`, que representan preparaciones anteriores.

Conectarse después como `force_api`, validar identidad/base y permisos con SELECT/has_column_privilege: UPDATE en las tres columnas nuevas y estados permitidos; sin UPDATE de importes, catálogo, customer_id o customer_phone, sin DELETE de pedidos, privilegios heredados ni BYPASSRLS. Repetir los conteos de catálogo y revisar que políticas RLS y administrador siguen sin cambios. Estos pasos de lectura no prueban por sí solos una cancelación real.

## 4. Activación y comprobación

Después de todas las verificaciones, activar el flag únicamente en el entorno de ejecución y limpiar/reconstruir su configuración mediante el procedimiento de despliegue del proyecto. No dejar credenciales propietarias en el entorno runtime.

La UI nueva funciona con el flag apagado: historial/detalle siguen disponibles y no ofrece cancelar. El endpoint responde 503 de forma controlada. Con el flag activado, `cancellation.can_cancel` refleja los estados vigentes; Laravel los vuelve a comprobar bajo bloqueo de fila al modificar.

La comprobación real de cancelación exige autorización adicional sobre un pedido DEMO concreto propio que se permita cancelar. Verificar motivo/fecha tanto en la cuenta como en Studio, replay idéntico, conservación de artículos/importes/claves y rechazo de verificación posterior. No crear, cancelar ni borrar pedidos reales como parte automática de este despliegue.

## 5. Contingencia

Si la preparación o el despliegue falla, mantener o volver a poner el flag en false. Conservar las columnas y cualquier historial ya escrito: `down()` aborta deliberadamente para evitar pérdida de evidencia. Corregir hacia delante mediante un cambio revisado; no deshacer datos con un rollback general. La prohibición de verificar pagos de solicitudes canceladas por la clienta se mantiene aunque se desactive la nueva función.
