# FORCÉ — Contrato de clientes y checkout DEMO (10C.1)

Implementación backend local. El frontend público todavía utiliza su adaptador mock: este documento prepara 10C.2, no acredita una compra enviada desde Next.js ni un despliegue remoto.

## Identidad, confirmación y recuperación

Supabase Auth es el único proveedor: registro, contraseña, confirmación de email, login, refresh, recuperación y logout. Laravel no recibe contraseñas ni emite sesiones. Cada llamada comercial utiliza `Authorization: Bearer <access-token>` por HTTPS en despliegue.

Laravel consulta `/auth/v1/user` con clave publicable, valida respuesta auténtica y sub/emisor/audiencia/exp/nbf del token. No confía en `user_metadata`. Clientes requieren `is_anonymous=false`, email válido y `email_confirmed_at` confiable, válido y no futuro. Una cuenta eliminada o bloqueada informada por Auth es rechazada; una caída del proveedor devuelve 503. El código actual del proveedor rechaza usuarios bloqueados en su middleware; comprobar la versión y el comportamiento del proyecto en la integración real, sin sustituirlo por mocks.

Confirmar email debe estar habilitado en Supabase antes del registro público. Si se deshabilita, Auth puede confirmar implícitamente emails: Laravel no puede reconstruir una verificación que el proveedor declaró completa. No se cambia esa opción automáticamente.

Flujo recuperable para 10C.2:

1. Explorar y conservar carrito sin sesión.
2. `supabase.auth.signUp({email,password,...})`. No asumir que devuelve sesión: con confirmación habilitada puede devolver usuario sin sesión.
3. Mostrar confirmación pendiente; no llamar a PUT /me ni crear cuentas/perfiles desde datos de checkout sin sesión.
4. Confirmar mediante enlace/OTP autorizado e iniciar/recuperar sesión con Supabase. Mantener redirect URLs exactas y compatibles con exportación estática.
5. GET /customer/me. Un perfil inexistente es recuperable: `profile:null`, `profile_complete:false`.
6. PUT /me crea/completa el perfil propio. El teléfono puede faltar en este punto.
7. Exigir teléfono E.164 antes del pedido. PATCH /me permite completarlo; no reenviar nombre/email/teléfono como autoridad en el pedido.
8. Resolver entrega y enviar el carrito con UUID de idempotencia. Un fallo previo a creación no consume esa clave. Conservar la misma clave/cuerpo durante reintentos; 409 significa que esa clave ya representa otro contenido.
9. Después de un 401, renovar sesión con Supabase o solicitar login; no convertirlo en pedido anónimo. Un 403 `email_not_verified` requiere confirmación. No regenerar la intención de pedido solo por un refresh de token.

Las pruebas locales simulan las respuestas de Auth en las transiciones anteriores. No ejecutan signUp ni correos reales.

## Sesión compartida con Studio

Priorizar en 10C.2 **un cliente Supabase compartido y una sesión por origen**. Ser cliente/administrador es autorización de Laravel, no una sesión de distinto tipo. Una misma identidad puede tener perfil y pertenecer a admin_users. Crear un perfil nunca crea un administrador.

Actualmente Studio crea su singleton en `frontend/features/studio/supabase.ts` con `storageKey=force-studio-auth`. No se modificó ese archivo. En 10C.2 se deberá extraer a infraestructura compartida y elegir una clave única compatible, documentando la transición para no provocar logouts inesperados; no mantener dos clientes compitiendo por refresh sobre la misma sesión. Dos personas distintas simultáneas en el mismo navegador necesitan perfiles/contextos aislados. No se exige crear dos sistemas de sesión para separar permisos.

Laravel valida el access token en cada solicitud. El refresh token queda en el cliente Supabase, nunca se envía a Laravel. La revocación de JWT no se presume inmediata tras todo logout; verificar la semántica real de Auth y sus sesiones en el despliegue.

## Persistencia y privacidad

| Tabla/campo | Contrato |
|---|---|
| public.customer_profiles | PK user_id UUID → auth.users(id), nombre 2–120, teléfono opcional E.164, timestamps. No email duplicado, roles, contraseñas ni JSON libre. |
| public.customer_addresses | UUID servidor, propietario FK a perfil, etiqueta ≤60, departamento/municipio 2–100, dirección 3–500, notas ≤500, boolean default, timestamps. |
| public.demo_orders.customer_id | Nullable para históricos y flujo administrativo. Obligatorio desde el servicio de clientes, nunca desde JSON. FK RESTRICT a perfil. |
| public.demo_orders.customer_phone | Nullable en históricos/admin. Obligatorio en pedidos cliente, copia del teléfono válido del perfil. CHECK PostgreSQL respalda formato y presencia con propietario. |
| force_backend.customer_idempotency_keys | PK(customer_id,key UUID), SHA-256, FK compuesta(order_id,customer_id), created_at. Mantiene correspondencia clave/pedido/propietario. |

Teléfono: `+` seguido de 8–15 dígitos, primer dígito no cero (`^\+[1-9][0-9]{7,14}$`). Ejemplo ficticio: `+50370000000`. No se interpreta como prueba de propiedad ni se valida por SMS. Se permiten perfiles sin teléfono y PATCH phone=null; un nuevo checkout requiere completarlo. La eliminación posterior del teléfono no altera pedidos ya registrados ni impide su replay autenticado.

Como máximo una dirección predeterminada por propietario: índice UNIQUE parcial y bloqueo del perfil durante todas las escrituras de direcciones. Cero predeterminadas es válido. Crear/editar a true desmarca las otras de forma atómica. Eliminar la predeterminada no selecciona otra automáticamente. Máximo 20 direcciones por perfil.

Los pedidos conservan snapshots de nombre, email verificado, teléfono y entrega. Cambios posteriores de perfil o dirección no modifican esos campos históricos. El departamento/municipio se valida como texto acotado; no se afirma validación contra un padrón oficial. La lista demostrativa del frontend no es una fuente geográfica oficial.

No hay DELETE de perfil/cuenta en esta etapa. Las FK RESTRICT evitan borrados operativos por cascada desde Auth. Para futura eliminación de cuenta se requiere procedimiento revisado: revocar acceso/sesiones, revisar obligaciones de conservación, anonimizar snapshots con trazabilidad y decidir desvinculación/tombstones de idempotencia. No se concede ese poder al rol HTTP. Los plazos de conservación de datos personales requieren aprobación del propietario antes del despliegue público.

Retención inicial de claves: sin borrado automático ni TTL. Eliminar una clave puede permitir duplicar un pedido antiguo. Revisar ventana de replay y rechazo de claves retiradas antes de cualquier limpieza. No crear cron, cuotas de recursos externas ni servicios de pago.

## Endpoints

Prefijo `/api/v1/customer`. Solo identidad auténtica, no anónima y con email confirmado. Perfil incompleto puede recuperarse desde /me; no necesita admin_users.

| Método | Ruta | Resultado |
|---|---|---|
| GET | /me | 200 identidad mínima y perfil propio o null. |
| PUT | /me | 200 crea/reemplaza idempotentemente nombre/teléfono. Nombre requerido; omitir teléfono lo deja null. |
| PATCH | /me | 200 actualiza campos presentes; 404 si perfil inexistente. |
| GET | /addresses | 200 lista propia; 409 si no existe perfil. |
| POST | /addresses | 201 dirección propia; no cambia pedidos. |
| PATCH | /addresses/{uuid} | 200 actualización propia; ajena/inexistente →404. |
| DELETE | /addresses/{uuid} | 204 sin cuerpo; ajena/inexistente →404. No enviar cuerpo. |
| GET | /orders | 200 historial propio, paginado, incluso vacío si no hay perfil. |
| GET | /orders/{uuid} | 200 detalle propio con artículos; ajeno/inexistente →404. |
| POST | /orders | 201 nuevo, 200 replay, 409 clave con otro contenido. |

No existen operaciones cliente para modificar/cancelar pedidos ni sus estados. GET/PUT/PATCH de perfil no aceptan email, contraseña, roles o UUID de propietario. Campos desconocidos y anidados no permitidos son 422. PUT/PATCH/POST requieren un objeto JSON, no un array.

### Perfil

PUT /me:

```json
{"full_name":"Cliente de prueba","phone":"+50370000000"}
```

PATCH /me:

```json
{"phone":"+50371111111"}
```

Respuesta para GET/PUT/PATCH:

```json
{"data":{"user_id":"UUID-identidad","email":"cliente@example.com","email_verified":true,"profile_complete":true,"profile":{"full_name":"Cliente de prueba","phone":"+50370000000","created_at":"2026-10-28T00:00:00.000000Z","updated_at":"2026-10-28T00:00:00.000000Z"}}}
```

Sin perfil: mismos datos de identidad, `profile:null`, `profile_complete:false`. Un PUT idéntico conserva el perfil sin duplicarlo y no actualiza su timestamp si no cambia ningún campo.

### Direcciones

POST /addresses:

```json
{"label":"Casa","department":"San Salvador","municipality":"San Salvador Centro","address":"Dirección ficticia 123","notes":null,"is_default":true}
```

PATCH /addresses/{uuid}:

```json
{"label":"Trabajo","is_default":true}
```

Respuesta POST/PATCH (GET devuelve un array de estos objetos en data):

```json
{"data":{"id":"UUID-direccion","label":"Casa","department":"San Salvador","municipality":"San Salvador Centro","address":"Dirección ficticia 123","notes":null,"is_default":true,"created_at":"ISO-8601","updated_at":"ISO-8601"}}
```

DELETE no lleva cuerpo y responde 204. La dirección guardada nunca se usa por defecto sin selección explícita del checkout.

### Pedidos

POST /orders con entrega puntual:

```json
{"idempotency_key":"fbceaa73-a87c-441e-89c3-b994eedf0fb3","delivery":{"department":"San Salvador","municipality":"San Salvador Centro","address":"Dirección ficticia 123","notes":null},"items":[{"product_id":"ID-producto-real","variant_id":"ID-variante-real","quantity":2}]}
```

Con dirección propia guardada:

```json
{"idempotency_key":"737d47f4-6cf4-4e52-b380-a6219f54c078","address_id":"UUID-direccion-propia","items":[{"product_id":"ID-producto-real","variant_id":"ID-variante-real","quantity":2}]}
```

Se exige exactamente uno: address_id o delivery. No aceptar contact, customer_id, user_id, admin_id, phone, nombres/precios/estados/totales. Los identificadores de catálogo deben consultarse en la fuente de catálogo existente; los ejemplos no afirman existencia de productos concretos.

Entrega puntual no guarda direcciones. Para guardarla, el cliente realiza POST /addresses expresamente y después puede usar su UUID en checkout.

Artículos: array 1–50, pares producto/variante únicos, quantities enteras 1–99. Productos activos/DEMO y variantes activas pertenecientes al producto. Precios, nombres, tallas y colores salen de PostgreSQL; aritmética BCMath y line_total generado por PostgreSQL. No hay pagos, stock reservado ni envío confirmado.

Respuesta creación/replay:

```json
{"data":{"id":"UUID-pedido","reference":"DEMO-REFERENCIA","is_demo":true,"notice":"DEMO request. No real purchase, payment or inventory reservation.","contact":{"name":"Cliente de prueba","email":"cliente@example.com","phone":"+50370000000"},"delivery":{"department":"San Salvador","municipality":"San Salvador Centro","address":"Dirección ficticia 123","notes":null},"currency":"USD","subtotal":"64.20","shipping":{"status":"pending_confirmation","amount":null},"status":"new","payment_status":"unverified","created_at":"ISO-8601","updated_at":"ISO-8601","items":[{"id":"UUID-articulo","product_id":"ID-producto-real","product_name":"Nombre PostgreSQL","variant_id":"ID-variante-real","color":"Color PostgreSQL","shoe_size":"7","quantity":2,"unit_price":"32.10","line_total":"64.20"}]},"meta":{"is_demo":true,"replayed":false}}
```

GET /orders/{uuid} devuelve el mismo `data`, sin meta de replay. GET /orders acepta solo page≥1 y per_page 1–100, default20; orden created_at DESC e id ascendente. Responde `data:[...]`, `meta:{is_demo,page,per_page,total,last_page}`; listado omite items como el listado administrativo.

`contact.phone` es aditivo para pedidos con teléfono; históricos y pedidos administrativos sin teléfono conservan `contact.name/email`. Studio usa la misma demo_orders, Resources, filtros, dashboard y transiciones. No se modifican sus interfaces visuales.

## Idempotencia y transacciones

Clientes usan tabla separada; admin conserva tabla, FK, namespace, firma create(adminId,data) y hash anteriores. Igual UUID en dos propietarios o en admin/cliente no colisiona.

Canonización cliente: UUID en minúsculas, cantidades enteras, artículos ordenados por par, claves de objetos ordenadas recursivamente y delivery.notes omitido normalizado a null. El hash incluye la entrega puntual o el UUID de dirección solicitado, nunca valores mutables de perfil/Auth/catálogo. Mantener idéntico cuerpo de negocio en cada retry.

Advisory lock transaccional por propietario/clave y PK PostgreSQL; no basta SELECT previo. Se revisa la clave antes de resolver perfil/dirección/precio de una creación nueva. Mismo contenido devuelve snapshot original aunque dirección se haya borrado o precio/actividad/nombre/teléfono/email hayan cambiado. Un usuario debe continuar autenticado y con email confirmado para cualquier replay.

Solo creación nueva exige perfil completo y entrega propia disponible. Insertar cabecera, artículos y clave es una operación atómica. La FK compuesta protege correspondencia de propietario/pedido. Fallos revierten todo; no se borran claves para reintentar ni se crean pedidos parciales.

## Seguridad de acceso y abuso

RLS en las tres tablas nuevas y sin grants directos a PUBLIC/anon/authenticated. force_api mantiene sus atributos y recibe solo operaciones comerciales necesarias; no puede modificar propietario, importes, admin_users o catálogo, ni borrar pedidos/perfiles/claves. Sí puede borrar direcciones propias a través de la API. Los grants del rol compartido no separan identidades por sí solos: cada consulta Laravel filtra al propietario verificado. No utilizar auth.uid() como si PDO representara automáticamente al usuario.

`AuthenticatedThrottle` compone el middleware nativo para conservar los límites después de establecer identidad. Laravel prioriza el throttle estándar antes de middleware propio: utilizarlo para todos los límites dejaría vacía la clave por usuario. La prueba local entre cuentas detectó y corrigió ese orden tanto en clientes como en administradores.

- Identidad: 30/min por IP antes de Auth, compartido con API administrativa.
- Cliente: 120/min por UUID.
- Checkout: 10/min por UUID y 20/min por IP; reintentos también cuentan.
- Cuerpo JSON máximo32768 bytes; JSON inválido400, tipo415, campos422, límite429 con Retry-After.
- Persistencia de límites/caché PostgreSQL compartida en producción; sin timers de limpieza nuevos.
- CORS permite solo orígenes configurados, GET/POST/PUT/PATCH/DELETE/OPTIONS y bearer, sin cookies. CORS no sustituye autenticación.
- Configurar proxies confiables en despliegue; no aceptar X-Forwarded-For arbitrario para evadir límites. Guard de producción sigue exigiendo debug=false, cache database y TLS verify-full.
- Logs de aplicación solo clasifican tipo de excepción; no registrar tokens, SQL/bindings, cuerpos o respuestas de Auth. Revisar también logs del proxy antes de producción.

Errores comerciales:

```json
{"error":{"code":"email_not_verified","message":"Confirmed email required."}}
```

403 anterior; 409 perfil insuficiente:

```json
{"error":{"code":"profile_required","message":"Complete your profile with a valid contact phone before checkout."}}
```

Validaciones422 conservan `error.code=validation_failed`, message y fields. Otros errores conservan `http_401`, `http_404`, `http_409`, `http_429`, `http_503`, etc. con request_id. Los mensajes genéricos administrativos existentes se mantienen para compatibilidad; los clientes no requieren privilegios administrativos.

## Variables y herramientas

Sin nuevas credenciales. Reutilizar SUPABASE_URL, SUPABASE_PUBLISHABLE_KEY, APP_ENV, APP_DEBUG, CORS_ALLOWED_ORIGINS, CACHE_STORE, DB_* y DB_MIGRATIONS_TABLE. Nunca service_role/postgres como usuario HTTP. PDO sigue conexión directa o Session Pooler con hostname y CA comprobados, sslmode=verify-full en producción.

`.env.testing` y su ejemplo son exclusivamente locales: 127.0.0.1:55439 / force_backend_test / force_test, contraseña vacía solo del clúster aislado. tests/bootstrap.php impone configuración antes de Laravel; workers utilizan ese mismo arranque. No copiar .env al entorno de pruebas. El test de aislamiento contamina variables externas con valores ficticios y verifica que no se usan, sin realizar conexiones externas.

Usar scripts/php.ps1 para PHP, tests/artisan.php únicamente para comandos en la base aislada, y PHPUnit existente. No instalar dependencias de autenticación.

## Despliegue pendiente y producción

Seguir [CUSTOMER_CHECKOUT_DEPLOYMENT.md](CUSTOMER_CHECKOUT_DEPLOYMENT.md) solo después de autorización remota. Antes del registro público revisar confirmación email, CAPTCHA, redirects, SMTP y cuotas reales de envío/login/registro en Dashboard. El servidor de correo integrado no se debe asumir apto para lanzamiento público. No contratar proveedores ni cambiar configuraciones remotas automáticamente.

La siguiente etapa implementará registro/login visual, callback/OTP estático compatible, recuperación, singleton Auth compartido, formularios propios/direcciones, adaptación camelCase→snake_case del carrito y conservación de intención/idempotencia. Nada de ese frontend se implementó aquí.

## Referencias oficiales consultadas

[Laravel 13: transacciones](https://laravel.com/docs/13.x/database#database-transactions), [rate limiting](https://laravel.com/framework/docs/rate-limiting), [Supabase getUser](https://supabase.com/docs/reference/javascript/auth-getuser), [atributos de usuario](https://supabase.com/docs/guides/auth/users), [registro](https://supabase.com/docs/reference/javascript/auth-signup), [confirmación](https://supabase.com/docs/guides/auth/general-configuration), [CAPTCHA](https://supabase.com/docs/guides/auth/auth-captcha), [límites Auth](https://supabase.com/docs/guides/auth/rate-limits), [SMTP](https://supabase.com/docs/guides/auth/auth-smtp), [Auth middleware actual](https://github.com/supabase/auth/blob/master/internal/api/auth.go), [PostgreSQL 17 RLS](https://www.postgresql.org/docs/17/ddl-rowsecurity.html), [índices parciales](https://www.postgresql.org/docs/17/indexes-partial.html).
