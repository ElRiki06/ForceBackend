# Primera preparación manual del runtime — Force.sv

**Estado: preparado, no ejecutado remotamente.** Fecha: 24-10-2026. Trabajar desde `C:\Users\joser\Desktop\Force\backend`. La lectura remota de esta tarea confirmó PostgreSQL **17.11**, **10 productos**, **96 variantes** y **1 administrador**; no modificó datos, roles, policies ni esquemas remotos.

Esta guía prepara exclusivamente el runtime privado y sus permisos. No inicia la aplicación ni crea pedidos, usuarios Auth o productos. La cuenta de migraciones y el usuario runtime son distintos. Mantener suspendidos los escritores durante la comparación antes/después; cualquier diferencia exige detener la preparación, sin intentar restaurar datos a mano.

## 1. Archivos, alcance y condiciones

- Migración única: `database/migrations/2026_10_23_000001_create_backend_runtime.php`.
- Permisos: `database/sql/least-privilege.sql`, transaccional y con fallo ante desviaciones.
- Huella de las cinco tablas: `database/sql/public-data-fingerprint.sql`, solo lectura, zona UTC.
- Historial Laravel de esta aplicación: **`force_backend.migrations`**, separado del historial de Supabase CLI (`supabase_migrations`) y de cualquier `public.migrations` ajeno. `DB_MIGRATIONS_TABLE` permite seleccionarlo en `config/database.php`.

La migración no inserta, actualiza ni elimina filas públicas. Si una tabla privada ya existe, exige sus columnas, tipos, nullability, defaults, PK y FKs esperadas; rechaza tablas temporales/UNLOGGED, constraints adicionales, índices únicos adicionales/inválidos, herencia, particiones, reglas o triggers de usuario. No repara estructuras desconocidas mediante DROP/ALTER de columnas. Reaplicarla conserva claves existentes. `down()` sigue prohibiendo borrar automáticamente el historial.

El SQL de permisos crea `force_api` **NOLOGIN NOINHERIT**. Para un rol existente exige además ausencia de atributos elevados, REPLICATION, ajustes de rol no revisados y propiedad de objetos. Rechaza toda membresía de `force_api` en otros roles, aunque sea `INHERIT FALSE` con `SET TRUE`. Sin aristas directas tampoco hay cadena transitiva. Solo admite que la cuenta de aprovisionamiento o `postgres` sean miembros administradores de `force_api`; esto permite el grant ADMIN automático de PostgreSQL al creador CREATEROLE sin permitir que el runtime herede del creador.

Después de los GRANT, verifica privilegios efectivos —también los recibidos por PUBLIC— de tablas, columnas y secuencias en `public`/`force_backend`, y CREATE en esquemas de usuario/base. Un grant inesperado hace rollback de todo el script; no elimina silenciosamente privilegios desconocidos de un rol existente. Comprueba también opciones de delegación. No concede UPDATE/DELETE sobre idempotencia, edición de catálogo/admins/importes ni propiedad de objetos.

Los privilegios de sistema que PostgreSQL concede a PUBLIC (por ejemplo CONNECT/TEMP o EXECUTE sobre rutinas del sistema) no se revocan globalmente. El guard rechaza EXECUTE efectivo sobre rutinas SECURITY DEFINER en public/force_backend, también por PUBLIC. Este script no sanea todas las funciones o esquemas administrados de Supabase; su alcance no incluye reconfigurar rutinas internas del proveedor. Nunca conceder `service_role`, `postgres`, `pg_read_all_data`, `pg_write_all_data` ni otro rol a `force_api`; tampoco conceder `force_api` a `authenticator`, `anon`, `authenticated` o `service_role`.

## 2. Elegir conexión y verificar TLS

Copiar parámetros reales desde **Connect** del proyecto **Force.sv**, ref `nnhfynhgyikaimconqwr`. No deducir el hostname del pooler a partir de la región.

| Ruta | Host/puerto | Usuario runtime | Condiciones |
|---|---|---|---|
| Directa | `db.nnhfynhgyikaimconqwr.supabase.co:5432` | `force_api` | Ruta IPv6 disponible, o IPv4 ya habilitado en el proyecto. Preferida para mantenimiento. |
| Shared Session Pooler | Host exacto del panel, puerto 5432 | `force_api.nnhfynhgyikaimconqwr` | Alternativa IPv4; mantiene sesión y soporta prepared statements. Confirmar login del rol personalizado con esta ruta. |
| Transaction Pooler | Puerto 6543 | — | No usar en esta preparación ni como conexión PDO actual: el backend usa estado de sesión/search_path y prepared statements nativos. |

Mantener `sslmode=verify-full` y `sslrootcert` apuntando a la cadena CA adecuada para el endpoint elegido, descargada/verificada por los canales del proveedor. `require` cifra pero no acredita la identidad del hostname. Si falla verificación o enrutamiento, corregir CA/hostname/red; no bajar TLS ni sustituir el usuario por una cuenta privilegiada en el runtime.

En una terminal nueva sin `DB_*`, `APP_ENV` o `APP_CONFIG_CACHE` heredados que sobreescriban archivos dotenv, preparar estas variables **sin contraseña**. Usar rutas reales para psql y CA:

```powershell
Set-Location 'C:\Users\joser\Desktop\Force\backend'
New-Item -ItemType Directory -Force .runtime | Out-Null
$prepPsql = 'C:\Program Files\PostgreSQL\18\bin\psql.exe'
$prepHost = 'db.nnhfynhgyikaimconqwr.supabase.co'
$prepUser = 'postgres'
$prepCa = 'C:/RUTA_PRIVADA/CA_VERIFICADA.crt'
$prepConnection = "host=$prepHost port=5432 dbname=postgres user=$prepUser sslmode=verify-full sslrootcert='$prepCa' connect_timeout=10"
& $prepPsql -X -W --dbname=$prepConnection -v ON_ERROR_STOP=1
```

Para la cuenta de mantenimiento por Session Pooler, usar el host del panel y `postgres.nnhfynhgyikaimconqwr` (o el nombre real de la cuenta de migraciones con ese sufijo). `-W` solicita la contraseña; no incluirla en argumentos, URI, historial, capturas o esta guía. `-X` evita un psqlrc inesperado.

Dentro de psql:

```sql
\conninfo
SELECT current_database(), current_user, session_user, version();
SELECT has_database_privilege(current_user,current_database(),'CREATE') AS can_create_schema;
SELECT rolcreaterole FROM pg_roles WHERE rolname=current_user;
SELECT c.relname, pg_get_userbyid(c.relowner) AS owner
FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
WHERE n.nspname='public' AND c.relname IN
('admin_users','demo_catalog_products','demo_catalog_variants','demo_orders','demo_order_items');
```

Esperado: base `postgres`, cuenta de mantenimiento aprobada, TLS verificado y capacidad de crear esquema/gestionar el nuevo rol. Esa cuenta debe ser propietaria de las tablas afectadas o disponer de una ruta de administración aprobada; no hace falta que sea superusuario. Si falla una condición, detenerse. Supabase `postgres` es una cuenta administrativa administrada, no un superusuario general; no solicitar BYPASSRLS para resolver errores.

## 3. Confirmar datos y guardar evidencia antes de DDL

En psql, comprobar los conteos y el UUID del administrador autorizado, obtenido por un canal privado de administración existente:

```sql
SELECT (SELECT count(*) FROM public.demo_catalog_products) AS products,
       (SELECT count(*) FROM public.demo_catalog_variants) AS variants,
       (SELECT count(*) FROM public.admin_users) AS administrators;
\prompt 'UUID del administrador autorizado existente: ' authorized_admin_uuid
SELECT count(*)=1 AND bool_and(user_id=:'authorized_admin_uuid'::uuid) AS authorized_admin_matches
FROM public.admin_users;
```

Esperado: **10, 96, 1**, y `authorized_admin_matches=true`. Si no coincide, no editar catálogo ni membresías para forzar estos valores: revisar el entorno. Mantener las escrituras suspendidas y comprobar respaldo/recuperación disponible antes de continuar.

Guardar hashes y conteos de las cinco tablas, sin copiar sus datos personales:

```sql
\pset format unaligned
\pset tuples_only on
\o .runtime/public-before.txt
\i database/sql/public-data-fingerprint.sql
\o
```

Conservar también el esquema/policies anterior por el mecanismo de respaldo autorizado. La huella verifica datos, no los cambios de ACL/policies que esta preparación sí realiza.

## 4. Preparar el historial privado de Laravel

Comprobar primero si el esquema existe y quién lo posee:

```sql
SELECT nspname,pg_get_userbyid(nspowner) AS owner
FROM pg_namespace WHERE nspname='force_backend';
```

Si existe, su dueño debe ser la cuenta de mantenimiento aprobada; detenerse ante propiedad o grants desconocidos. La creación del esquema se hace antes del journal porque Laravel necesita poder crear su tabla de historial **antes** de ejecutar `up()`:

```sql
BEGIN;
CREATE SCHEMA IF NOT EXISTS force_backend AUTHORIZATION CURRENT_USER;
REVOKE ALL ON SCHEMA force_backend FROM PUBLIC, anon, authenticated;
COMMIT;
SELECT to_regclass('force_backend.migrations');
```

En una segunda terminal, desde backend/, copiar `.env.example` a **`.env.preparation`**, que está ignorado por Git, y editarlo con un editor privado. No imprimirlo. Mantener el APP_KEY local privado; no regenerar la clave de producción. Configuración específica de esa copia:

```dotenv
APP_ENV=preparation
APP_DEBUG=false
DB_CONNECTION=pgsql
DB_URL=
DB_HOST=HOST_REAL_ELEGIDO
DB_PORT=5432
DB_DATABASE=postgres
DB_USERNAME=CUENTA_DE_MANTENIMIENTO_CON_SUFIJO_SI_POOLER
DB_PASSWORD=ASIGNAR_PRIVADAMENTE_EN_ESTE_ARCHIVO
DB_SSLMODE=verify-full
DB_SSLROOTCERT=C:/RUTA_PRIVADA/CA_VERIFICADA.crt
DB_MIGRATIONS_TABLE=force_backend.migrations
CACHE_STORE=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync
```

Los valores en mayúsculas son campos para completar, no credenciales suministradas. Esta configuración solo se utiliza en CLI de preparación; no arrancar HTTP con ella. El cache array permite preparar el runtime antes de que exista su caché compartida.

Asegurar que no haya un schema dump que Laravel pueda cargar por sorpresa. Se usa una ruta explícitamente **inexistente** y el archivo exacto de migración; comprobarlo antes:

```powershell
if (Test-Path '.runtime/no-schema-dump.sql') { throw 'La ruta que desactiva schema dump debe estar ausente' }
.\scripts\php.ps1 artisan config:clear --env=preparation
if ($LASTEXITCODE -ne 0) { throw 'No se pudo limpiar la configuración local' }
```

`config:clear` solo elimina caché local. Antes de cualquier comando siguiente confirmar en la sesión psql la identidad/esquema de destino, y que el archivo privado contiene la misma ruta TLS y cuenta. No usar config:show database: podría mostrar la contraseña.

Si `force_backend.migrations` **no existe**, crear únicamente el journal mediante Laravel:

```powershell
.\scripts\php.ps1 artisan migrate:install --database=pgsql --env=preparation --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Fallo al instalar el historial privado' }
```

Si existe, no ejecutar migrate:install encima: revisar que sea el journal propio de FORCÉ (id integer PK, migration varchar(255) NOT NULL, batch integer NOT NULL), su dueño, filas y ACL. Cualquier registro previo inesperado exige revisión; no reutilizar el historial de otra aplicación.

En psql, proteger/verificar el journal:

```sql
REVOKE ALL ON TABLE force_backend.migrations FROM PUBLIC, anon, authenticated;
SELECT column_name,data_type,is_nullable,column_default
FROM information_schema.columns WHERE table_schema='force_backend' AND table_name='migrations'
ORDER BY ordinal_position;
SELECT migration,batch FROM force_backend.migrations ORDER BY id;
```

En una primera instalación se esperan cero filas. El runtime no recibirá permisos sobre el journal ni su secuencia.

## 5. Simular y ejecutar solo la migración aprobada

**Advertencia precisa sobre Laravel 13:** `migrate --pretend` no es un comando absolutamente libre de escrituras si el journal no existe: MigrateCommand puede instalarlo antes de simular. Por eso se instaló/revisó por separado. El modo pretend imprime SQL; no ejecuta los guards PL/pgSQL ni demuestra que una estructura existente sea compatible.

```powershell
.\scripts\php.ps1 artisan migrate --database=pgsql --env=preparation --path=database/migrations/2026_10_23_000001_create_backend_runtime.php --schema-path=.runtime/no-schema-dump.sql --pretend --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Fallo en la simulación dirigida' }
```

Revisar que solo figuren el esquema/tablas privadas, sus validaciones y protección de acceso. Después, en la ventana de mantenimiento aprobada, ejecutar manualmente el mismo archivo sin pretend:

```powershell
.\scripts\php.ps1 artisan migrate --database=pgsql --env=preparation --path=database/migrations/2026_10_23_000001_create_backend_runtime.php --schema-path=.runtime/no-schema-dump.sql --force --no-interaction
if ($LASTEXITCODE -ne 0) { throw 'Fallo en la migración; detener la preparación' }
```

No añadir `--seed`, `--graceful`, otros paths ni omitir `--path`. No ejecutar migrate general, migrate:fresh, reset, refresh, rollback, db:wipe o tests/schema.sql. No ejecutar el cuerpo PHP/SQL manualmente y luego inventar una fila en migrations.

Laravel registra el nombre solo después de ejecutar correctamente `up()`. Verificar en psql:

```sql
SELECT migration,batch FROM force_backend.migrations
WHERE migration='2026_10_23_000001_create_backend_runtime';
SELECT to_regclass('force_backend.idempotency_keys'),to_regclass('force_backend.cache'),to_regclass('force_backend.cache_locks');
```

Debe haber exactamente **una fila** de migración y tres tablas. Una segunda ejecución dirigida es no-op si está registrada. Si el proceso se interrumpe después del commit DDL y antes de registrar, revisar y repetir el comando dirigido: `up()` valida las tablas existentes y conserva datos. No insertar el registro a mano. Si ya hay registro de una versión anterior pero la estructura no coincide, detenerse y preparar una migración incremental nueva; editar el archivo no vuelve a ejecutar una migración registrada.

## 6. Aplicar permisos con LOGIN todavía deshabilitado

Desde la sesión psql de la cuenta de mantenimiento:

```sql
\i database/sql/least-privilege.sql
```

Con ON_ERROR_STOP activo, cualquier guard aborta. El script usa BEGIN/COMMIT, lock_timeout de 5 s, statement_timeout de 30 s y un advisory lock transaccional compartido con la migración. No envolverlo en otro BEGIN desde psql ni ignorar errores. Si falla, `ROLLBACK` si la sesión sigue en transacción y detenerse: no continuar hacia la contraseña/LOGIN.

Verificación de atributos y dirección de membresías:

```sql
SELECT rolname,rolcanlogin,rolinherit,rolsuper,rolcreatedb,rolcreaterole,rolreplication,rolbypassrls
FROM pg_roles WHERE rolname='force_api';
SELECT granted.rolname AS granted_role,member.rolname AS member,m.admin_option,m.inherit_option,m.set_option
FROM pg_auth_members m JOIN pg_roles granted ON granted.oid=m.roleid JOIN pg_roles member ON member.oid=m.member
WHERE granted.rolname='force_api' OR member.rolname='force_api';
```

Todos los atributos booleanos listados deben ser false. No debe existir fila con **member=force_api**. Puede existir **granted_role=force_api, member=postgres/cuenta_de_mantenimiento** por el ADMIN automático al creador; la dirección inversa está prohibida. Los campos INHERIT/SET de ese grant administrativo deben revisarse; no autorizan al runtime a ser postgres. Las policies administrativas preexistentes conservan su nombre/definición; el script solo reemplaza sus propias policies `force_api_*` y habilita RLS.

El script deliberadamente rechaza un rol ya LOGIN. Para una futura reaplicación: ventana de mantenimiento, impedir nuevos accesos con NOLOGIN y drenar conexiones existentes por el procedimiento de operación aprobado; no basta cambiar NOLOGIN para desconectar sesiones activas. No borrar/recrear roles o revocar grants administrados a ciegas para superar un guard.

## 7. Contraseña privada y activación de LOGIN

En psql, **después** de confirmar las comprobaciones anteriores:

```sql
SET password_encryption = 'scram-sha-256';
\password force_api
```

psql solicita dos veces una contraseña fuerte generada en un gestor. `\password` evita colocarla en texto plano en SQL/historial/log de sentencias. No usar `CREATE USER ... PASSWORD '...'`, no pasar la contraseña por URI y no subirla al repositorio. No hace falta otro usuario que herede de force_api: el propio rol pasa a ser el login de conexión.

Solo después de asignarla:

```sql
ALTER ROLE force_api LOGIN;
SELECT rolname,rolcanlogin FROM pg_roles WHERE rolname='force_api';
```

El único cambio de atributos esperado es rolcanlogin=true. No conceder BYPASSRLS, permisos de migración ni membresías para resolver problemas de conexión.

## 8. Probar el login real y configurar Laravel PDO

En una terminal nueva, con password prompt y sin credenciales en argumentos, probar primero la ruta que vaya a usar Laravel. Para directa usar usuario force_api. Para Shared Session Pooler usar **force_api.nnhfynhgyikaimconqwr**, host exacto del panel y puerto 5432. En ambos casos `current_user` debe resultar **force_api** (el sufijo es enrutamiento del pooler, no otro rol PostgreSQL).

```sql
\conninfo
SELECT current_database(),current_user,session_user;
SHOW search_path;
SELECT has_column_privilege(current_user,'public.demo_orders','status','UPDATE') AS can_update_status,
       has_column_privilege(current_user,'public.demo_orders','subtotal','UPDATE') AS can_update_subtotal,
       has_table_privilege(current_user,'public.demo_orders','DELETE') AS can_delete_order,
       has_table_privilege(current_user,'force_backend.idempotency_keys','DELETE') AS can_delete_key,
       has_table_privilege(current_user,'force_backend.migrations','SELECT') AS can_read_journal;
PREPARE force_runtime_probe(text) AS SELECT $1::text AS probe,current_user;
EXECUTE force_runtime_probe('session-prepared-ok');
DEALLOCATE force_runtime_probe;
```

Esperado: true, false, false, false, false. Son consultas y un prepared statement, sin pedido ni cambio comercial. En conexión directa `pg_stat_ssl` puede confirmar la sesión PostgreSQL; detrás del pooler describe el tramo pooler→PostgreSQL, no prueba por sí solo el TLS del cliente al pooler. La verificación de hostname/CA debe hacerse desde el cliente elegido y no inferirse solo de esa vista.

Configurar luego el entorno privado **runtime**, no `.env.preparation`:

```dotenv
APP_ENV=production
APP_DEBUG=false
DB_CONNECTION=pgsql
DB_URL=
DB_HOST=HOST_REAL_ELEGIDO
DB_PORT=5432
DB_DATABASE=postgres
DB_USERNAME=force_api_O_force_api.nnhfynhgyikaimconqwr_SEGUN_RUTA
DB_PASSWORD=ASIGNAR_PRIVADAMENTE
DB_SSLMODE=verify-full
DB_SSLROOTCERT=C:/RUTA_PRIVADA/CA_VERIFICADA.crt
DB_MIGRATIONS_TABLE=force_backend.migrations
CACHE_STORE=database
DB_CACHE_TABLE=force_backend.cache
DB_CACHE_LOCK_TABLE=force_backend.cache_locks
```

No activar config:cache con la cuenta de mantenimiento: esa caché contiene la configuración resuelta y secretos. Cerrar las sesiones de mantenimiento, retirar la copia privada `.env.preparation` de acuerdo con la política de secretos, limpiar caché local y reconstruirla únicamente con el entorno runtime correcto.

Laravel 13.38 usa PDO con ATTR_EMULATE_PREPARES=false por defecto y PostgresConnector transmite sslmode/sslrootcert al DSN. `config/database.php` mantiene search_path=public y los nombres runtime están calificados con force_backend. Directa y Session Pooler son compatibles con ese diseño.

Ejecutar la comprobación PDO de solo lectura con el entorno runtime real antes de habilitar tráfico:

```powershell
.\scripts\php.ps1 scripts/verify-runtime.php
if ($LASTEXITCODE -ne 0) { throw 'La conexión PDO runtime no quedó verificada' }
```

El comando exige APP_ENV=production, la ruta directa de Force.sv o un Session Pooler con sufijo del proyecto, rol runtime, base postgres, puerto 5432, verify-full y CA legible antes de abrir PDO. Comprueba current_user/base y un SELECT parametrizado con prepared statements nativos. La salida esperada tiene verified=true, database=postgres, role=force_api, probe=pdo-parameter-ok y native_prepares=true; exit 0. Ante error devuelve exit 1 sin mensaje PDO ni secretos. No ejecutarlo con --env=preparation ni con credenciales owner.

No usar config:show con credenciales ni iniciar pruebas automáticas contra esta base. La contraseña se almacena como valor dotenv privado correctamente entrecomillado, no percent-encoded (la codificación URL solo aplica si se eligiera una URI; esta guía usa campos separados).
## 9. Comprobar conservación y cerrar

En la sesión de mantenimiento, o reconectándola con la misma cuenta y TLS:

```sql
\o .runtime/public-after.txt
\i database/sql/public-data-fingerprint.sql
\o
SELECT count(*)=1 AND bool_and(user_id=:'authorized_admin_uuid'::uuid) AS authorized_admin_matches
FROM public.admin_users;
```

Si se reconectó, volver a introducir authorized_admin_uuid con `\prompt`. En PowerShell:

```powershell
$prepDifference = Compare-Object (Get-Content .runtime/public-before.txt) (Get-Content .runtime/public-after.txt)
if ($prepDifference) { throw 'Los datos públicos cambiaron: detener y revisar' }
```

Los cinco hashes y conteos deben coincidir, incluidos los 10 productos, 96 variantes y administrador autorizado. Confirmar además que force_backend no figure entre los esquemas expuestos de Data API. Guardar fecha, hashes, nombre/batch de migración, versión de PostgreSQL, atributos y resultado de conexión; no tokens ni contraseñas. La caché operativa podrá escribir contadores cuando se prueben endpoints; esta preparación no crea pedidos DEMO ni prueba pagos.

## 10. Retención futura de idempotencia

**Contrato actual: conservar las claves indefinidamente.** No hay tarea de limpieza, TTL ni DELETE/UPDATE para force_api en idempotency_keys. Borrar una fila permitiría que la misma clave antigua volviera a crear un pedido; no es un cambio de mantenimiento inocuo. Las FKs actuales también impiden borrar el pedido o administrador referenciados: no usar CASCADE para purgar historial.

Antes de introducir retención, medir crecimiento, antigüedad, volumen de replay y necesidades de privacidad/respaldo. Definir por separado la retención de PII y la garantía de unicidad. Una futura migración/contrato deberá conservar tombstones duraderos `(admin_id,key,payload_hash,resultado)` o adoptar claves emitidas por el servidor con una ventana verificable y rechazo explícito de reintentos antiguos. Con UUID aleatorios de cliente, una clave borrada no se puede distinguir de una nueva solo por su valor: borrar por created_at no preserva la garantía actual.

Cualquier eliminación/archivo futuro requiere aprobación del contrato, estrategia para referencias y respuesta de replay, pruebas de concurrencia y reintentos tardíos, lotes acotados, índices revisados y una cuenta de mantenimiento separada. No dar permiso DELETE al runtime ni añadir cron/TTL como parte de esta primera preparación. Cache/cache_locks sí tienen expiración operativa; no confundirlas con las claves de idempotencia.

## Evidencia local de esta revisión

Los tests nuevos demostraron 11 fallos esperados antes del endurecimiento. Después, los casos de SQL/migración/rol restringido pasaron; se añadieron verificaciones de creación nueva, permisos PUBLIC/delegación, registro único de Laravel y propietario no superusuario CREATEROLE. Los tests usan únicamente 127.0.0.1:55439, force_backend_test, dentro de transacciones que revierten datos y roles. El fixture conserva 10 productos, 96 variantes, el administrador y una clave persistente tras dos preparaciones. No se repitieron las pruebas de API/concurrencia no afectadas, aprobadas en la fase anterior.

La lectura remota solo confirma versión y conteos; **no es validación de ejecución real** del nuevo DDL, LOGIN, contraseña, TLS/PDO o Session Pooler. Eso corresponde a los pasos manuales anteriores.

## Documentación oficial consultada

- [PostgreSQL 17: atributos y grant automático al creador](https://www.postgresql.org/docs/17/role-attributes.html).
- [PostgreSQL: membresías y SET/INHERIT](https://www.postgresql.org/docs/current/role-membership.html), [pg_auth_members](https://www.postgresql.org/docs/current/catalog-pg-auth-members.html).
- [PostgreSQL: TLS y verify-full](https://www.postgresql.org/docs/current/libpq-ssl.html), [psql y password](https://www.postgresql.org/docs/17/app-psql.html).
- [Laravel 13: migraciones](https://laravel.com/docs/13.x/migrations), contrastado con MigrateCommand, DatabaseMigrationRepository y PostgresConnector instalados en 13.38.0.
- [Supabase: conexiones, roles personalizados, Session Pooler y TLS](https://supabase.com/docs/guides/database/connecting-to-postgres), [roles PostgreSQL](https://supabase.com/docs/guides/database/postgres/roles), [psql](https://supabase.com/docs/guides/database/psql).

Se usaron security-best-practices, code-review y verification-before-completion. La primera no trae una referencia específica de PHP/Laravel: los detalles de plataforma se contrastaron con la documentación oficial y el framework instalado.


Resultado final acotado: `scripts/php.ps1 vendor/bin/phpunit --filter 'RuntimePreparationTest|PrivilegesTest' --no-coverage` → **23 pruebas, 204 aserciones, sin fallos**. Pint PSR-12 pasó en los PHP cambiados. El caso UNLOGGED falló antes de añadir su guard y pasó después. Las pruebas se ejecutaron en PostgreSQL local 18.6; el SQL usa catálogos/funciones disponibles en PostgreSQL 17, versión remota observada 17.11. No se afirma ejecución DDL remota ni login real validado.

El comando PDO pasó lint y rechazó el entorno testing antes de abrir conexión, como se esperaba. El script de huellas devolvió cinco conteos/hashes SHA-256 en una ejecución local de solo lectura; los roles de fixture quedaron revertidos (conteo residual cero).

