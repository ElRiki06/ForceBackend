# FORCÉ Backend — Etapa 10A

> **Preparación 11.0 vigente:** Docker usa PHP 8.5.12 y Composer 2.11.1. Ver [entorno reproducible](../docs/TOOLCHAIN_11_0.md) y [cierre local](../docs/PREPRODUCTION_CLOSURE_11_0.md). Las versiones Windows descritas abajo no se actualizaron globalmente.

> **Actualización 10C.1:** API local de clientes registrados preparada. Ver [contrato de clientes](docs/CUSTOMER_AUTH_AND_CHECKOUT.md), [arquitectura backend](docs/ARCHITECTURE.md) y [despliegue manual pendiente](docs/CUSTOMER_CHECKOUT_DEPLOYMENT.md). Las instrucciones de preparación inicial siguientes son históricas; no reaplicar `least-privilege.sql` tras la ampliación de clientes. El cierre real de F-03 está en docs/F03_FINAL_REPORT.md. Ninguna nueva migración/grant de 10C.1 se ha aplicado en Supabase remoto.

API REST JSON independiente: Laravel 13, PHP 8.5 y PostgreSQL. Next.js no se modifica ni se conecta en esta etapa. Todos los pedidos y métricas son DEMO; no hay pagos, reserva de stock ni acceso anónimo a pedidos.

## Instalación en Windows

PHP usado: `C:\php\php.exe` 8.5.11; Composer 2.10.3. Laravel 13 exige PHP >=8.3; este lockfile se resolvió y probó con PHP 8.5. El código requiere PDO PostgreSQL, BCMath, OpenSSL, cURL, mbstring, fileinfo, DOM/XML y ZIP para Composer. No se instalaron Sanctum, Breeze, Boost ni autenticación propia. La instrucción genérica del skeleton para Boost no se aplica: el usuario pidió evitar paquetes innecesarios.

Desde `backend/`:

```powershell
php -v
composer --version
.\scripts\prepare-php.ps1
.\scripts\php.ps1 -m
.\scripts\php.ps1 C:\ProgramData\ComposerSetup\bin\composer.phar install
Copy-Item .env.example .env
.\scripts\php.ps1 artisan key:generate
```

`prepare-php.ps1` copia la configuración PHP activa a `.runtime/php.ini` y habilita extensiones disponibles sin cambiar la instalación global. `.runtime/`, `.env*` y vendor están excluidos del repositorio. Revisar rutas si PHP/Composer están instalados en otra ubicación. Alternativamente activar las extensiones en el PHP del servidor y utilizar `php`/`composer` normalmente.

**Nunca ejecutar** migrate:fresh, migrate:reset, db:wipe ni el esquema de tests sobre Supabase. No hay migraciones estándar de usuarios, sesiones, jobs o catálogo. Composer no ejecuta migraciones ni comandos npm.

## Supabase y conexión PDO

Proyecto: Force.sv (`nnhfynhgyikaimconqwr`). El esquema real fue inspeccionado por consultas de solo lectura el 23-10-2026: 10 productos, 96 variantes, 95 activas, 0 pedidos. `docs/schema-baseline.json` documenta columnas, tipos, defaults, restricciones y claves existentes. No se ha aplicado DDL/DML remoto.

1. Obtener host, puerto y usuario de **Connect** en Supabase. Obtener una clave **publishable** en API Keys; no es necesaria una service_role ni el JWT secret.
2. Crear/revisar el rol dedicado mediante `database/sql/least-privilege.sql` después de preparar el esquema privado. Asignar contraseña interactivamente con `\password force_api` en psql y habilitar LOGIN; nunca guardar la contraseña en SQL o Git.
3. Conexión directa: `db.nnhfynhgyikaimconqwr.supabase.co:5432`, base `postgres`, usuario `force_api`; requiere conectividad IPv6 o la opción IPv4 correspondiente.
4. Si no hay IPv6, copiar exactamente la conexión **Session Pooler** del dashboard (puerto 5432 y usuario con sufijo de proyecto según Supabase). Comprobar soporte del rol personalizado con el pooler. No usar Transaction Pooler/puerto 6543 como conexión Eloquent por defecto.
5. `DB_SSLMODE=verify-full`, `DB_SSLROOTCERT` con ruta al certificado CA descargado desde Supabase. No desactivar validación TLS. PDO mantiene sentencias preparadas normales con conexión directa/Session.
6. `SUPABASE_URL=https://nnhfynhgyikaimconqwr.supabase.co` y `SUPABASE_PUBLISHABLE_KEY` en el entorno privado del backend.

### Preparación manual de base remota (pendiente)

Seguir exclusivamente [FIRST_RUNTIME_PREPARATION.md](docs/FIRST_RUNTIME_PREPARATION.md): explica preflight, TLS, hashes de datos antes/después, creación del journal privado `force_backend.migrations`, migración limitada al archivo exacto por `--path`, SQL de permisos, contraseña interactiva y activación de LOGIN. `DB_MIGRATIONS_TABLE` permite seleccionar el journal privado sin reutilizar historiales ajenos.

No ejecutar `migrate` general ni usar `--pretend` como garantía de cero escrituras: Laravel puede instalar el journal antes de simular si no existe. La guía separa esos pasos y desactiva expresamente la carga automática de schema dumps. Si hay estructuras/roles incompatibles, los guards abortan; no se borran tablas ni claves para forzar la preparación.

La primera ejecución remota sigue pendiente. La migración comprueba tablas privadas existentes y conserva datos; `least-privilege.sql` rechaza membresías, propiedad de objetos y permisos efectivos inesperados de `force_api`. No se recrean las cinco tablas públicas.

El rol runtime: SELECT de catálogo y administradores; SELECT/INSERT de pedidos y artículos; UPDATE exclusivamente de estados/updated_at; SELECT/INSERT de idempotencia; CRUD de caché. No puede editar precios, catálogo, administradores ni borrar pedidos. RLS se habilita y las políticas del rol dedicado no dependen de auth.uid(). Las políticas previas de Supabase permanecen; se revoca INSERT de pedidos/artículos a anon/authenticated. Mantener `force_backend` fuera de los esquemas expuestos por Data API. No habilitar inserción pública directa posteriormente.

## Arranque

```powershell
.\scripts\php.ps1 artisan serve --host=127.0.0.1 --port=8000
.\scripts\php.ps1 artisan route:list --path=api
```

Configurar primero conexión, migración y permisos: el rate limiter usa caché PostgreSQL compartida por defecto. El health comprueba el servicio, no revela credenciales ni confirma todas las dependencias. CORS acepta solo los orígenes de `CORS_ALLOWED_ORIGINS`, separados por comas, sin wildcard; defaults localhost:3000/3001. Agregar los dominios reales antes del despliegue.

## Identidad y autorización

El cliente inicia sesión exclusivamente con Supabase Auth y envía su **access token** mediante Authorization Bearer. Laravel consulta `GET /auth/v1/user` por HTTPS, con timeout y sin redirecciones; Supabase valida legitimidad/firma del token. Solo tras esa validación se comprueban sub, exp, iss, aud y nbf contra el proyecto. Se rechazan usuarios anónimos. La identidad debe existir en `public.admin_users`; user_metadata no participa en autorización.

No se crean contraseñas, sesiones propias ni una tabla users. 401: token ausente/inválido; 403: identidad válida sin administrador; 503: proveedor no configurado/disponible. No se necesitan tokens privilegiados para esta comprobación. Los tests simulan la respuesta HTTPS del proveedor: no constituyen una sesión real contra Supabase.

## Contrato y ejemplos

Prefijo `/api/v1`; respuestas exitosas `data`, listados `meta`, fallos `error.code/message`, validaciones `error.fields`. Importes decimales USD son **strings**, no floats. Campos inesperados y precios enviados por el cliente son rechazados.

| Método | Ruta | Acceso |
|---|---|---|
| GET | /health | Público limitado |
| GET | /admin/me | Admin |
| GET | /admin/dashboard | Admin |
| GET | /admin/orders | Admin |
| GET | /admin/orders/{uuid} | Admin |
| PATCH | /admin/orders/{uuid}/status | Admin |
| PATCH | /admin/orders/{uuid}/payment-status | Admin |
| POST | /demo-orders | Admin, sin acceso público |

Con un access token local en `$env:FORCE_ACCESS_TOKEN` (no copiarlo en archivos ni capturas):

```powershell
$headers=@{ Authorization="Bearer $env:FORCE_ACCESS_TOKEN"; Accept='application/json' }
Invoke-RestMethod http://127.0.0.1:8000/api/v1/health
Invoke-RestMethod http://127.0.0.1:8000/api/v1/admin/me -Headers $headers
Invoke-RestMethod http://127.0.0.1:8000/api/v1/admin/dashboard -Headers $headers
Invoke-RestMethod 'http://127.0.0.1:8000/api/v1/admin/orders?status=new&per_page=20&sort=-created_at' -Headers $headers
Invoke-RestMethod 'http://127.0.0.1:8000/api/v1/admin/orders/ORDER_UUID' -Headers $headers
Invoke-RestMethod 'http://127.0.0.1:8000/api/v1/admin/orders/ORDER_UUID/status' -Method Patch -Headers $headers -ContentType application/json -Body '{"status":"contacted"}'
Invoke-RestMethod 'http://127.0.0.1:8000/api/v1/admin/orders/ORDER_UUID/payment-status' -Method Patch -Headers $headers -ContentType application/json -Body '{"payment_status":"pending"}'
```

POST `/demo-orders` (usar product_id/variant_id **reales del catálogo PostgreSQL**; el siguiente par es ilustrativo, no asumir que su ID coincide con Next.js):

```json
{
  "idempotency_key": "eaf36a27-709d-4d1d-a1a9-456723e29a01",
  "contact": {"name":"Persona de ejemplo","email":"persona@example.com"},
  "delivery": {"department":"San Salvador","municipality":"San Salvador Centro","address":"Dirección ficticia 123","notes":null},
  "items": [{"product_id":"martina","variant_id":"REEMPLAZAR_POR_VARIANTE_REAL","quantity":2}]
}
```

Guardar este ejemplo sin secretos en un archivo temporal y enviarlo con Invoke-RestMethod -Method Post -ContentType application/json -Body (Get-Content -Raw archivo.json). Los emails se restringen a example.com/org/net; los demás datos deben ser ficticios. El backend persiste estos campos en las tablas DEMO solo cuando se invoca el endpoint autorizado, a diferencia del checkout local de Next.js, aún desconectado.

Límites: 32 KiB, 1–50 líneas, 1–99 unidades por combinación única, UUID para idempotencia, nombres <=120, correo <=254, dirección/notas <=500. Producto y variante deben estar activos y pertenecer entre sí. No se aceptan precios, nombres comerciales, estados ni subtotal del cliente. Datos geográficos se validan por longitud en 10A; no se afirma validación territorial exhaustiva.

Primera creación 201. Repetición de la misma clave y contenido por el mismo administrador 200, `meta.replayed=true`, misma referencia. Otro contenido con la misma clave 409. Orden de claves JSON y de artículos no cambia el fingerprint. Omitir notes y enviar notes:null son cuerpos distintos. Conservar la clave hasta obtener respuesta; no generar otra clave al reintentar por timeout. La referencia DEMO, fotos no incluidas, subtotal y snapshots vienen del servidor. Envío: `{ "status":"pending_confirmation", "amount":null }`; no se devuelve un total final.

Listado: filtros status/payment_status, prefijo reference `DEMO-...`, sort `created_at|-created_at|subtotal|-subtotal`, per_page 1–100, page 1–10000. No se aceptan columnas o SQL arbitrarios. Estados comerciales: new → contacted → confirmed → shipped → delivered; cancelación desde new/contacted/confirmed. Delivered/cancelled terminales; repetir el estado actual es seguro. Pago independiente: unverified → pending → verified, sin retrocesos; verified es solo una marca administrativa DEMO y no confirma un cobro real.

Errores: 400 JSON malformado, 401 sesión, 403 permiso, 404 inexistente, 409 conflicto, 413 tamaño, 415 Content-Type, 422 validación, 429 límite, 500 error genérico, 503 dependencia indisponible. Respuestas sin trazas ni SQL. Los logs registran clase de excepción, sin mensaje/bindings/body/token. No activar listeners de consultas ni logs de cuerpos HTTP en producción.

## Pruebas aisladas

No usar las credenciales del proyecto remoto. `phpunit.xml` fuerza PostgreSQL 127.0.0.1:55439, base `force_backend_test`, usuario `force_test`, SSL disable solo en esa conexión local. Las pruebas comprueban el destino antes de modificar datos y no emplean RefreshDatabase ni migraciones destructivas.

```powershell
# Una sola vez; PostgreSQL 18 instalado localmente. Cluster independiente, no el servicio habitual.
& 'C:\Program Files\PostgreSQL\18\bin\initdb.exe' -D .runtime/pgdata -U force_test --auth=trust --encoding=UTF8 --locale=C
# Arrancar oculto con pg_ctl; escuchar EXCLUSIVAMENTE 127.0.0.1:55439.
Start-Process 'C:\Program Files\PostgreSQL\18\bin\pg_ctl.exe' -WindowStyle Hidden -ArgumentList '-D .runtime/pgdata -l .runtime/postgres.log -o "-h 127.0.0.1 -p 55439" start'
& 'C:\Program Files\PostgreSQL\18\bin\createdb.exe' -h 127.0.0.1 -p 55439 -U force_test force_backend_test
& 'C:\Program Files\PostgreSQL\18\bin\psql.exe' -h 127.0.0.1 -p 55439 -U force_test -d force_backend_test -v ON_ERROR_STOP=1 -f tests/schema.sql
Copy-Item .env.testing.example .env.testing
.\scripts\php.ps1 artisan migrate --env=testing
.\scripts\php.ps1 vendor/bin/phpunit
.\scripts\php.ps1 vendor/bin/pint --test --preset psr12
```

`tests/schema.sql` es una réplica de las cinco tablas inspeccionadas, para pruebas únicamente. Añade auth.users mínimo local, nunca un usuario Laravel de producción. Las pruebas de permisos crean roles NOLOGIN dentro de una transacción y revierten sus cambios; el usuario de testing es propietario del cluster aislado. Las pruebas de concurrencia arrancan dos procesos PHP sincronizados, verifican una sola inserción y limpian solo sus fixtures. La prueba de rollback provoca un fallo PostgreSQL después de insertar el encabezado; comprueba que no quedan artículos, pedidos o claves parciales.

## Despliegue futuro api.force.sv

PHP-FPM con extensiones y versión compatibles con composer.lock, document root `public/`, HTTPS, APP_ENV=production, APP_DEBUG=false, APP_KEY privado, PDO SSL verify-full con CA, DB runtime dedicado y CORS exacto para frontend/Studio. El arranque rechaza debug/caché no compartida/TLS débil en producción. Configurar proxy de confianza por IP real antes de desplegar detrás de un balanceador; no confiar indiscriminadamente en X-Forwarded-For. Deshabilitar body/request logging en proxy/APM y no registrar Authorization.

`composer install --no-dev --optimize-autoloader`, `php artisan config:cache`, `php artisan route:cache`. No ejecutar migraciones con credenciales runtime. Limitar conexiones/workers según plan Supabase; no hay jobs periódicos, colas externas ni servicios pagos añadidos. Antes de acceso público: protección antiautomatización y límites persistentes diseñados para ese caso; mantener middleware admin hasta entonces. Integración Next.js en 10B/10C, no en esta etapa.

Referencias oficiales: [Laravel 13](https://laravel.com/docs/13.x/releases), [routing](https://laravel.com/docs/13.x/routing), [errores](https://laravel.com/docs/13.x/errors), [Supabase JWT](https://supabase.com/docs/guides/auth/jwts), [getUser](https://supabase.com/docs/reference/javascript/auth-getuser), [conexión PostgreSQL](https://supabase.com/docs/guides/database/connecting-to-postgres), [privilegios de SELECT FOR SHARE](https://www.postgresql.org/docs/current/sql-select.html).


