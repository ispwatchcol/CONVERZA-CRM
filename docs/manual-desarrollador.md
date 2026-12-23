# Manual de desarrollador

> **En una frase:** cómo levantar Converza en tu máquina, dónde tocar cada cosa,
> qué convenciones respetar y cómo depurar lo que se rompe.

Antes de leer esto conviene haber leído [arquitectura.md](arquitectura.md).

---

## 1. Requisitos

| Herramienta | Versión | Notas |
|---|---|---|
| PHP | 8.2+ | Extensiones: `pdo_pgsql`, `gd` (compresión de imágenes), `mbstring`, `openssl` |
| Composer | 2.x | |
| Node | 18+ (CI usa 20) | |
| Git | — | |
| ffmpeg | opcional en local | Necesario solo para **grabar** notas de voz desde el navegador |
| ngrok | opcional | Para recibir webhooks reales en local ([§7](#7-recibir-webhooks-reales-en-local)) |

Verificación rápida:

```powershell
php -v
php -m | Select-String "pdo_pgsql|gd|mbstring"
node -v ; composer -V
```

Si falta `pdo_pgsql` la app no arranca: la conexión por defecto es Postgres.
Si falta `gd`, las imágenes entrantes se guardan sin comprimir (no rompe nada,
solo consume más disco — `WhatsAppService::compressImage` lo detecta y sigue).

---

## 2. Instalación

```powershell
git clone <repo> CONVERZA-CRM
cd CONVERZA-CRM

composer install
npm install

Copy-Item .env.example .env
php artisan key:generate
```

Después edita `.env` con las credenciales reales (ver [§3](#3-configuración-del-entorno))
y corre:

```powershell
php artisan migrate
```

Atajo: `composer setup` hace install + key + migrate + build de una.

### Levantar el entorno

```powershell
npm run dev          # Laravel (:8000) + Vite, vía concurrently
```

Si además necesitas la cola y los logs en vivo (recomendado cuando trabajas con
webhooks, bot o campañas):

```powershell
composer dev         # server + queue:listen + pail (logs) + vite, 4 paneles
```

> Con `npm run dev` **la cola no corre**. Los mensajes entrantes se encolan y no
> se procesan hasta que levantes un worker. Es la causa #1 de "el webhook llega
> pero el chat no muestra nada" en local.

Abre <http://127.0.0.1:8000>.

---

## 3. Configuración del entorno

### 3.1 La advertencia importante

⚠️ **El `.env` local de este proyecto apunta históricamente a la base de datos
de PRODUCCIÓN** (Supabase, schema `converza`) con `APP_DEBUG=true`.

Consecuencias:

- Cualquier `migrate`, `tinker` o borrado que hagas afecta a clientes reales.
- Para reproducir un bug con datos reales, envuélvelo en transacción:

```php
DB::beginTransaction();
// … reproducir …
DB::rollBack();
```

Si quieres un entorno seguro, no hay un schema de desarrollo en Postgres
(`converza_dev` se retiró el 19/11/2026, ver §4): usa las pruebas (SQLite en
memoria) o la copia aislada con SQLite (`APP_ENV=demolocal`). Para confirmar a qué
schema apunta tu `.env`:

```powershell
php artisan tinker --execute="echo config('database.connections.pgsql.search_path');"
```

### 3.2 Variables por bloque

**Aplicación**

| Variable | Para qué |
|---|---|
| `APP_URL` | URL local (`http://127.0.0.1:8000`) |
| `APP_PUBLIC_URL` | URL **canónica del SaaS**, igual en todos los entornos. La usa `/settings` para mostrar la "Webhook URL para Meta" |
| `APP_DEBUG` | `true` solo en local |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` | Notificaciones push. Vacías = push apagado (lo normal en local). En prod las genera el deploy |
| `AUTH_REMEMBER_MINUTES` | Duración de «Mantener la sesión abierta». Por defecto 129600 (90 días) |

**Base de datos principal (Converza)**

| Variable | Valor |
|---|---|
| `DB_CONNECTION` | `pgsql` |
| `DB_SEARCH_PATH` | `converza` (el único schema que se mantiene; `converza_dev` se retiró el 19/11/2026) |
| `DB_SSLMODE` | `require` en Supabase |

**Base de datos externa (ispwatch, read-only)**

`ISPWATCH_DB_HOST`, `_PORT`, `_DATABASE`, `_USERNAME`, `_PASSWORD`, `_SSLMODE`.
El usuario debería ser `converza_reader` (SELECT-only) — ver
[ispwatch-readonly.sql](ispwatch-readonly.sql).

**WhatsApp (solo tenant `default`)**

| Variable | Para qué |
|---|---|
| `WHATSAPP_API_URL` | `https://graph.facebook.com/v20.0/<PHONE_NUMBER_ID>` |
| `WHATSAPP_API_TOKEN` | Token permanente de Meta |
| `WHATSAPP_APP_SECRET` | Secreto de la app (hoy no se usa para validar firmas) |
| `WHATSAPP_VERIFY_TOKEN` | Token del handshake del webhook |
| `WHATSAPP_GRAPH_VERSION` | Default `v20.0` |
| `WEBHOOK_FORWARD_URL` | Solo en prod: reenvía webhooks a tu ngrok |

Los demás tenants **no** usan estas variables: sus credenciales viven cifradas en
la tabla `tenants` y se editan desde `/settings`.

**Medios** — `MEDIA_DISK`, `MEDIA_DOWNLOAD_TYPES`, `MEDIA_COMPRESS_IMAGES`,
`MEDIA_MAX_WIDTH`, `MEDIA_JPEG_QUALITY`, `MEDIA_CLEANUP_DAYS`, `FFMPEG_PATH`.
Ver [config/media.php](../config/media.php).

**Avisos automáticos** — todo el bloque `WHATSAPP_BILLING_NOTIFY_*` y
`WHATSAPP_EVENTS_NOTIFY_*` en [config/services.php](../config/services.php).
Detalle en [avisos-automaticos.md](avisos-automaticos.md).

**Campañas** — `CAMPAIGNS_DEFAULT_THROTTLE_PER_MINUTE`,
`CAMPAIGNS_OPT_OUT_KEYWORDS`, `CAMPAIGNS_WARMUP_*`.
Ver [config/campaigns.php](../config/campaigns.php).

**IA y comprobantes de pago** — ver [config/ai.php](../config/ai.php) y
[agente-ia.md](agente-ia.md).

| Variable | Para qué |
|---|---|
| `AI_ENABLED` | Interruptor general. `false` por defecto: nada sale al proveedor. **En local déjalo en `false`**: con el `.env` apuntando a producción, una lectura de prueba gastaría de verdad |
| *(sin llave en el `.env`)* | La llave de IA y el proveedor son **de cada empresa** (`tenants.ai_api_key` / `ai_provider`, Configuración → Pagos e IA). Para probar en local, cárgalas en un tenant de prueba |
| `XAI_MODEL`, `XAI_REASONING_EFFORT` | xAI (Responses API). `grok-4.3` y `low` por defecto |
| `OPENAI_MODEL`, `OPENAI_PRICE_INPUT`, `OPENAI_PRICE_OUTPUT` | OpenAI. `gpt-5-mini` por defecto; los precios son para estimar el gasto, porque OpenAI no lo informa |
| `AI_QUEUE` | Cola de las lecturas (`ai`). Exige el programa `converza-ai` de Supervisor |
| `AI_DEFAULT_MONTHLY_BUDGET_USD` | Tope mensual por empresa si ella no se puso uno. `0` (por defecto) = sin tope: el gasto es de su llave |
| `AI_RECEIPT_*` | Confianza mínima, antigüedad máxima, plazo de la tarea, tope y frecuencia del registro automático |
| `ISPWATCH_API_URL`, `ISPWATCH_API_TIMEOUT` | API de ispwatch: registrar pagos y traer el `{{link_pago}}` de los avisos. La credencial es por empresa (`tenants.ispwatch_api_token`, Admin → Tenants) |

---

## 4. Migraciones

> **Desde el 19/11/2026 las migraciones van solo al schema `converza`, y las corre
> el deploy.** El schema `converza_dev` quedó **retirado**: nadie lo usa, no se
> migra más y queda atrás a propósito.

Laravel guarda la tabla `migrations` **por schema** y `php artisan migrate` solo
aplica al del `DB_SEARCH_PATH` activo. Hasta noviembre de 2026 había un segundo
schema, `converza_dev`, y la regla era correr cada migración en los dos (se
olvidó varias veces: de ahí el comentario «CORRER EN AMBOS schemas» que todavía
traen las migraciones viejas; ya no aplica). Con la mudanza a un Supabase propio
(02/11/2026), `converza` se fue al proyecto nuevo y `converza_dev` quedó en el
viejo; el 19/11/2026 se decidió no mantenerlo más.

Para probar sin tocar producción no hace falta un schema de desarrollo: las
pruebas corren en SQLite en memoria (`php artisan test`), y para ver una
pantalla hay una copia aislada con SQLite (`APP_ENV=demolocal` + `.env.demolocal`,
servida con `php -S` desde `public/`, nunca con `artisan serve`).

Si algún día vuelve a haber un entorno de desarrollo en Postgres, hay que migrarlo
aparte con `DB_SEARCH_PATH=<schema> php artisan migrate --force` (con la config
**sin** cachear: en el droplet, `config:clear` antes y `config:cache` después).

En producción el deploy corre `php artisan migrate --force` con el
`DB_SEARCH_PATH` del `.env` del droplet (`converza`).

### Cómo escribir una migración aquí

- Nombre: `AAAA_MM_DD_NNNNNN_descripcion.php`.
- Clase anónima (`return new class extends Migration`), estilo Laravel 11+.
- Ya no lleva el comentario «CORRER EN AMBOS schemas» (ver arriba): basta con que
  la corra el deploy.
- `down()` real, no vacío.
- Si la migración hace **backfill** de datos, que sea **idempotente**: comprobar
  antes de insertar. Ejemplo modelo:
  [2026_06_17_000002_create_campaign_sequences_tables.php](../database/migrations/2026_06_17_000002_create_campaign_sequences_tables.php).
- Cuidado con `enum` en Postgres: alterar un `CHECK` existente es doloroso. Las
  columnas de estado nuevas se declaran como `string(20)` a propósito (ver
  `campaign_recipients.enrollment_status`).

---

## 5. Mapa: "quiero cambiar X, ¿dónde toco?"

| Quiero… | Backend | Frontend |
|---|---|---|
| Cambiar la bandeja de chat | [`ChatController`](../app/Http/Controllers/ChatController.php) | [`Pages/Chat/Index.vue`](../resources/js/Pages/Chat/Index.vue) |
| Cambiar cómo se interpreta un mensaje entrante | [`ProcessIncomingWhatsAppMessage::buildAttributes`](../app/Jobs/ProcessIncomingWhatsAppMessage.php) | — |
| Agregar un tipo de mensaje de WhatsApp | ídem, nuevo `case` en el `switch` | render en `Chat/Index.vue` |
| Cambiar el bot clásico | [`HandleBotResponse`](../app/Jobs/HandleBotResponse.php) + [`IntentDetector`](../app/Services/Bot/IntentDetector.php) · ver [bot.md](bot.md) | [`Pages/Settings/Bot.vue`](../resources/js/Pages/Settings/Bot.vue) |
| Cambiar el horario o los pasos del bot clásico | [`BotSetting`](../app/Models/BotSetting.php) (`respondsAt()`, `defaults()`) + [`BotSettingsController`](../app/Http/Controllers/BotSettingsController.php). La franja vive en [`ScheduleWindow`](../app/Services/Bot/ScheduleWindow.php), compartida con los flujos | ídem |
| Cambiar cómo se ejecutan los flujos | [`FlowEngine`](../app/Services/Flows/FlowEngine.php) (intérprete) · [`FlowRunner`](../app/Services/Flows/FlowRunner.php) (lock, bandeja, persistencia) · ver [workflows-bot.md](workflows-bot.md) | — |
| Cambiar qué flujo atiende un mensaje | [`BotDispatcher`](../app/Services/Flows/BotDispatcher.php) | — |
| Agregar o cambiar un bloque de los flujos | `app/Services/Flows/Nodes/*` + [`NodeRegistry`](../app/Services/Flows/NodeRegistry.php) · ver §6.4 | [`nodeCatalog.js`](../resources/js/Components/Flows/nodeCatalog.js) + [`NodeInspector.vue`](../resources/js/Components/Flows/NodeInspector.vue) |
| Cambiar qué impide publicar un flujo | [`FlowValidator`](../app/Services/Flows/FlowValidator.php) | — |
| Cambiar las plantillas de arranque de flujos | [`FlowTemplates`](../app/Services/Flows/FlowTemplates.php) | — |
| Cambiar el editor de flujos | [`FlowController`](../app/Http/Controllers/FlowController.php) | [`Pages/Flows/Editor.vue`](../resources/js/Pages/Flows/Editor.vue) (lienzo Vue Flow) + `Components/Flows/*` |
| Agregar un aviso automático | [`EventCatalog`](../app/Services/Notifications/EventCatalog.php) + el comando correspondiente | `Settings/Index.vue` (aparece solo) |
| Agregar una variable a un aviso | `EventCatalog::events()` + `resolveValues()` | automático |
| Cambiar plantillas de Meta | [`TemplateController`](../app/Http/Controllers/TemplateController.php) | [`Pages/Templates/Index.vue`](../resources/js/Pages/Templates/Index.vue) |
| Cambiar qué se le pide a la IA de un comprobante | [`ReceiptReader`](../app/Services/Payments/ReceiptReader.php) (prompt y JSON schema) + [`ReceiptReading`](../app/Services/Payments/ReceiptReading.php) (saneo) | — |
| Cambiar cuándo un comprobante se registra solo | [`ReceiptVerifier`](../app/Services/Payments/ReceiptVerifier.php) (las verificaciones) + [`PaymentReportProcessor`](../app/Services/Payments/PaymentReportProcessor.php) (la decisión) · ver [agente-ia.md §4](agente-ia.md#4-las-verificaciones-y-la-política-de-registro-automático) | — |
| Cambiar «Pagos reportados» | [`PaymentReportController`](../app/Http/Controllers/PaymentReportController.php) | [`Pages/Payments/Index.vue`](../resources/js/Pages/Payments/Index.vue) |
| Cambiar los medios de pago | [`PaymentChannelController`](../app/Http/Controllers/PaymentChannelController.php) + [`PaymentChannels`](../app/Services/Payments/PaymentChannels.php) | `Settings/Index.vue` (sección Medios de pago) |
| Agregar un proveedor de IA | Una clase que implemente [`AiProvider`](../app/Services/Ai/AiProvider.php) + el `match` de `AppServiceProvider::register()` | — |
| Cambiar campañas | [`CampaignController`](../app/Http/Controllers/CampaignController.php), `Services/Campaigns/*` | `Pages/Campaigns/*` |
| Cambiar métricas | [`MetricsController`](../app/Http/Controllers/MetricsController.php) | [`Pages/Metrics/Index.vue`](../resources/js/Pages/Metrics/Index.vue) |
| Cambiar planes comerciales | [`PlanCatalog`](../app/Services/Brain/PlanCatalog.php) | automático |
| Agregar una ruta | [`routes/web.php`](../routes/web.php) | `route('nombre')` disponible vía Ziggy |
| Agregar un ítem al menú | — | `navItems` en [`AppLayout.vue`](../resources/js/Layouts/AppLayout.vue) |
| Cambiar el manual dentro de la app | — | [`Pages/Manual/Index.vue`](../resources/js/Pages/Manual/Index.vue) |
| Cambiar el logo o los íconos | — | [`Components/Logo.vue`](../resources/js/Components/Logo.vue) (el de la app) · `public/favicon.svg` y `favicon.ico` · `public/icons/` (app instalada, iPhone y el `badge-96` de los avisos en Android) · originales en `public/brand/` · ver §6.2 |

---

## 6. Convenciones del repositorio

### 6.1 Backend

**Controladores delgados, servicios gordos.** La lógica de dominio vive en
`app/Services`. Un controlador valida, delega y devuelve `Inertia::render` o
`back()`.

**Inyección por constructor con promoción:**

```php
public function __construct(
    protected WhatsAppService $whatsappService,
    protected IspwatchRepository $ispwatch,
    protected PresenceService $presence,
) {}
```

**Props pesadas como closures.** Si una prop de Inertia hace una consulta cara y
no se necesita en cada poll, entrégala como `fn () => …`.

```php
return Inertia::render('Chat/Index', [
    'conversations' => $conversations,              // siempre
    'ispwatchCustomer' => fn () => $resolve()[0],   // solo si la respuesta la incluye
]);
```

> El comentario decía «solo en carga completa» y ya no es cierto: desde CON-73,
> **abrir un chat también es una carga parcial** que sí pide `ispwatchCustomer`.
> Lo que decide es el `only` de cada petición, no si la visita es completa.

**El `only` de cada petición del chat** (`resources/js/Pages/Chat/Index.vue`):

| Acción | Qué pide |
|---|---|
| Abrir una conversación | `CHAT_SWITCH_PROPS` — el hilo, la ficha y la lista |
| Cambiar de chip de filtro | lista + `filter` + `filterCounts` |
| Buscar / «Cargar más» | solo la lista y su estado (`search`, `listLimit`, `hasMoreConversations`) |
| Poll de 5 s | lista, `activeChat`, `staffMembers`, `presence`, `serviceWindowExpiresAt` |

Cadenas para grepear cuando algo de la bandeja se comporte raro:
`CONVERSATIONS_PER_PAGE`, `list_limit`, `phonesMatchingName`, `X-Converza-Poll`,
`pendingConversationId`, `CHAT_SWITCH_PROPS`.

**«No me deja enviar el mensaje»** → `cortarSiEstaFueraDeVentana`. El servidor
corta el texto libre fuera de la ventana de 24 h cuando la petición no trae
`out_of_window_ack` (CON-77). La ventana se calcula en **un solo sitio**,
`Conversation::serviceWindowExpiresAt()`; si el navegador y el servidor no
coinciden, el sospechoso es un entrante que no se registró —no dos cálculos
distintos, porque ya no los hay. Cadenas: `out_of_window_ack`, `out_of_window`,
`serviceWindowIsOpen`.

**`X-Converza-Poll`** distingue el refresco de fondo de una navegación del asesor.
Hizo falta cuando abrir un chat pasó a ser parcial: hasta entonces `$isPartialReload`
alcanzaba para decir «esto es el poll», y de eso colgaba la excepción que le deja
al agente reasignado seguir viendo el hilo que ya tiene abierto. Sin la cabecera,
esa excepción se habría extendido a abrir cualquier hilo del tenant.

**Validación tenant-aware:**

```php
Rule::exists('conversations', 'id')->where('tenant_id', $tenantId)
```

**Route-model binding + guard explícito:**

```php
public function reopen(Conversation $conversation)
{
    abort_if($conversation->tenant_id !== app('tenant')->id, 403);
    …
}
```

**`updateQuietly()` cuando el observer no debe dispararse.** El
`ConversationObserver` apaga el bot al asignar; si el propio bot actualiza la
conversación con `update()` normal entra en bucle.

**Comentarios en español, explicando el *porqué*.** El estilo de este repo no es
comentar lo obvio, es dejar escrito el motivo de una decisión no evidente —
sobre todo si viene de un bug real. Ejemplo del código actual:

```php
// Las reacciones quedan afuera: el webhook las guarda como entrantes
// (status='received'), así que un 👍 del cliente a nuestra propia respuesta
// devolvía la conversación al verde como si tuviera algo pendiente.
```

Ese comentario vale más que el código que documenta. **Mantén ese estándar.**

### 6.2 Frontend

- Vue 3 `<script setup>`, sin Options API.
- Tailwind 4 con tokens semánticos (`bg-sidebar`, `text-accent`, `bg-sidebar-hover`).
- Formularios con `useForm` de Inertia.
- Iconos: SVG inline de Heroicons, no librería externa.
- Los estados de carga se manejan con `form.processing`.
- El tema (claro/oscuro/sistema) vive en `localStorage` bajo `converza-theme` y
  lo aplica `AppLayout.vue` añadiendo la clase `dark` al `<html>`.
- **Logo.** Dos burbujas en diálogo: la de atrás en el azul de ispwatch (el ISP),
  la de adelante cian → verde (su cliente). `Components/Logo.vue` lo dibuja en
  SVG inline, sin cuadro de fondo, y se ve igual sobre el `bg-sidebar` que sobre
  claro. Cada instancia usa ids propios (`useId()`): el login monta dos logos y
  uno queda en `display:none` según el ancho; con ids compartidos el navegador
  tomaría el degradado del oculto y el visible se pintaría vacío.
  - Originales en `public/brand/`: `icon.svg` (el símbolo), `app-icon.svg` (sobre
    el azul marino `#0F1E35` del app icon de ispwatch) e `icon-mono.svg`.
  - Los PNG de `public/icons/` y el `favicon.ico` salen de esos SVG. El favicon
    es una variante con la separación entre burbujas más gruesa y sin brillo,
    para que se lea a 16 px. El `badge-96.png` es la silueta en blanco: Android
    solo usa su transparencia.
  - Al cambiarlos, sube el `?v=` en `app.blade.php`, `public/manifest.json` y
    `public/sw.js`: los navegadores guardan los íconos aparte y por mucho tiempo.

### 6.4 Agregar un bloque a los flujos del bot

Un bloque son tres piezas que tienen que coincidir:

1. **Backend**: una subclase de [`NodeType`](../app/Services/Flows/Nodes/NodeType.php)
   en `app/Services/Flows/Nodes/`, registrada en `NodeRegistry`. Declara:
   - `outputs($data)`: sus salidas (el `sourceHandle` de las conexiones). Toda
     salida tiene que estar conectada para publicar.
   - `validate()`: su configuración. Señala el bloque con `Issue::error($msg, $node['id'])`.
   - `enter()` (y `receive()` si espera al cliente, `resume()` si es una espera
     o una tarea): devuelve un `Step` (`next`, `waitInput`, `waitTimer`,
     `waitTask`, `end`). Si el bloque necesita algo lento y de un tercero, va
     como **tarea** (`Step::waitTask`), nunca dentro del job del flujo; el tipo
     de tarea se registra en `FlowRunner::queueTask()`. Ejemplo:
     [`ReceiptNode`](../app/Services/Flows/Nodes/ReceiptNode.php) y
     [workflows-bot.md, «Tareas»](workflows-bot.md#tareas-lo-lento-va-a-otra-cola).
   - `waitsForInput()`, `waitMinutes()`, `sendsMessage()`, `definesVariables()`,
     `texts()`: los usa el validador para ciclos, la ventana de 24 h y las variables.
   - **Todo lo que toca el mundo, por `$ex->io`** (`FlowIO`). Nunca HTTP ni
     escrituras directas: así el simulador lo ejecuta sin efectos.
2. **Editor**: su tarjeta en [`nodeCatalog.js`](../resources/js/Components/Flows/nodeCatalog.js)
   (`NODE_TYPES`, `defaultData`, `summaryOf`) y **`outputsOf` idéntico a
   `outputs()` del backend**: si dibujan salidas distintas, el admin conecta cosas
   que el motor nunca recorre. Su formulario en `NodeInspector.vue`.
3. **Pruebas**: el comportamiento en `tests/Feature/Flows/FlowEngineTest.php` y su
   validación en `tests/Unit/Flows/FlowValidatorTest.php`.

> En las plantillas Vue no escribas `}}` dentro de una interpolación: el parser
> corta en el primer `}}` aunque esté dentro de un string. Para mostrar una
> `{{variable}}` literal usa `v-text` con un helper, como `NodeInspector.vue`.

### 6.3 Nombres

- Tablas y columnas: `snake_case`, plural para tablas.
- Rutas nombradas: `modulo.accion` (`chat.conversations.assign`).
- Páginas Inertia: `Modulo/Accion` en PascalCase (`Campaigns/Create`).
- Claves de evento de aviso: `snake_case` y **coinciden** con
  `BillingNotificationLog::KIND_*`.

---

## 7. Recibir webhooks reales en local

Meta solo admite **una** URL de webhook por app. El flujo es:

```
Meta ──► Producción ──(reenvía)──► tu ngrok ──► tu localhost:8000
```

**1. Levanta local con cola:**
```powershell
composer dev
```

**2. Expón el puerto:**
```powershell
.\ngrok.exe http 8000
# Copia la URL https://xxxx.ngrok-free.app
```

**3. Activa el forwarder en producción:**
```bash
ssh deploy@159.223.140.27
nano /var/www/converza-crm/.env
# WEBHOOK_FORWARD_URL=https://xxxx.ngrok-free.app/webhook
cd /var/www/converza-crm && php artisan config:cache
```

**4. Prueba** enviando un WhatsApp al número. Deberías ver:

| Dónde | Qué |
|---|---|
| Log crudo de prod | una línea nueva en `storage/logs/webhook-raw-<hoy>.log` |
| Consola de ngrok | `POST /webhook` |
| Log local (pail) | El mismo mensaje procesado |

**5. Apágalo al terminar** (`WEBHOOK_FORWARD_URL=` vacío + `config:cache`).
Si lo dejas encendido, producción sigue gastando 3 s de timeout por webhook
intentando alcanzar una URL muerta.

El reenvío es *best-effort*: `WhatsAppController::forwardWebhook` usa timeout de
3 s y traga la excepción. Nunca puede tumbar producción.

---

## 8. Alta de un tenant nuevo

Proceso completo para incorporar un ISP:

**1. Crear el tenant** — como superadmin, en `/admin/tenants` (o vía tinker).

**2. Crear el usuario admin del tenant**

```php
User::create([
    'tenant_id' => $tenantId,
    'name'      => 'Admin del ISP',
    'email'     => 'admin@isp.com',
    'password'  => 'contraseña',   // el cast 'hashed' la encripta
]);
```

Luego créale su `StaffMember` con `role = 'admin'` (o entra al chat una vez: el
`ChatController` autocrea el staff con rol `agent`, y después lo promueves desde
`/staff`).

**3. Vincular con ispwatch** (si el ISP usa ispwatch):

```bash
php artisan tenant:link --list       # ver estado actual
php artisan tenant:link 1 17         # Converza #1 ↔ ispwatch #17
php artisan tenant:link 1 --unlink   # desvincular
```

El comando valida que el `ispwatch_tenant_id` exista de verdad, avisa si otro
tenant ya lo usa e invalida el cache para que el cambio se vea al instante.

**4. Configurar WhatsApp** — el admin del ISP entra a `/settings` → WhatsApp e
ingresa Phone Number ID, Business Account ID, Access Token, App Secret y Verify
Token. El botón **Probar conexión** valida contra Graph API sin enviar mensajes.

**5. Suscribir el número al webhook en Meta**, apuntando a
`https://converza-crm.duckdns.org/webhook` con el verify token del tenant. Campo
obligatorio: `messages`.

**6. Sincronizar plantillas** desde `/templates` → *Sincronizar*.

**7. Activar avisos** (opcional) en `/settings` → Avisos: asignar plantilla a
cada evento y encenderlo.

---

## 9. Depuración

### 9.1 Logs

```powershell
# local
Get-Content storage\logs\laravel.log -Wait
php artisan pail            # más legible, incluido en `composer dev`
```

```bash
# producción
tail -f /var/www/converza-crm/storage/logs/laravel.log
sudo tail -f /var/log/supervisor/converza-worker.log
```

Cadenas útiles para grepear:

| Cadena | Significa |
|---|---|
| `inbound` en `webhook-raw-*.log` | Llegó un webhook (cuerpo crudo completo). **No está en `laravel.log`**: va a su propio canal, con nivel fijo, para que `LOG_LEVEL=warning` no lo descarte |
| `falló el despacho; el payload quedó en webhook-raw.log` | El webhook entró pero no se pudo procesar (BD o Redis caídos). Se repara solo con `webhooks:reconcile` |
| `Webhook sin identidad de remitente: ni teléfono ni BSUID` | Payload raro: Meta no mandó ni `from` ni `from_user_id`. Es el único caso en que un mensaje se descarta |
| `Contacto duplicado: la misma persona tiene ficha por teléfono y por BSUID` | El cliente escribió antes con el número oculto y ahora con teléfono. Dos fichas, una persona → `conversations:merge-duplicates` |
| `Reconciliación de webhooks: se encontraron mensajes sin guardar` | Hubo huecos y se reprocesaron |
| `Reconciliación de webhooks: no corrió durante un rato largo` | El scheduler estuvo parado ≥15 min: el servidor o la base se cayeron. **Es la alerta de caída**, y salta aunque no se pierda ningún mensaje |
| `Reconciliación de webhooks: la marca de agua excede el tope` | El corte duró más que `--max-horas`; puede quedar un hueco sin reparar antes de ese punto → `webhooks:replay` |
| `ningún tenant coincide con phone_number_id/WABA` | El número no está en ningún tenant activo |
| `WhatsApp API Error` / `sendTemplate Error` | Meta rechazó el envío (el body trae el motivo) |
| `WhatsApp message type without explicit handler` | Tipo de mensaje nuevo sin `case` propio |
| `Duplicate webhook job ignored` | Meta reintentó; idempotencia funcionando |
| `cannot decrypt tenant access token` | `APP_KEY` cambió o el token se guardó en claro |
| `ffmpeg audio transcode failed` | Falta ffmpeg o el audio está corrupto |
| `no se pudo guardar copia local` | Permisos de `storage/app/public` |
| `Push: notificación enviada` | Aviso push entregado al servicio push (nivel `info`: en prod no se ve) |
| `Push: suscripción vencida, se borra` | El servicio push dijo 404/410: el dispositivo ya no existe. Normal |
| `Push: el servicio push rechazó la notificación` | 400/403 = casi siempre llaves VAPID distintas a las de la suscripción |
| `Push: no se pudo enviar` | Red caída o llaves del navegador corruptas |

### 9.2 Cola

```powershell
php artisan queue:work --once      # procesar un job y ver el error en pantalla
php artisan queue:failed           # jobs fallidos
php artisan queue:retry all
php artisan queue:flush            # limpiar fallidos
```

```php
// ¿cuántos jobs pendientes?
// OJO: en producción la cola es REDIS, así que DB::table('jobs')->count()
// siempre devuelve 0. Queue::size() funciona con cualquier driver.
Illuminate\Support\Facades\Queue::size();
```

### 9.3 Cache de ispwatch

`IspwatchRepository` cachea 60 s las consultas de UI. Si cambiaste datos en
ispwatch y no se reflejan:

```powershell
php artisan cache:clear
```

Las consultas de batch (avisos) **no** están cacheadas: si un aviso usa datos
viejos, el problema no es el cache.

### 9.4 Probar avisos sin enviar nada

Todos los comandos de aviso tienen `--dry-run` y filtros:

```powershell
php artisan whatsapp:billing-notify --dry-run --tenant=1
php artisan whatsapp:billing-notify --dry-run --tenant=1 --customer=1234
php artisan whatsapp:billing-notify --dry-run --date="2026-08-15 09:00"
php artisan whatsapp:events-notify  --dry-run --tenant=1 --event=payment_registered
```

`--date` simula la corrida en la hora local del ISP, lo que permite probar el día
de facturación sin esperar al mes que viene.

### 9.5 Verificar credenciales de WhatsApp desde tinker

```php
$t = App\Models\Tenant::find(1);
$wa = app(App\Services\WhatsAppService::class)->forTenant($t);
$wa->checkConnection();     // ['connected' => true, 'reason' => 'ok']
$wa->accountHealth(true);   // quality_rating, messaging_limit_tier, …
```

### 9.6 «¿Está mal mi `.env` o está caído el servicio?»

```bash
php artisan deploy:verify
```

Comprueba las **dos** conexiones de Postgres (`pgsql` e `ispwatch`), Redis y que
`storage/logs` sea escribible. Imprime el motivo completo de cada falla —con
conexión, host y puerto— y sale con código 1 si algo no responde.

Es el mismo `HealthChecker` que sirve `GET /health`, a propósito: si el deploy
comprobara menos cosas que el monitoreo, volveríamos al caso de la conexión
`ispwatch` con la contraseña vieja pasando desapercibida. La diferencia es que
`/health` **oculta** el detalle de la excepción, porque es una ruta pública y ese
mensaje trae host y usuario; en consola sí se imprime, que es donde hace falta.

Corre solo en cada despliegue y hace fallar el workflow si algo está mal. Para
rotar credenciales a mano, ver
[operaciones.md §6 bis](operaciones.md#6-bis-rotar-credenciales-sin-tumbar-producción).

Para revisar la suscripción del webhook en Meta (solo lectura):

```php
$token = $t->wa_access_token;
Http::withToken($token)
    ->get("https://graph.facebook.com/v20.0/{$t->wa_business_account_id}/subscribed_apps")
    ->json();
```

Si `data` viene vacío, el número no está suscrito y **no llegará ningún mensaje
entrante** aunque los envíos salgan bien.

### 9.6 Reproducir con datos de producción sin romper nada

```php
DB::beginTransaction();
try {
    // … código que quieres probar …
} finally {
    DB::rollBack();
}
```

---

## 10. Testing

```powershell
composer test        # config:clear + artisan test
php artisan test --filter=NombreDelTest
php artisan test tests/Feature/Flows tests/Unit/Flows   # el Workspace de flujos
php artisan test tests/Feature/Payments tests/Unit/Payments   # comprobantes con IA
```

Las de comprobantes ([`PaymentsTestCase`](../tests/Feature/Payments/PaymentsTestCase.php))
simulan todo lo externo —xAI, la API de ispwatch, la descarga del medio desde
Meta— y reemplazan `IspwatchRepository` por uno en memoria. Además apuntan la
conexión `ispwatch` a un SQLite vacío: si algún camino se saltara el repositorio
falso, la prueba revienta en vez de leer la base real del `.env`.

Las pruebas corren contra **SQLite en memoria** (`phpunit.xml`), nunca contra la
base del `.env` —que en local es la de producción—. Como las migraciones son de
Postgres, cada prueba arma a mano el esquema mínimo que necesita (ver
`VentanaDeServicioTest`, `MensajeSinTelefonoTest`). Las de flujos además corren
**la migración real** de sus tablas (`FlowsTestCase`), así que también la prueban.

Patrones que ya sirvieron:

- `Http::fake()` para Graph API, con un `wamid` distinto por respuesta (la columna
  `wa_message_id` es única).
- La cola corre en `sync`: para probar carreras (mensajes en ráfaga), `Queue::fake()`
  y ejecutar los jobs a mano en el orden que interese.
- `Message::create()` ignora `created_at`: para un mensaje "viejo", `forceFill` +
  `saveQuietly`.
- **Push:** `phpunit.xml` deja las llaves VAPID vacías, así que ninguna prueba sale
  a FCM. `NotificacionesPushTest` cambia `WebPushSender` por uno falso que anota
  lo que habría enviado, y prueba el envío real (firma + cifrado) con un cliente
  Guzzle simulado. En Windows esa prueba necesita
  `$env:OPENSSL_CONF = "C:\Users\User\php82\extras\ssl\openssl.cnf"`: el PHP
  portable no crea llaves EC sin un `openssl.cnf` (sin él, la prueba se salta).
- Para ver la campana en un navegador: con llaves VAPID en el `.env` de la demo
  local, y en un perfil **normal** — Chrome no tiene push en incógnito, y los
  contextos de Playwright lo son salvo `launchPersistentContext`.
- Antes de dar por buena una prueba nueva, rompé a propósito lo que cubre y
  confirmá que falla.

> Antes decía "la suite no sirve". Ya no es cierto: hay pruebas de ventana de 24 h,
> mensajes sin teléfono, tickets, reconciliación y flujos. Siguen fallando
> `ExampleTest` y `WhatsAppTest` (scaffold y una ruta que no existe); la cobertura
> que falta está en [mejoras.md M-02](mejoras.md#m-02-la-suite-de-tests-está-muerta).

La verificación final sigue siendo manual para lo que toca a Meta:

1. `composer dev`
2. Enviar un WhatsApp al número de pruebas
3. Confirmar que aparece en `/chat`, responder, y verificar que llega

---

## 11. Estilo de commits y ramas

Ramas observadas en el repo: `main` (producción), `pruebas`, y ramas por
funcionalidad (`feature/router-outage`, `feature/document-send-and-preview`,
`chat-filters`).

Formato de commit habitual del proyecto (Conventional Commits, mensaje en
español):

```
feat: catálogo de planes SaaS + corte de servicio + cross-link de cuentas
fix: envío de documentos (PDF) y links clickeables en el chat
add: Columna raw_metadata añadida a la tabla de messages
```

**Flujo:** rama de feature → PR a `main` → merge → GitHub Actions despliega solo.

⚠️ Cada push a `main` **despliega a producción**. No hay ambiente de staging.

---

## 12. Deploy (resumen)

Automático vía [.github/workflows/deploy.yml](../.github/workflows/deploy.yml):

1. El runner de GitHub hace `npm ci && npm run build` (el droplet tiene 1 GB de
   RAM y el OOM-killer mata a Vite).
2. `rsync --delete` sube `public/build/` al droplet.
3. Por SSH: `git reset --hard <sha>`, `composer install --no-dev`,
   `migrate --force`, `config:cache`, `route:cache`, reload de PHP-FPM y restart
   de los workers de Supervisor.

`concurrency: deploy-production` garantiza un deploy a la vez.

Detalle completo, setup inicial del servidor y fallback manual en
[operaciones.md](operaciones.md) y [../deploy/DEPLOY.md](../deploy/DEPLOY.md).

---

## 13. Errores clásicos al desarrollar aquí

| Síntoma | Causa | Solución |
|---|---|---|
| El webhook llega pero nada aparece en el chat | La cola no corre | `composer dev` en vez de `npm run dev` |
| `relation "X" does not exist` | La migración no corrió (o el `.env` apunta a otro schema, p. ej. el retirado `converza_dev`) | Revisar `DB_SEARCH_PATH=converza` y `php artisan migrate:status` |
| El chat muestra datos de otro tenant | Job sin rebindar el tenant | Aplicar el patrón forget/bind/finally |
| El sidebar de ispwatch muestra datos viejos | Cache de 60 s | `php artisan cache:clear` |
| Enviar imagen da 500 en producción | `storage/app/public` sin permisos de `www-data` | Ver [operaciones.md](operaciones.md#permisos-de-storage) |
| Grabar audio falla | Falta ffmpeg | `apt install ffmpeg` |
| Cambié `.env` en prod y no surte efecto | Config cacheada | `php artisan config:cache` |
| El bot responde dos veces | Falta el lock por conversación | Ya está en `HandleBotResponse` y en `FlowRunner` (es el mismo `bot:conv:{id}`); no lo quites |
| Un flujo encendido no hace nada en local | La cola no corre, o falta el scheduler para las Esperas | `composer dev` (incluye la cola); las Esperas las reanuda `php artisan flows:tick` |
| El lienzo dibuja una salida que el validador dice que "ya no existe" | `outputsOf` (JS) y `outputs()` (PHP) divergieron | Ver §6.4 |
| `route()` no existe en Vue | Ziggy desactualizado | Recargar la página tras cambiar rutas |
| Meta rechaza la plantilla | Categoría o variables mal | Ver [integracion-whatsapp.md](integracion-whatsapp.md#plantillas) |

---

## 14. Comandos de referencia

```powershell
# Desarrollo
npm run dev                          # server + vite
composer dev                         # server + queue + logs + vite
php artisan tinker
php artisan route:list

# Base de datos
php artisan migrate
php artisan migrate:status
php artisan cache:clear

# Multi-tenancy (dueño del SaaS)
php artisan tenant:link --list
php artisan tenant:link 1 17
php artisan tenant:link 1 --unlink

# Avisos automáticos
php artisan whatsapp:billing-notify --dry-run --tenant=1
php artisan whatsapp:events-notify  --dry-run --tenant=1
php artisan reminders:send --dry-run          # legado, sin agendar

# Campañas
php artisan campaigns:tick

# Flujos del bot
php artisan flows:tick                # reanuda Esperas y cierra ejecuciones abandonadas

# Core Brain (cobro del SaaS y finanzas) — ¡el .env local apunta a PRODUCCIÓN!
php artisan brain:billing-run --account=1   # factura / recuerda / corta / reactiva esa cuenta
php artisan brain:expenses-recurring        # registra los gastos fijos a los que les llegó el día

# Mantenimiento
php artisan media:clean --dry-run --days=90
php artisan chat:backfill-answered-reads --dry-run

# Colas
php artisan queue:work --once
php artisan queue:failed
php artisan queue:retry all
```
