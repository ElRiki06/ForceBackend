# Arquitectura backend — 10C.1

El diseño histórico de raíz describe el prototipo frontend. Las etapas posteriores autorizan backend y Studio. Este documento actualiza únicamente backend, conservando las restricciones de no modificar frontend en 10C.1.

- Supabase Auth: única identidad y ciclo de sesiones. SupabaseIdentityVerifier consulta al proveedor y conserva verify():string para admin; verifiedCustomer devuelve identidad comercial confiable. Sin Sanctum, contraseñas o usuarios Laravel paralelos.
- Middleware: JSON/límites IP → verificación Auth → autorización admin por admin_users o cliente confirmado/no anónimo → límites por identidad. AuthenticatedThrottle conserva ese orden ante la prioridad del middleware nativo.
- Form Requests: StrictRequest mantiene autorización admin y whitelist. CustomerRequest sustituye solo autorización; sus subclases validan perfil, entrega y pedidos.
- Servicios: CustomerProfileService idempotente; CustomerAddressService serializa por perfil y exige propiedad; DemoOrderService conserva create(adminId,data), agrega createCustomer(identity,data) y comparte cálculo/persistencia sin duplicar reglas.
- PostgreSQL: perfiles/direcciones públicas protegidas por RLS y grants, propietario nullable en pedidos históricos, teléfono snapshot; idempotencia cliente separada en force_backend con FK compuesta. Rol HTTP force_api compartido, sin permisos de identidad/propietario/importes: cada consulta cliente filtra explícitamente propietario verificado.
- Resources: contrato administrativo preservado y teléfono aditivo en contact cuando existe; perfiles/direcciones solo campos comerciales. Dashboard/listado administrativo continúa leyendo todos los pedidos DEMO de la misma tabla.
- Concurrencia: advisory locks por perfil/clave, locks de perfil para direcciones y snapshot, unique parcial predeterminada, PK idempotencia y transacción de cabecera/artículos/clave.
- Seguridad: caché/limites compartidos PostgreSQL y TLS verify-full obligatorios en producción, JSON máximo32KiB, CORS exacto, logs sanitizados, sin pagos/inventario reservado.
- Pruebas: bootstrap impone base local antes de Laravel y en workers; Auth simulado identificado. Migraciones y grants solo en base aislada. Producción remota requiere aprobación específica.

Contratos y decisiones: [CUSTOMER_AUTH_AND_CHECKOUT.md](CUSTOMER_AUTH_AND_CHECKOUT.md). Ejecución remota futura: [CUSTOMER_CHECKOUT_DEPLOYMENT.md](CUSTOMER_CHECKOUT_DEPLOYMENT.md).
