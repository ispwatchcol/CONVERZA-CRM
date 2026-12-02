# Arquitectura

> **En una frase:** monolito Laravel 12 + Inertia/Vue 3, multi-tenant por
> `tenant_id` con global scope, que habla con la WhatsApp Cloud API vía webhook
> + colas, y lee (nunca escribe) la base de datos de ispwatch.

**Archivos clave**
- [bootstrap/app.php](../bootstrap/app.php) — pipeline de middleware
- [routes/web.php](../routes/web.php) — todas las rutas HTTP
- [routes/console.php](../routes/console.php) — tareas agendadas
- [app/Models/Concerns/BelongsToTenant.php](../app/Models/Concerns/BelongsToTenant.php) — corazón del aislamiento
- [app/Services/WhatsAppService.php](../app/Services/WhatsAppService.php) — única salida hacia Meta
- [app/Services/Ispwatch/IspwatchRepository.php](../app/Services/Ispwatch/IspwatchRepository.php) — única entrada desde ispwatch

---

## 1. Stack

| Capa | Tecnología | Notas |
|---|---|---|
| Backend | Laravel 12, PHP 8.2 | Monolito, sin API REST pública |
| Frontend | Vue 3 + Inertia.js 2 + Tailwind 4 | SPA sin API separada: el controlador devuelve props |
| Build | Vite 7 | `npm run build` genera `public/build` |
| Rutas en JS | Ziggy | `route('chat.index')` disponible en Vue |
| Base de datos | **PostgreSQL** (Supabase) | Schema dedicado: `converza` (`converza_dev` se retiró el 19/11/2026) |
| Base externa | PostgreSQL de ispwatch, schema `public` | Conexión separada, **read-only** |
| Colas | Redis en producción | 2 workers de la cola `default` + 1 de la cola `ai` vía Supervisor |
| Cache / sesión | Redis en producción, `database` en local | La presencia depende del cache |
| Mensajería | Meta WhatsApp Cloud API (Graph `v20.0` por defecto) | |
| Almacenamiento de medios | Disco local (`storage/app/public`) | S3/Supabase soportado pero **no operativo** hoy |

> ⚠️ El [README.md](../README.md) raíz describía MySQL + SQLite. Eso es
> histórico: la aplicación corre sobre Postgres/Supabase en ambos entornos. Ver
> [.env.example](../.env.example) y [config/database.php](../config/database.php).

---

## 2. Vista de 10.000 pies

```
                       ┌──────────────────────────┐
   Cliente final ────► │  WhatsApp (Meta Cloud)   │
   (WhatsApp)   ◄───── └────────────┬─────────────┘
                                    │ webhook POST /webhook
                                    ▼
   ┌────────────────────────────────────────────────────────────┐
   │  CONVERZA (Laravel + Inertia)                              │
   │                                                            │
   │  WhatsAppController ─► Jobs (cola) ─► Conversación/Mensaje │
   │          │                  │                              │
   │          │                  └─► BotDispatcher              │
   │          │                       ├─► RunBotFlow (flujos)   │
   │          │                       └─► HandleBotResponse     │
   │          │                  └─► ConversationAssigner       │
   │          │                                                 │
   │  ChatController ◄── polling 5 s ── Vue (Chat/Index.vue)    │
   │          │                                                 │
   │  WhatsAppService ──────────────────► Graph API (salida)    │
   │                                                            │
   │  Scheduler (cada minuto)                                   │
   │    · whatsapp:billing-notify   · campaigns:tick            │
   │    · whatsapp:events-notify    · flows:tick                │
   └───────────┬────────────────────────────────┬───────────────┘
               │ SELECT-only                    │
               ▼                                ▼
   ┌───────────────────────┐        ┌────────────────────────┐
   │ ispwatch (Postgres)   │        │ converza (Postgres)    │
   │ schema public         │        │ schema converza[_dev]  │
   │ clientes, facturas,   │        │ tenants, contacts,     │
   │ pagos, routers        │        │ conversations, ...     │
   └───────────────────────┘        └────────────────────────┘
```

---

## 3. Las tres capas de "cliente"

Este es el concepto que más confusión genera y el que hay que tener claro antes
de tocar nada:

| # | Quién | Dónde vive | Quién lo ve |
|---|---|---|---|
| 1 | **Tú** (dueño del SaaS) y tu equipo interno | `users.is_superadmin`, `users.internal_role` | Consola `/admin` y el Core Brain `/brain` |
| 2 | **Tus clientes: los ISPs** | `tenants` (Converza) + `tenant` (ispwatch) + `accounts` (Brain) | Cada ISP ve solo su workspace |
| 3 | **Los clientes del ISP** (usuarios finales) | `contacts` (Converza) + `customer_profile` (ispwatch) | El equipo del ISP |

La capa 2 tiene **un** canal hacia la capa 1: el portal de soporte (`/support`),
donde el ISP nos abre requerimientos y sigue sus avances. Es la única ruta por la
que un usuario de tenant toca tablas del Brain, y está construida aparte para que
siga siéndolo — ver [core-brain.md §9](core-brain.md).

Un `Contact` de Converza es una **persona con WhatsApp**. Puede o no
corresponder a un cliente de ispwatch: si el número existe en ispwatch, el
sidebar del chat muestra su servicio, IP, PPPoE y facturas; si no, se trata como
prospecto.

Ver [glosario.md](glosario.md) para el vocabulario completo.

---

## 4. Multi-tenancy

### 4.1 Cómo se resuelve el tenant

[`ResolveTenant`](../app/Http/Middleware/ResolveTenant.php) corre en cada
petición web: toma `auth()->user()->tenant`, verifica que esté activo y lo
enlaza en el contenedor como `app('tenant')`.

### 4.2 Cómo se aplica el aislamiento

El trait [`BelongsToTenant`](../app/Models/Concerns/BelongsToTenant.php) hace dos
cosas en cada modelo que lo usa:

```php
static::addGlobalScope('tenant', fn ($q) => $q->where('…tenant_id', app('tenant')->id));
static::creating(fn ($m) => $m->tenant_id ??= app('tenant')->id);
```

Es decir: **lectura filtrada y escritura auto-etiquetada**, sin que el
controlador tenga que acordarse.

Modelos con el trait: `Contact`, `Conversation`, `Message`, `Label`, `Template`,
`StaffMember`, `Team`, `QuickReply`, `ClosingNote`, `Campaign*`, `BotSetting`,
`BotLog`, `ConversationRead`, `TenantNotificationRoute`, `BillingNotificationLog`.

Modelos **sin** el trait a propósito: todo `App\Models\Brain\*` (el Core Brain es
cross-tenant por diseño) y `App\Models\Ispwatch\*` (base externa).

### 4.3 Defensa en profundidad

El global scope no es la única barrera. El código además:

1. Repite `->where('tenant_id', $tenantId)` explícitamente en queries sensibles
   (`ChatController`, `MetricsController`). Es idempotente y sobrevive si el
   binding no está.
2. Valida pertenencia con `abort_if($model->tenant_id !== $tenantId, 403)` en
   cada acción sobre un modelo recibido por route-model binding.
3. Usa `Rule::exists(...)->where('tenant_id', $tenantId)` en las validaciones,
   para que un ID ajeno ni siquiera pase el `validate()`.

### 4.4 El peligro real: los workers

`queue:work` **mantiene un único contenedor de Laravel vivo entre jobs**. Un
binding `app('tenant')` dejado por un job anterior se filtra al siguiente y
archiva mensajes en el tenant equivocado — una fuga de datos entre clientes.

Por eso todo job que toca datos de tenant sigue este patrón obligatorio
([ProcessIncomingWhatsAppMessage](../app/Jobs/ProcessIncomingWhatsAppMessage.php),
[HandleBotResponse](../app/Jobs/HandleBotResponse.php),
[RunBotFlow](../app/Jobs/RunBotFlow.php)):

```php
app()->forgetInstance('tenant');            // 1. descartar herencia
$tenant = Tenant::find($this->tenantId);    // 2. resolver desde el ID explícito
app()->instance('tenant', $tenant);
try { $this->process(...); }
finally { app()->forgetInstance('tenant'); } // 3. limpiar pase lo que pase
```

**Nunca confíes en `app('tenant')` heredado dentro de un job.** El `tenantId`
viaja siempre como parámetro del constructor.

### 4.5 Identidad consistente entre pestañas

El navegador comparte **una** cookie de sesión entre todas sus pestañas. Si el
usuario cambia de cuenta en una pestaña, las demás seguirían haciendo polling con
la cookie nueva y mostrarían datos de otro tenant.

La defensa es doble:

- [`HandleInertiaRequests::version()`](../app/Http/Middleware/HandleInertiaRequests.php)
  ata la versión de assets a la identidad (`userId:tenantId`). Inertia responde
  409 + `X-Inertia-Location` en visitas GET desfasadas → recarga dura.
- [`EnsureConsistentIdentity`](../app/Http/Middleware/EnsureConsistentIdentity.php)
  aplica la misma comprobación a POST/PUT/PATCH/DELETE, que el core de Inertia
  **no** cubre.
- En el frontend, [`AppLayout.vue`](../resources/js/Layouts/AppLayout.vue)
  observa `auth.user.id` con `flush:'sync'` y pinta una pantalla de bloqueo
  antes de que Vue renderice datos del tenant nuevo.

---

## 5. Ciclo de vida de un mensaje entrante

```
Meta ──POST /webhook──► WhatsAppController::handleWebhook
                          │
                          ├─ 1. Log::channel('webhook_raw')  ◄── PRIMERO, siempre
                          │      cuerpo crudo a disco; sobrevive a BD y Redis caídos
                          │
                          ├─ 2. forwardWebhook()  (opcional: reenvía a ngrok local)
                          │
                          ├─ 3. try { WebhookDispatcher::dispatch($payload) }
                          │      │  catch → Log::error, NO propaga
                          │      │
                          │      ├─ por cada entry.changes.value:
                          │      │    resolveTenant(phone_number_id, waba_id)
                          │      │       1. tenants.wa_phone_number_id  (match exacto)
                          │      │       2. tenants.wa_business_account_id
                          │      │       3. tenant 'default' si el .env apunta a ese número
                          │      │
                          │      ├─ messages[] ─► ProcessIncomingWhatsAppMessage::dispatch(...)
                          │      └─ statuses[] ─► ProcessWhatsAppStatusUpdate::dispatch(...)
                          │
                          └─ 4. responde 200 EVENT_RECEIVED SIEMPRE
```

**El orden es la garantía, no un detalle.** Entre recibir los bytes y responder
200 no puede haber nada que dependa de un recurso capaz de fallar. Si el paso 3
revienta porque la BD o Redis están caídos, el mensaje ya está en disco y Meta
recibe su 200; devolver 500 solo conseguiría que Meta desistiera a los 20
segundos y el evento se perdiera para siempre.

`WebhookDispatcher` vive en `app/Services/WhatsApp/` y no dentro del controlador
para que `webhooks:replay` y `webhooks:reconcile` recorran **exactamente** el
mismo camino que un webhook en vivo. Con lógica duplicada divergirían, y lo
descubriríamos justo al reprocesar tras una caída.

Recuperación de lo que no se llegó a procesar:

| Comando | Cuándo | Qué hace |
|---|---|---|
| `webhooks:reconcile` | Automático, cada 5 min | Compara el log crudo contra `messages` desde la última corrida con éxito y despacha los huecos |
| `webhooks:replay` | Manual, para un tramo concreto | Reprocesa un rango explícito del log crudo |

La ventana de `webhooks:reconcile` **no es fija**: arranca en la marca de agua que
dejó la última corrida con éxito (`storage/app/webhooks-reconcile.marca`), así que
se estira sola tanto como haya durado el corte, hasta el tope de `--max-horas`
(24 por defecto). La marca vive en disco por lo mismo que el log crudo: es lo
único que sobrevive a que se caigan Postgres y Redis a la vez.

> Hasta el 02/09/2026 la ventana era fija de 60 min, y eso dejaba un hueco
> **permanente y silencioso** en cualquier corte más largo: al recuperarse, la
> ventana ya no alcanzaba el principio del corte, y la alerta de huecos no salta
> cuando el problema es justamente que no se llega a mirarlos. Se destapó
> auditando un mensaje que nunca llegó al panel de Chaguani (CON-66/CON-67).

Reprocesar es seguro porque toda la cadena es idempotente: `wa_message_id` tiene
índice único y el job atrapa la violación, el bot solo responde si el mensaje se
guardó de verdad (`$savedMessage`), los acuses de estado nunca retroceden, y las
señales de campaña están protegidas por `whereNull('replied_at')`.

Responder rápido es obligatorio: si Meta no recibe un 200 en pocos segundos,
reintenta el webhook y se generan duplicados.

Dentro de `ProcessIncomingWhatsAppMessage`:

1. Rebinda el tenant (§4.4).
2. Normaliza el teléfono (10 dígitos que empiezan en `3` → prefijo `57`).
3. `Contact::firstOrCreate` por (phone, tenant).
4. Reabre la conversación más reciente si estaba cerrada; si no existe, la crea.
5. `buildAttributes()` traduce el tipo de mensaje de Meta a una fila de
   `messages`. Cubre `text`, `sticker`, `unsupported`, `order`, `system`,
   `reaction`, `location`, `contacts`, media (`image`/`audio`/`video`/`document`),
   `button`, `interactive`, y un *default* que intenta rescatar texto legible y
   loguea un warning para que agreguemos el caso.
6. Guarda el mensaje. `UniqueConstraintViolationException` sobre `wa_message_id`
   = webhook reintentado → se ignora silenciosamente (idempotencia).
7. `handleCampaignSignals()`: detecta opt-out y cierra secuencias de campaña si
   el contacto respondió.
8. Llama a [`BotDispatcher`](../app/Services/Flows/BotDispatcher.php)
   **antes** de auto-asignar. Si la conversación tiene una ejecución de flujo
   viva, le entrega el mensaje (`RunBotFlow`); si el tenant tiene flujos del
   Workspace encendidos, arranca el que coincida y **reclama** la conversación
   en el acto (`bot_active = true`) para que la auto-asignación del paso 9 no se
   la quite al job, que corre después en otro worker; si no hay flujos
   encendidos, despacha el bot clásico `HandleBotResponse` como siempre. El
   enrutador está aislado con try/catch: si falla, el mensaje sigue sin bot. Ver
   [workflows-bot.md §5](workflows-bot.md#5-cómo-se-enruta-un-mensaje) y
   [bot.md](bot.md). Si el mensaje es la foto de un comprobante y el flujo está
   en un bloque «Comprobante de pago», la lectura **no** corre aquí: el bloque
   deja la ejecución en `waiting_task` y la lectura va a la cola `ai`
   ([agente-ia.md §2.3](agente-ia.md#23-lo-lento-afuera-lo-que-actúa-adentro)).
9. Auto-asigna al agente menos ocupado si el tenant lo tiene activado y ningún
   bot tiene la conversación.
10. Encola el **aviso push** (`SendChatPushNotification`) para quien tiene el
    chat en su bandeja — va después del paso 9 porque el destinatario es el
    asesor recién asignado. Ver §7.1.

---

## 6. Ciclo de vida de un mensaje saliente

Hay **cinco** caminos de salida, todos vía `WhatsAppService`:

| Origen | Método | Cuándo |
|---|---|---|
| Agente escribe en el chat | `sendMessage()` | Dentro de la ventana de 24 h |
| Agente adjunta archivo | `uploadMedia()` + `sendMedia()` | Ídem |
| Bot clásico | `sendMessage()` | Conversación nueva o bot activo |
| Flujos del Workspace | `sendMessage()` · `sendInteractive()` (botones y listas) | Ejecución viva; el motor mira la ventana antes de llamar a Meta |
| Avisos y campañas | `sendTemplate()` | Siempre (fuera de la ventana) |

«Dentro de la ventana de 24 h» dejó de ser una convención y pasó a ser una
comprobación: `ChatController` consulta `Conversation::serviceWindowIsOpen()` —el
único sitio donde la ventana se calcula— antes de llamar a Meta, y sin la marca
`out_of_window_ack` no la llama. Ver
[integracion-whatsapp.md §1.1](integracion-whatsapp.md#11-ventana-de-servicio-de-24-horas).

El texto que el agente envía lleva el prefijo `*Nombre:* ` en el payload de
WhatsApp, pero se guarda **limpio** en la base: `sent_by_user_id` ya identifica
al autor y duplicar el nombre en la UI sería ruido.
Ver [ChatController::sendMessage](../app/Http/Controllers/ChatController.php).

### Credenciales por tenant

`WhatsAppService` resuelve la URL base y el token así:

1. Tenant explícito (`forTenant($t)`) — obligatorio en jobs.
2. `app('tenant')` del contenedor.
3. `null` → cae al `.env`.

El fallback al `.env` **solo aplica al tenant con `slug = 'default'`**. Cualquier
otro tenant sin credenciales propias queda "no configurado": los envíos
devuelven un mock y la UI lo refleja. Esto evita que un cliente nuevo mande
mensajes por el número del dueño del SaaS.

---

## 7. Tiempo real sin WebSockets

El chat **no** usa WebSockets ni Echo. Usa **polling de Inertia cada 5 s** con
recarga parcial (`only: ['conversations', 'activeChat', ...]`).

Consecuencias de diseño que hay que respetar:

- Las props pesadas de `ChatController::index` se entregan como **closures**.
  Inertia solo las evalúa si la respuesta las incluye, así que el poll de 5 s no
  ejecuta las consultas a ispwatch, ni las de etiquetas, ni las de staff.
- El **heartbeat de presencia** (`PresenceService::heartbeat`) se aprovecha del
  mismo poll: cada 5 s registra "estoy en línea" y "estoy viendo la conversación
  X" en cache con TTL de 20 s. De ahí sale el indicador de colisión ("Ana también
  está viendo este chat") sin infraestructura extra.
- El **marcado de leído** también corre en cada poll: mientras el agente tiene la
  conversación abierta, los mensajes que lleguen se marcan leídos solos.
- En recargas parciales está **prohibido** auto-seleccionar la primera
  conversación: sin `?conversation=` la respuesta devolvería mensajes de otro
  hilo. El frontend siempre manda el parámetro; el backend además tiene el guard
  `$isPartialReload`.
- El poll **se detiene con la pestaña oculta** (`document.hidden`) y dispara un
  refresco al volver a ella (`visibilitychange`). Una pestaña de fondo no la mira
  nadie, y varias abiertas eran carga pura sobre el droplet de 1 GB — carga que
  se la comía justamente el asesor que sí estaba usando el chat.
- El poll se identifica con la cabecera **`X-Converza-Poll`**. Desde que abrir un
  chat también es una recarga parcial, «es partial» dejó de significar «es el
  poll»: la excepción que le deja al agente reasignado seguir viendo el hilo que
  tiene abierto se ata a esa cabecera, no a `$isPartialReload`. Si no, esa
  excepción habría alcanzado a cualquier hilo del tenant en una navegación normal.

**Navegar dentro del chat también es parcial.** Abrir una conversación y cambiar
de filtro son `router.get(..., { only: [...] })`, no visitas completas: piden solo
las props que cambian. Cuidado al armar ese `only`: hay props que no son del hilo
y aun así tienen que ir. `filterCounts` es el ejemplo —abrir un chat lo marca
leído, y como el poll tampoco los pide, dejarlos fuera los congelaba hasta el
próximo F5—. Y como Inertia mantiene **una sola navegación en vuelo**
—cada visita cancela la anterior—, la UI marca la fila apenas se hace clic e
ignora el clic repetido sobre lo que ya está pidiendo. Sin eso, insistir cancela
la propia petición y la pantalla no cambia nunca (CON-73).

**Trade-off aceptado:** ~12 peticiones/minuto por agente con el chat **a la
vista**. Con decenas de agentes es barato; con miles habría que migrar a
WebSockets. Ver
[mejoras.md](mejoras.md#m-06-el-polling-de-5-s-es-el-techo-de-escalado-del-chat).

### 7.1 Avisos fuera de la pestaña: notificaciones push

El polling solo sirve con el chat **a la vista**: con la pestaña oculta, el
teléfono bloqueado o la app instalada cerrada, nadie consulta y el asesor no se
enteraba de nada. Desde el 02/12/2026 eso lo cubre **Web Push** (estándar de los
navegadores, con llaves VAPID; sin Firebase ni app nativa).

```
mensaje entrante ─► ProcessIncomingWhatsAppMessage (paso 10 de §5)
traspaso del bot ─► LiveFlowIO::handoff · HandleBotResponse::deactivateBot
asignación manual ─► ChatController::assign
        │
        └─► SendChatPushNotification::encolar()   (no encola si no hay llaves VAPID)
                │  cola default, tries = 1
                ▼
            ChatPushNotifier  ── decide a quién y qué dice
                ▼
            WebPushSender  ── firma (VAPID) + cifra (RFC 8291) ──► FCM / Apple / Mozilla / WNS
                                                                        │
                                                    public/sw.js ◄──────┘  (en el dispositivo)
```

**A quién** — la misma regla de visibilidad que `ChatController::index`: chat
asignado → solo a su asesor; sin asignar (o asignado a alguien desactivado) → a
los admins del tenant, que son los únicos que lo ven. Avisarle al admin de cada
chat ajeno lo ahogaría.

**Cuándo no** — mientras el bot atiende (`bot_active`) no se avisa: el aviso sale
en el **traspaso**. Los flujos reclaman la conversación en el acto, pero el bot
clásico la reclama recién cuando corre su job; por eso, si
`BotDispatcher::route()` devolvió `'legacy'`, el aviso del entrante se encola con
**10 s de retraso** para no adelantársele. Reacciones y avisos de sistema de
WhatsApp tampoco avisan.

**Ráfagas** — todas las notificaciones de un chat llevan la misma etiqueta
(`conv-{id}`): el teléfono muestra **una** por chat, con el último mensaje. Solo
la primera de cada 30 s suena (`Cache::add` por usuario y chat); las siguientes
reemplazan el texto en silencio. Una asignación siempre suena.

**El service worker** (`public/sw.js`) **no cachea nada** ni intercepta
peticiones: solo muestra el aviso y abre el chat al tocarlo. Si el asesor tiene
el chat abierto y con foco, no muestra aviso del sistema (el chat ya suena) y le
pide a la página que refresque al instante en vez de esperar el próximo poll. En
Apple siempre lo muestra: Safari revoca el permiso a quien recibe push sin
mostrar nada.

**Dispositivos** — tabla `push_subscriptions`, una fila por navegador o app
instalada, identificada por su `endpoint`. Si otra persona inicia sesión en el
mismo navegador, la fila cambia de dueño. El logout borra la del dispositivo
donde se cerró sesión. Un 404/410 del servicio push (app desinstalada, permiso
revocado) la borra solo.

**iPhone** — Safari solo expone el push dentro de la app agregada a la pantalla
de inicio (iOS 16.4+). En el navegador normal no hay `PushManager`, y la campana
muestra cómo instalarla (`resources/js/push.js`, estado `ios-instalar`).

**Las llaves VAPID** las genera el deploy la primera vez
(`deploy/ensure-vapid-keys.php`) y **nunca se cambian**: cada suscripción quedó
atada a la llave pública con la que se creó. Ver
[operaciones.md §6 ter](operaciones.md#6-ter-notificaciones-push).

---

## 8. Integración con ispwatch

- Conexión `ispwatch` declarada en [config/database.php](../config/database.php)
  (driver `pgsql`, schema `public`, variables `ISPWATCH_DB_*`).
- **Todo** el acceso pasa por
  [`IspwatchRepository`](../app/Services/Ispwatch/IspwatchRepository.php). Si el
  esquema de ispwatch cambia, ese es el único archivo a tocar.
- Los modelos espejo en `app/Models/Ispwatch/*` declaran
  `protected $connection = 'ispwatch'`.
- **Solo lectura, sin excepciones.** En producción debería usarse el rol
  `converza_reader` (SELECT-only) — ver [ispwatch-readonly.sql](ispwatch-readonly.sql).
- **Lo que hay que escribir en ispwatch se le pide a ispwatch por su API**, nunca
  por la base. Hoy es una sola cosa: registrar el pago de un comprobante
  ([`IspwatchPaymentsApi`](../app/Services/Payments/IspwatchPaymentsApi.php),
  contrato en [agente-ia.md §7](agente-ia.md#7-contrato-con-ispwatch-el-endpoint-de-registro-pendiente-repo-ispwatch)),
  con una credencial por empresa (`tenants.ispwatch_api_token`, cifrada).
  Registrar un pago allá es un proceso —abonar, arrastrar saldos, reconectar—,
  no un INSERT: reimplementarlo aquí haría divergir las dos copias.
- Las consultas de UI (sidebar del chat, estado en Settings) están **cacheadas
  60 s**. Las de batch (avisos automáticos) **no** se cachean: la frescura importa.

> 🐛 Si cambias datos en ispwatch y el sidebar del chat sigue mostrando lo
> anterior: `php artisan cache:clear`.

El vínculo entre un tenant de Converza y uno de ispwatch se guarda en
`tenants.ispwatch_tenant_id` y **no es editable desde la UI**: lo administra el
dueño del SaaS con `php artisan tenant:link`.

---

## 9. Trabajos en segundo plano

### Jobs (cola `default`)

| Job | Disparado por | Qué hace |
|---|---|---|
| [`ProcessIncomingWhatsAppMessage`](../app/Jobs/ProcessIncomingWhatsAppMessage.php) | Webhook | Persiste el mensaje entrante, descarga medios, señales de campaña |
| [`ProcessWhatsAppStatusUpdate`](../app/Jobs/ProcessWhatsAppStatusUpdate.php) | Webhook | Actualiza `sent/delivered/read/failed` en mensajes y campañas |
| [`HandleBotResponse`](../app/Jobs/HandleBotResponse.php) | Job anterior | Ejecuta la máquina de estados del bot clásico ([bot.md](bot.md)) |
| [`RunBotFlow`](../app/Jobs/RunBotFlow.php) | `BotDispatcher` · `flows:tick` | Avanza una ejecución de un flujo del Workspace ([workflows-bot.md](workflows-bot.md)). Cola `config('flows.queue')`, hoy `default` |
| [`SendCampaignMessageJob`](../app/Jobs/SendCampaignMessageJob.php) | `campaigns:tick` | Envía un mensaje de campaña |
| [`SendChatPushNotification`](../app/Jobs/SendChatPushNotification.php) | Entrante · traspaso del bot · asignación | Aviso push al teléfono / navegador del asesor (§7.1). `tries = 1`: reintentar duplicaría el aviso |

`tries = 3`, `backoff = 5s` en el job de entrada; `tries = 2`, `backoff = 3s` en
el bot clásico. `RunBotFlow` tiene `tries = 5` pero `maxExceptions = 1`: los
reintentos son solo para esperar el lock de la conversación; una excepción no se
reintenta, porque reenviaría al cliente lo que ya salió. En producción corren **2** workers de Supervisor para esta cola, con `--max-time=3600`
(reinicio horario contra fugas de memoria). Eran 4 hasta el 20/08/2026: el límite
del droplet de 1 GB es la memoria, no la CPU (la cuenta está en
[converza-worker.conf](../deploy/supervisor/converza-worker.conf)).

### Jobs (cola `ai`)

| Job | Disparado por | Qué hace |
|---|---|---|
| [`RunAiAgentTurn`](../app/Jobs/RunAiAgentTurn.php) | Bloque «Agente IA» (vía `FlowRunner`, al soltar el lock) | Cola `ai`. Le pide al agente IA de la empresa la siguiente respuesta (su prompt, su proveedor, su modelo), la guarda en `ai_agent_turns` y despierta al flujo para que la envíe. No le escribe al cliente: se reintenta una vez si el error es pasajero |
| [`ProcessPaymentReport`](../app/Jobs/ProcessPaymentReport.php) | Bloque «Comprobante de pago» (vía `FlowRunner`, al soltar el lock) · botón «Leer comprobante» del chat · «Registrar en ispwatch» | Lee el comprobante con IA, lo verifica, decide y, si toca, le pide el registro a ispwatch. Al terminar despierta al flujo que esperaba |

Cola propia (`config('ai.queue')`) y programa propio de Supervisor
(`converza-ai`, un proceso, en su propio archivo
[converza-ai.conf](../deploy/supervisor/converza-ai.conf)): una lectura tarda
segundos y no puede quedar delante de la ingesta. A diferencia de `RunBotFlow`, **sí** se reintenta tras una
excepción (`tries = 3`, backoff 10 s y 30 s): no le escribe al cliente y retoma
donde quedó. Ver [agente-ia.md](agente-ia.md).

### Scheduler ([routes/console.php](../routes/console.php))

| Comando | Frecuencia | Propósito |
|---|---|---|
| `whatsapp:billing-notify` | cada minuto | Factura generada / recordatorio / suspensión |
| `whatsapp:events-notify` | cada minuto | Bienvenida / pago / falla masiva de router |
| `campaigns:tick` | cada minuto | Promueve campañas agendadas y despacha lotes |
| `flows:tick` | cada minuto | Reanuda las Esperas de los flujos, despierta a las que esperan una tarea vencida (comprobante sin leer a tiempo → revisión) y cierra ejecuciones abandonadas |
| `brain:billing-run` | cada hora, 8 a. m.–8 p. m. (Bogotá) | Cobro automático del SaaS a los ISP: factura, recuerda, corta y reactiva ([core-brain.md §8](core-brain.md)) |
| `brain:expenses-recurring` | diario 06:00 (Bogotá) | Registra los gastos fijos del negocio a los que les llegó el día |
| `media:clean` | domingos 03:00 | Borra medios de más de `MEDIA_CLEANUP_DAYS` días |

Los tres primeros corren **cada minuto** y no una vez al día porque tienen que
honrar la hora exacta que cada ISP configuró en ispwatch. Cuando no hay nada que
hacer cortan temprano con una consulta barata (un `MAX(id)` o una comprobación de
hora), así que el tic en reposo es prácticamente gratis.

Todos usan `withoutOverlapping()` y `onOneServer()`.

---

## 10. Decisiones de diseño y por qué

| Decisión | Alternativa descartada | Razón |
|---|---|---|
| Global scope por `tenant_id` | Base de datos por tenant | Un solo esquema, migraciones únicas, joins baratos; el volumen no justifica sharding |
| Polling de 5 s | WebSockets / Laravel Echo | Sin infraestructura extra (Reverb/Pusher), sin estado de conexión; suficiente para la escala actual |
| Cola `database` | Redis como cola | Redis ya se usa para cache/sesión; la cola en base facilita depurar (`SELECT * FROM jobs`) y sobrevive reinicios |
| ispwatch read-only | API entre ambos productos | ispwatch es un Laravel separado sin API; leer su Postgres es lo más simple y no requiere cambios de su lado |
| `Message.type = 'note'` para notas internas | Tabla aparte | Reutiliza el timeline y el polling del chat sin duplicar lógica; `latestMessage()` las excluye |
| `Message.type = 'system'` para transferencias | Tabla de auditoría | Ídem: el evento se ve en el hilo, donde el agente lo necesita |
| Avisos con `tries` de catch-up | Reintento inmediato | Un ISP caído un día entero recupera sus avisos; la idempotencia por ciclo impide duplicar |
| Build de assets en el runner de CI | `npm run build` en el droplet | El droplet tiene 1 GB de RAM y el OOM-killer mata a Vite |
| La IA solo transcribe comprobantes; reglas fijas deciden; ispwatch registra por API | Un agente con herramientas que registre pagos | Una imagen puede traer instrucciones; con la IA fuera de la decisión, lo peor que logra es un JSON que después se verifica ([agente-ia.md §2](agente-ia.md#2-las-decisiones-y-por-qué)) |
| Cola y worker propios para la IA | Cola `default` | Una ráfaga de comprobantes a principio de mes no puede demorar la ingesta de mensajes |

---

## 11. Estructura del repositorio

```
app/
├── Console/Commands/       # 7 comandos artisan (avisos, campañas, media, tenant:link)
├── Http/
│   ├── Controllers/        # 1 controlador por módulo + Admin/ y Brain/
│   ├── Middleware/         # ResolveTenant, EnsureStaffRole, EnsureSuperadmin, …
│   └── Requests/
├── Jobs/                   # 4 jobs de cola
├── Models/
│   ├── Brain/              # Core Brain (sin BelongsToTenant)
│   ├── Ispwatch/           # espejos read-only
│   └── Concerns/           # BelongsToTenant
├── Observers/              # ConversationObserver (apaga el bot y corta el flujo al asignar)
├── Providers/
└── Services/
    ├── Assignment/         # ConversationAssigner (least-busy)
    ├── Bot/                # IntentDetector, ScheduleWindow (bot clásico)
    ├── Flows/              # Workspace de flujos: motor, bloques, enrutador, validador
    ├── Brain/              # PlanCatalog
    ├── Campaigns/          # AudienceBuilder, CampaignMessageBuilder, WarmupBudget
    ├── Ispwatch/           # IspwatchRepository  ← única puerta a ispwatch
    ├── Notifications/      # EventCatalog        ← única fuente de eventos
    ├── Presence/           # PresenceService
    ├── Templates/          # TemplateRenderer
    └── WhatsAppService.php ← única puerta a Meta

resources/js/
├── Components/             # LinkedText, Logo, MediaViewerModal
├── Layouts/AppLayout.vue   # sidebar, tema, presencia de sesión, FAB de soporte
└── Pages/                  # una carpeta por módulo Inertia

database/migrations/        # 41 migraciones
deploy/                     # DEPLOY.md + config de Supervisor
docs/                       # esta documentación
```

### Los cuatro "cuellos de botella" del diseño

Cuatro archivos concentran, a propósito, todo el acoplamiento externo. Tocar
cualquier integración empieza por uno de ellos:

1. `Services/WhatsAppService.php` — todo lo que sale hacia Meta.
2. `Services/Ispwatch/IspwatchRepository.php` — todo lo que entra desde ispwatch.
3. `Services/Notifications/EventCatalog.php` — qué avisos existen y qué variables tienen.
4. `Services/Brain/PlanCatalog.php` — qué planes comerciales existen y qué límites imponen.

---

## 12. Qué NO tiene el sistema

Saber esto ahorra búsquedas inútiles:

- **No hay API REST pública.** Todo es Inertia (HTML + props JSON con sesión).
- **No hay WebSockets.** Ver §7.
- **No hay verificación de firma del webhook.** `X-Hub-Signature-256` se reenvía
  al forwarder pero no se valida. Ver [mejoras.md](mejoras.md#m-01-el-webhook-no-verifica-la-firma-de-meta).
- **Los tests cubren el Workspace, el cobro, los tickets y los comprobantes**,
  pero `tests/Feature/WhatsAppTest.php` y `ExampleTest.php` siguen probando rutas
  que ya no existen y fallan también en `main` (3 fallos conocidos). Este punto
  decía "no hay tests significativos": dejó de ser cierto con el Workspace de
  flujos. Ver [mejoras.md](mejoras.md#m-02-la-suite-de-tests-está-muerta).
- **No hay rate limiting** en las rutas de escritura.
- **No hay soft-deletes** en `conversations` / `messages`: `ChatController::destroy`
  borra de verdad.
