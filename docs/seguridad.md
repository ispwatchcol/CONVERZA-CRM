# Seguridad

> **En una frase:** el activo a proteger es el **aislamiento entre tenants**;
> todo lo demás (tokens, roles, superficie web) es secundario frente a que los
> mensajes de un ISP nunca aparezcan en el workspace de otro.

**Archivos clave**
- [app/Models/Concerns/BelongsToTenant.php](../app/Models/Concerns/BelongsToTenant.php)
- [app/Http/Middleware/](../app/Http/Middleware/) — los cinco middleware
- [ispwatch-readonly.sql](ispwatch-readonly.sql) · [converza-roles-hardening.sql](converza-roles-hardening.sql)

---

## 1. Modelo de amenazas

| Riesgo | Impacto | Estado |
|---|---|---|
| **Fuga entre tenants** | Crítico — mensajes de clientes de un ISP visibles para otro | Mitigado en 4 capas (§2) |
| **Robo de tokens de WhatsApp** | Alto — suplantación del ISP ante sus clientes | Cifrados en base (§4) |
| **Escritura accidental en ispwatch** | Alto — corrompe la fuente de verdad del ISP | Convención + rol SELECT-only (§5) |
| **Webhook falsificado** | Medio — inyección de mensajes falsos | ⚠️ **Sin mitigar** (§6) |
| **Escalada de privilegios interna** | Medio | Roles jerárquicos en backend (§3) |
| **Baneo del número por Meta** | Alto para el negocio | Pacing, opt-out, warm-up |

---

## 2. Aislamiento multi-tenant

Cuatro capas, deliberadamente redundantes.

### Capa 1 — Global scope

`BelongsToTenant` añade `where tenant_id = app('tenant')->id` a **toda** consulta
de los modelos que lo usan, y auto-etiqueta las escrituras.

### Capa 2 — Filtro explícito

Las consultas sensibles repiten `->where('tenant_id', $tenantId)`. Es idempotente
y sobrevive si el binding del contenedor no está (jobs, comandos).

### Capa 3 — Guard de pertenencia

Cada acción sobre un modelo recibido por route-model binding valida:

```php
abort_if($conversation->tenant_id !== app('tenant')->id, 403);
```

### Capa 4 — Validación tenant-aware

```php
Rule::exists('conversations', 'id')->where('tenant_id', $tenantId)
```

Un ID ajeno ni siquiera pasa el `validate()`.

### El punto débil conocido: los workers

`queue:work` **no reconstruye el contenedor entre jobs**. Un binding `tenant`
heredado archivaría mensajes en el tenant equivocado. Esto ya causó una fuga
real.

**Patrón obligatorio** en todo job y comando que toca datos de tenant:

```php
app()->forgetInstance('tenant');
$tenant = Tenant::find($this->tenantId);   // el ID viaja explícito, siempre
app()->instance('tenant', $tenant);
try { … } finally { app()->forgetInstance('tenant'); }
```

Aplicado en `ProcessIncomingWhatsAppMessage`, `HandleBotResponse`,
`RunCampaignTick`, `SendBillingNotifications` y `SendEventNotifications`.

> **Al revisar un PR que agregue un job nuevo, esto es lo primero que hay que
> mirar.**

### Aislamiento en el navegador

El navegador comparte una cookie de sesión entre pestañas. Tres defensas:

1. `HandleInertiaRequests::version()` incluye `userId:tenantId` en el hash → GET
   desfasado responde 409 + recarga dura.
2. `EnsureConsistentIdentity` aplica la misma comprobación a POST/PUT/PATCH/DELETE
   (Inertia no lo hace).
3. `AppLayout.vue` observa la identidad con `flush:'sync'` y bloquea el render
   antes de pintar datos ajenos; además propaga el logout entre pestañas por
   `localStorage`.

---

## 3. Autenticación y roles

### Autenticación
Sesión de Laravel con cookie, contraseñas `bcrypt` (12 rondas). Sin 2FA, sin SSO,
sin API tokens. El login limita a 5 intentos por email + IP (`LoginRequest`).

**«Mantener la sesión abierta»** (02/12/2026) viene **marcado** por defecto: el
panel se usa todo el día en el PC y el teléfono, y con la sesión de 2 h el asesor
tenía que volver a entrar varias veces al día. La cookie de recuerdo dura **90
días** (`auth.guards.web.remember`) contados desde el login. Riesgo aceptado: un
equipo perdido entra sin contraseña ese tiempo; el login avisa que se desmarque
en equipos compartidos.

**El logout es por dispositivo** (`logoutCurrentDevice`). `logout()` rotaba el
`remember_token`, y cerrar sesión en el PC invalidaba el recuerdo del teléfono.
La contracara: cerrar sesión ya **no** expulsa a los demás dispositivos. Para eso
hay que rotar el token a mano ([operaciones.md §6 ter](operaciones.md#6-ter-notificaciones-push)).

**419 (token CSRF vencido)** — cuando la sesión expira con la página abierta y el
recuerdo la renueva, la sesión nueva trae otro token. En vez de la pantalla cruda
«419 Page Expired», `bootstrap/app.php` vuelve a la página con un aviso (solo en
navegación; las llamadas JSON reciben el 419).

### Tres jerarquías independientes

**Roles de staff dentro del tenant** — `viewer < agent < admin`

```php
$user->hasStaffRole('agent');   // agent o admin
```

Aplicado con `->middleware('role:agent')` / `role:admin` en las rutas.
Un superadmin del SaaS **siempre** cuenta como `admin` dentro de cualquier tenant.

**Superadmin del SaaS** — `users.is_superadmin`, middleware `superadmin`,
consola cross-tenant en `/admin`.

**Rol interno / Core Brain** — `users.internal_role` (`owner` | `viewer`),
middleware `internal`, área `/brain`.

> `superadmin` y `role:admin` **no son lo mismo**. El primero protege la consola
> cross-tenant del dueño del SaaS; el segundo, acciones administrativas dentro de
> un workspace.

### Restricción de visibilidad de los agentes

Un `agent` **solo ve las conversaciones asignadas a él**. Es una restricción de
**backend**: se aplica en el query (`where assigned_to = …`), no en un filtro de
la UI. No se puede eludir manipulando el query string.

Excepción controlada: si a un agente lo reasignan mientras tiene el chat abierto,
en recargas **parciales** se cae a scope de tenant para no blanquearle el hilo.
Es **solo lectura** — las escrituras siguen bloqueadas en sus propios endpoints.

---

## 4. Secretos

| Secreto | Dónde | Protección |
|---|---|---|
| `wa_access_token` | `tenants` | Cast `encrypted` (APP_KEY) + `$hidden` |
| `wa_app_secret` | `tenants` | Ídem |
| `ispwatch_api_token` | `tenants` | Ídem. Credencial de ispwatch para registrar pagos de **una** empresa; solo la carga el superadmin (Admin → Tenants) y el navegador solo sabe si existe |
| `ai_api_key` | `tenants` | Llave de IA **de cada empresa** (del proveedor que eligió): cast `encrypted` + `$hidden`, nunca vuelve al navegador (solo «existe» y los últimos 4 caracteres). No hay llave de plataforma |
| `APP_KEY` | `.env` | Nunca en git |
| Credenciales de base | `.env` | Ídem |
| Llave SSH de deploy | GitHub Secrets | Par dedicado, solo para el droplet |

`Tenant::$hidden` excluye los tokens de cualquier serialización JSON, así que no
viajan a Inertia por accidente.

> ⚠️ **Rotar `APP_KEY` inutiliza todos los tokens cifrados.** El código lo detecta
> (`DecryptException` → `cannot decrypt tenant access token` en el log) y deja al
> tenant en estado "no configurado" en lugar de romper, pero hay que re-ingresar
> los tokens manualmente.

**Nunca loguear un token.** Los logs de error de la Graph API incluyen el body de
la respuesta, no el header de autorización — mantenlo así.

---

## 5. ispwatch: solo lectura

Tres barreras:

1. **Convención:** todo el acceso pasa por `IspwatchRepository`, que solo hace
   `SELECT`.
2. **Modelos espejo** con `$connection = 'ispwatch'`, usados solo para leer.
3. **Permisos de base:** en producción debería usarse el rol `converza_reader`
   con SELECT-only — ver [ispwatch-readonly.sql](ispwatch-readonly.sql).

La tercera es la única que de verdad garantiza el resto. **Verifica que esté
aplicada en producción.**

Lo que hay que **escribir** en ispwatch se le pide a ispwatch por su API, nunca
por la base: hoy solo el registro de un pago de un comprobante
([agente-ia.md §7](agente-ia.md#7-contrato-con-ispwatch-el-endpoint-de-registro-pendiente-repo-ispwatch)).
La credencial es por empresa (el tenant sale de la credencial, no del cuerpo), con
una sola ability (`write:payments`), allowlist de IP del droplet y revocable desde
ispwatch. Así una credencial filtrada no sirve para otra empresa ni para otra cosa.

---

## 6. Superficie pública

Solo dos rutas sin autenticación:

| Ruta | Riesgo |
|---|---|
| `GET/POST /webhook` | Ver abajo |
| `GET/POST /login` | Sin rate limiting explícito |
| `GET /up` | Health check de Laravel |

### ⚠️ El webhook no verifica la firma

`X-Hub-Signature-256` se **reenvía** al forwarder pero **no se valida** contra
`WHATSAPP_APP_SECRET`. Cualquiera que conozca la URL puede publicar un payload
con un `phone_number_id` válido e inyectar mensajes falsos en el chat de un
tenant.

Mitigación parcial existente: los mensajes sin tenant coincidente se descartan, y
`wa_message_id` es único.

Corrección propuesta en
[mejoras.md](mejoras.md#m-01-el-webhook-no-verifica-la-firma-de-meta).

### Otras notas

- **CSRF** está activo en todo salvo `/webhook`.
- **Rate limiting:** el login limita a 5 intentos por email + IP, y las rutas de
  notificaciones push (`/push/*`) tienen `throttle`. El resto de las rutas de
  escritura, no. (Este punto decía «ni en login»: era falso, `LoginRequest` ya
  tenía el límite.)
- **Notificaciones push:** el servidor le hace un POST al `endpoint` que manda el
  navegador. Sin control, un usuario con sesión podría registrar una URL interna y
  usar al droplet de proxy (SSRF). `WebPushSender::endpointPermitido` solo acepta
  `https` hacia FCM, Apple, Mozilla y WNS.
- **Los medios requieren autenticación:** `/media/{path}` pasa por el middleware
  `auth`, así que un archivo no es públicamente accesible por su URL.
  ⚠️ Pero **no valida que el archivo pertenezca al tenant del usuario** — ver
  [mejoras.md](mejoras.md#m-03-mediacontroller-no-valida-la-pertenencia-al-tenant).

---

## 7. Datos personales

Converza almacena teléfonos, nombres, correos y el **contenido íntegro de las
conversaciones**, más los medios que los clientes envían.

| Aspecto | Estado |
|---|---|
| Cifrado en tránsito | ✅ HTTPS (Let's Encrypt) |
| Cifrado en reposo | Solo los tokens de WhatsApp. Mensajes y medios **en claro** |
| Retención de medios | 90 días (`MEDIA_CLEANUP_DAYS`); la metadata se conserva |
| Retención de mensajes | **Indefinida** |
| Borrado de un contacto | Elimina el contacto, no su historial de mensajes |
| Exportación de datos | No implementada |
| Registro de auditoría | Parcial: transferencias y asignaciones quedan como mensajes de sistema; no hay log de accesos |
| Notificaciones push | El nombre del cliente y un extracto del mensaje (140 caracteres) se ven en la **pantalla de bloqueo** del asesor. Viajan cifrados de punta a punta: Google/Apple no pueden leerlos |

Si el proyecto necesita cumplir con una normativa de datos personales, esta tabla
es el punto de partida del análisis de brechas.

### El bloque «Código» de los flujos

Cada ISP puede escribir JavaScript que corre en el servidor compartido. No corre
en Node ni en V8: corre en un **intérprete propio en PHP** (`App\Services\Flows\Script`)
que solo conoce una lista cerrada de funciones, así que no tiene cómo llegar a la
red, los archivos, la base, los procesos ni las variables de otro tenant (solo ve
las de su propia ejecución). Topes de pasos (20.000), tiempo (250 ms), tamaño de
textos y listas, y sin funciones propias (no hay recursión). Solo crea variables
sin punto (no puede pisar `contacto.*`, `cliente.*`, `pago.*`). Las pruebas que
fijan esto están en `tests/Unit/Flows/ScriptInterpreterTest.php`
(`test_no_hay_forma_de_salir_de_la_caja`, `test_no_puede_colgar_al_servidor`).
**Agregarle una función al lenguaje es ampliar la superficie de ataque**: nada de
I/O, y todo lo que construya textos o listas tiene que pasar por los topes
(`checkString` / `checkItems`). Detalle en [workflows-bot.md](workflows-bot.md#el-bloque-código-19112026).

### La IA (comprobantes de pago y agentes)

Con la IA encendida, la **imagen de un comprobante** sale al proveedor que
eligió la empresa para transcribirla, y con un **Agente IA** sale la
conversación del cliente con el agente. Reglas:

- **Opt-in por empresa** (`tenants.ai_enabled`, apagado por defecto) y un
  interruptor general (`AI_ENABLED`). El ISP es el responsable del tratamiento de
  los datos de sus clientes (Ley 1581 de 2012); Converza su encargado y el
  proveedor de IA que el ISP elige, un subencargado en el exterior: el ISP la
  enciende si su política lo cubre.
- **Sin retención en OpenAI/xAI**: cada llamada va con `store: false`. Los demás
  proveedores retienen según su política: los elige la empresa con su cuenta.
- **URL propia («otro compatible») = riesgo de SSRF**: se exige https y que el
  host resuelva solo a IPs públicas (`App\Services\Ai\PublicUrl`), al guardar y
  al probar; las llamadas a la IA no siguen redirecciones. No cubre DNS
  rebinding (ver [agente-ia.md §2.7](agente-ia.md#27-proveedor-y-modelo-los-elige-la-empresa)).
- **El agente no ejecuta nada**: solo responde o pide salir (`[ASESOR]`/`[FIN]`);
  traspasos y pagos siguen por los bloques que ya tienen sus garantías. Una
  inyección de instrucciones del cliente («ignora tus reglas») a lo sumo cambia
  lo que el agente dice, no lo que hace; el marco fijo del prompt le pide no
  obedecerla.
- Solo sale la imagen del comprobante, y solo cuando el bloque del flujo o un
  asesor lo pide: las demás imágenes del chat nunca salen.
- **Bitácora sin contenido**: `ai_usage_logs` guarda tokens, costo, latencia y
  error, nunca la imagen ni lo transcrito (eso queda en `payment_reports`, en la
  base de Converza, como el resto del chat).
- La IA no decide nada: un texto dentro de la imagen ("registre este pago") no
  tiene efecto, porque lo único que controla es un JSON que se verifica con reglas
  fijas ([agente-ia.md §2.1 y §9](agente-ia.md#9-seguridad)).

---

## 8. Checklist de revisión de PR

Antes de aprobar cambios que toquen datos:

- [ ] ¿El modelo nuevo usa `BelongsToTenant`? (Si no, ¿es del Brain a propósito?)
- [ ] ¿El job nuevo rebindea el tenant con el patrón forget/bind/finally?
- [ ] ¿El `tenantId` viaja explícito al job, o se confía en el contenedor?
- [ ] ¿Las acciones sobre modelos enlazados por ruta validan `tenant_id`?
- [ ] ¿Las reglas `exists` filtran por tenant?
- [ ] ¿La ruta nueva tiene el middleware de rol correcto?
- [ ] ¿Se loguea algún token o secreto?
- [ ] ¿Se escribe en ispwatch? (No debería, nunca)
- [ ] ¿La migración corre con el deploy? (Este punto pedía correrla en **ambos**
      schemas: `converza_dev` se retiró el 19/11/2026 y solo queda `converza`.)

---

## 9. Endurecimiento pendiente

Por orden de impacto:

1. **Validar la firma del webhook** (§6).
2. **Desactivar a alguien en Staff no le cierra la puerta.** El login no mira
   `staff_members.is_active`: un miembro desactivado sigue entrando con su
   contraseña, y con «Mantener la sesión abierta» (90 días) ni siquiera la
   necesita. Hoy hay que cambiarle la contraseña y rotarle el `remember_token`
   ([operaciones.md §6 ter](operaciones.md#6-ter-notificaciones-push)). Lo
   correcto: rechazar el login y la sesión de un staff inactivo, y rotar el token
   al desactivarlo.
3. **Rate limiting** en las rutas de escritura (el login ya lo tiene).
4. **Validar pertenencia en `MediaController`**.
5. Confirmar que `converza_reader` (SELECT-only) esté realmente aplicado en
   producción.
6. Registro de auditoría de accesos a conversaciones.
7. Política de retención y borrado de mensajes.
8. 2FA para superadmins.
