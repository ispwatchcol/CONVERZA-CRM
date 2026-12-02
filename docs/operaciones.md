# Operaciones — Runbook

> **En una frase:** cómo se despliega Converza, cómo se vigila y qué hacer cuando
> algo se rompe en producción.

**Archivos clave**
- [.github/workflows/deploy.yml](../.github/workflows/deploy.yml) — el pipeline
- [deploy/DEPLOY.md](../deploy/DEPLOY.md) — setup inicial del servidor
- [deploy/supervisor/converza-worker.conf](../deploy/supervisor/converza-worker.conf) — workers de la cola de mensajes
- [deploy/supervisor/converza-ai.conf](../deploy/supervisor/converza-ai.conf) — worker de la cola de IA (comprobantes)

---

## 1. El entorno de producción

| | |
|---|---|
| Servidor | Droplet Ubuntu en DigitalOcean, **1 GB de RAM** |
| IP | `159.223.140.27` |
| Acceso | `ssh deploy@159.223.140.27` |
| Ruta | `/var/www/converza-crm` |
| URL | <https://converza-crm.duckdns.org> |
| Web | nginx + PHP-FPM 8.2 |
| Config nginx | `/etc/nginx/sites-available/converza-crm` |
| SSL | Let's Encrypt (Certbot, renovación automática) |
| Base de datos | PostgreSQL en Supabase, schema `converza` |
| Cache / sesión | Redis local |
| Cola | Redis; 2 workers de Supervisor (`default`) + 1 (`ai`) |

> **1 GB de RAM es la restricción que explica el diseño del deploy.** No corras
> `npm run build` en el droplet: el OOM-killer mata a Vite. Se buildea siempre en
> el runner de CI o en local.

---

## 2. Deploy

### Automático

Cada push o merge a `main` dispara
[deploy.yml](../.github/workflows/deploy.yml).

**Fase 1 — en el runner de GitHub** (7 GB de RAM)
`npm ci` → `npm run build` → `rsync --delete` de `public/build/` al droplet.

> `--delete` es importante: limpia hashes viejos. Sin él, `manifest.json` puede
> apuntar a archivos que ya no existen y toda la app devuelve 500. Ya pasó.

**Fase 2 — en el droplet por SSH**

```bash
git fetch origin --prune
git checkout -- .              # descarta ediciones manuales en archivos trackeados
git reset --hard <sha>         # al commit EXACTO que disparó el workflow
composer install --no-dev --optimize-autoloader
php deploy/sync-secrets.php    # contraseñas de BD desde GitHub Secrets (§6 bis)
php deploy/ensure-vapid-keys.php   # llaves del push: solo la primera vez (§6 ter)
php artisan migrate --force
php artisan view:clear && php artisan config:cache && php artisan route:cache
sudo systemctl reload php8.2-fpm
sudo supervisorctl restart converza-worker:*
```

- `git reset --hard <sha>` (no `HEAD`) garantiza que el PHP coincida con los
  assets subidos, aunque alguien empuje otro commit mientras corre el deploy.
- **Nunca uses `git clean` aquí:** borraría el `.env`.
- `concurrency: deploy-production` → un deploy a la vez.

### Manual (fallback)

Si Actions está caído:

```powershell
git checkout main && git pull origin main
npm ci && npm run build
scp -r public/build/* deploy@159.223.140.27:/var/www/converza-crm/public/build/

ssh deploy@159.223.140.27 'cd /var/www/converza-crm && \
  git pull origin main && \
  composer install --no-dev --optimize-autoloader --no-interaction && \
  php artisan migrate --force && \
  php artisan view:clear && php artisan config:cache && php artisan route:cache && \
  sudo systemctl reload php8.2-fpm && \
  sudo supervisorctl restart converza-worker:*'
```

### Disparar manualmente

Actions → *Deploy to production* → **Run workflow**.

### ⚠️ Al editar `deploy.yml`: el heredoc está entrecomillado

El script server-side viaja dentro de un `<< 'EOF'` **con comillas**. Eso hace que
el shell del runner no expanda nada del cuerpo, y es deliberado:

| Escribí así | No así |
|---|---|
| `$VARIABLE` | `\$VARIABLE` |
| `$(comando)` | `\$(comando)` |
| Valores del runner → argumentos de `bash -s --` | Interpolarlos en el texto |

`${{ }}` de GitHub Actions sí funciona: se sustituye antes de que el shell vea el
script.

> **Por qué importa.** Sin las comillas, un backtick dentro de un **comentario** se
> vuelve sustitución de comandos en el runner. El 21/08/2026 dos comentarios con
> backticks se emparejaron entre sí, el runner intentó ejecutar quince líneas de
> comentario y el deploy murió a mitad: código nuevo en disco, sin `config:cache`
> ni reinicio de workers. La app siguió funcionando de casualidad, porque ese
> commit no tocaba nada de runtime.

Si un deploy falla a mitad, completá a mano lo que quedó pendiente:

```bash
ssh deploy@159.223.140.27
cd /var/www/converza-crm
php artisan migrate --force
php artisan view:clear && php artisan config:cache && php artisan route:cache
php artisan deploy:verify
sudo systemctl reload php8.2-fpm
sudo supervisorctl restart converza-worker:*
```

---

## 3. Setup inicial del servidor (una vez en la vida)

Detalle completo en [deploy/DEPLOY.md](../deploy/DEPLOY.md). Resumen de los seis
pasos que **no** hace el deploy automático:

**1. Llave SSH dedicada**

```bash
ssh-keygen -t ed25519 -C "github-actions" -f ~/.ssh/github_actions -N ""
cat ~/.ssh/github_actions.pub >> ~/.ssh/authorized_keys
chmod 600 ~/.ssh/authorized_keys
```

Secrets de GitHub: `SSH_HOST`, `SSH_USER`, `SSH_PRIVATE_KEY`.

**2. sudo sin contraseña para reload/restart**

```bash
sudo visudo -f /etc/sudoers.d/deploy-reload
```
```
deploy ALL=(ALL) NOPASSWD: /bin/systemctl reload php8.2-fpm
deploy ALL=(ALL) NOPASSWD: /usr/bin/supervisorctl restart converza-worker:*
deploy ALL=(ALL) NOPASSWD: /usr/bin/supervisorctl restart converza-ai:*
```

**3. Supervisor** — dos archivos, uno por cola. Van separados para que instalar o
tocar el de IA nunca reinicie los workers de mensajes.

```bash
sudo apt-get install -y supervisor
sudo systemctl enable --now supervisor
sudo cp /var/www/converza-crm/deploy/supervisor/converza-worker.conf /etc/supervisor/conf.d/
sudo cp /var/www/converza-crm/deploy/supervisor/converza-ai.conf /etc/supervisor/conf.d/
sudo supervisorctl reread && sudo supervisorctl update
sudo supervisorctl status    # converza-worker: 2 procesos · converza-ai: 1 · todos RUNNING
```

Verifica antes que PHP-FPM corra como `www-data`; si no, ajusta `user=` en los
`.conf`.

> Los archivos del repo son la fuente de verdad **y tienen que coincidir con el
> servidor**. Hasta el 26/10/2026 no coincidían: el servidor tenía `numprocs=2`
> (bajado a mano el 20/08 por memoria) y el repo seguía en 4, así que copiar el
> del repo habría vuelto a mandar el droplet a swap. Antes de copiar, compara:
> `diff /etc/supervisor/conf.d/converza-worker.conf deploy/supervisor/converza-worker.conf`.

**4. Permisos de storage** — ver §6.

**5. ffmpeg**

```bash
sudo apt-get install -y ffmpeg
sudo -u www-data ffmpeg -version | head -1   # www-data debe poder ejecutarlo
```

**6. `.env` de producción**

```env
APP_ENV=production
APP_DEBUG=false
LOG_LEVEL=warning
QUEUE_CONNECTION=database
DB_SEARCH_PATH=converza
```

**7. Cron del scheduler** — sin esto **no corre ningún aviso ni campaña**:

```cron
* * * * * cd /var/www/converza-crm && php artisan schedule:run >> /dev/null 2>&1
```

Verifica: `php artisan schedule:list`.

---

## 4. Monitoreo diario

### 4.1 `/health` — el chequeo profundo

```bash
curl -s https://converza-crm.duckdns.org/health | jq
```

Verifica **ambas** conexiones de BD (`pgsql` y `ispwatch`), Redis, y que
`storage/logs` siga siendo escribible por www-data. Devuelve **200** solo si todo
responde; **503** si algo falla. Contrato:

> `"status":"ok"` ⟺ HTTP 200 ⟺ todos los checks en `ok:true`.
> No existe ningún caso de 200 con otro status.

Se registra en `bootstrap/app.php`, **fuera del grupo `web`**, para que no dependa
de sesión ni Inertia — que usan Redis y la BD, justo lo que debe diagnosticar.
`/up` (el health de Laravel) sigue existiendo pero es superficial: solo confirma
que PHP responde.

> **No uses `/login` como health check.** Devuelve 200 con la BD caída porque no
> la toca. El 20/08/2026 eso hizo que una caída de 9 h 54 m pasara inadvertida.

### 4.2 Centinela externo

UptimeRobot consulta `/health` cada 5 minutos desde fuera de DigitalOcean, con la
app instalada en los teléfonos del equipo para que llegue como notificación push.

El plan gratuito solo permite `HEAD` —sin validación de contenido—, así que **el
código HTTP es la única señal**. Por eso importa que `/health` nunca devuelva 200
con un chequeo en rojo: si alguien toca ese endpoint, mantener esa propiedad no es
opcional.

### 4.3 Comprobaciones manuales

```bash
ssh deploy@159.223.140.27

# ¿Los workers están vivos?
sudo supervisorctl status converza-worker:*

# ¿La cola está al día? Prod usa REDIS, no la tabla `jobs`:
#   DB::table('jobs')->count() siempre da 0 y no significa nada.
sudo -u www-data php /var/www/converza-crm/artisan tinker \
  --execute="echo Illuminate\Support\Facades\Queue::size();"

# ¿Hay jobs fallidos?
sudo -u www-data php /var/www/converza-crm/artisan queue:failed

# ¿Entró algo que no se guardó? (repara solo, esto es para verificar)
# Ojo: --dry-run NO mueve la marca de agua, así que no le roba la ventana
# a la corrida automática siguiente.
sudo -u www-data php /var/www/converza-crm/artisan webhooks:reconcile --dry-run

# ¿Hace cuánto que la reconciliación no corre? Si esto está atrasado más de
# 5 min, el scheduler no está vivo y podrían estarse perdiendo mensajes.
cat /var/www/converza-crm/storage/app/webhooks-reconcile.marca

# ¿Los flujos del bot están al día? (ninguna Espera vencida hace más de 5 min)
sudo -u www-data php /var/www/converza-crm/artisan tinker \
  --execute="echo App\Models\BotFlowRun::withoutGlobalScopes()->where('status','waiting_timer')->where('resume_at','<',now()->subMinutes(5))->count();"

# ¿El worker de IA está vivo y la cola `ai` al día? (comprobantes de pago)
sudo supervisorctl status converza-ai:*
sudo -u www-data php /var/www/converza-crm/artisan tinker \
  --execute="echo Illuminate\Support\Facades\Queue::size('ai');"

# Logs en vivo
sudo tail -f /var/www/converza-crm/storage/logs/laravel.log
sudo tail -f /var/log/supervisor/converza-worker.log

# Disco (los medios y el log crudo lo llenan)
df -h && du -sh /var/www/converza-crm/storage/app/public/whatsapp-media

# Memoria
free -m
```

### Semáforo rápido

| Señal | Verde | Rojo |
|---|---|---|
| `/health` | 200 `"status":"ok"` | 503, o sin responder |
| `Queue::size()` | < 50 y bajando | Sube sin parar |
| Workers | 4 RUNNING | Menos, o reiniciando en bucle |
| `queue:failed` | Vacío | Crece |
| `webhooks:reconcile --dry-run` | «Sin huecos» | Reporta huecos |
| Marca de agua (`storage/app/webhooks-reconcile.marca`) | Menos de 5 min de antigüedad | Atrasada: el scheduler no está corriendo |
| Esperas de flujos vencidas hace > 5 min | 0 | Crece: `flows:tick` no corre o la cola no lo procesa |
| Disco | < 80 % | > 90 % |
| Calidad del número | Verde en Meta | Amarillo o rojo |

---

## 5. Escalado

Si la cola se acumula de forma sostenida (`Queue::size()` creciendo sin bajar):

```bash
# Primero en el repo (es la fuente de verdad), después en el servidor:
sudo nano /etc/supervisor/conf.d/converza-worker.conf
# numprocs=2 → 3 o 4
sudo supervisorctl reread && sudo supervisorctl update
```

El límite del droplet es la **memoria**, no la CPU: cada worker crece hasta ~98 MB
antes del reciclado horario, y con 4 (más el de IA y PHP-FPM) el sistema vuelve a
swap. Antes de pasar de 4, agranda el droplet. La cuenta completa está en el
comentario de `converza-worker.conf`.

> Esta sección decía "numprocs=4 → 8" y "1 worker por core". Era el consejo
> estándar de Laravel, y en este droplet empujó 380 MB a swap: lo que pesa aquí
> es la RAM.

---

## 6. Permisos de storage

PHP-FPM corre como `www-data` y necesita **escribir** en `storage/app/public` en
cada envío de imagen o audio. Si `storage` quedó como `deploy:deploy`, el envío
de medios da **500**.

Se arregla **una sola vez**:

```bash
cd /var/www/converza-crm
sudo chown -R "$(whoami)":www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod g+s {} \;
```

El `setgid` (`g+s`) hace que los archivos creados en runtime hereden el grupo
`www-data`, así que no hay que repetirlo en cada deploy. Por eso el pipeline no
lo hace: el usuario de deploy no tiene sudo sin contraseña para `chown`/`chmod`.

> Nota: el disco `supabase` (driver s3) **no está operativo**. Deja
> `MEDIA_DISK=public` para no intentarlo en vano en cada envío.

---

## 6 bis. Rotar credenciales sin tumbar producción

El 20/08/2026 se rotó la contraseña de Postgres en Supabase y producción quedó
caída **9 h 54 m**, porque el `.env` del droplet nunca se actualizó. La rotación
en sí fue correcta; lo que faltó fue propagarla.

### Dónde vive cada credencial

Son **dos bases con dos contraseñas distintas** desde el 02/11/2026, cuando
Converza se mudó a su propio Supabase:

| Credencial | Dónde | Variable | Secreto de GitHub |
|---|---|---|---|
| Postgres de Converza (Supabase propio) | `.env` del droplet y local | `DB_PASSWORD` | `CONVERZA_DB_PASSWORD` |
| Postgres de ispwatch (Supabase viejo) | `.env` del droplet y local | `ISPWATCH_DB_PASSWORD` | `ISPWATCH_DB_PASSWORD` |
| Token de WhatsApp | Columna `tenants.wa_access_token`, cifrada | — (se cambia en `/settings`) |
| Token global de WhatsApp | `.env` del droplet | `WHATSAPP_API_TOKEN` |

> Hasta el 02/11/2026 las dos conexiones compartían usuario y contraseña, y un
> solo secreto (`DB_PASSWORD`) se escribía en las dos variables. Tras la mudanza
> ese secreto quedó con la contraseña vieja, y el primer despliegue siguiente
> (12/11/2026, PR #96) **pisó la de Converza con la de ispwatch y tumbó
> producción** hasta restaurar el `.env.bak`. Desde entonces cada variable tiene
> su secreto, el `DB_PASSWORD` viejo ya no se lee, y un secreto que no existe
> simplemente no toca su variable.

### Procedimiento (con el secreto en GitHub)

Cada contraseña vive en su secreto del repo y el despliegue la propaga a su
variable del `.env`.

```bash
# 1. Rotar en el proveedor (Supabase → Settings → Database) de ESA base
# 2. GitHub → Settings → Secrets and variables → Actions →
#    CONVERZA_DB_PASSWORD o ISPWATCH_DB_PASSWORD → Update
# 3. Actions → "Deploy to production" → Run workflow
```

Los secretos son opcionales: sin ellos el despliegue no toca las contraseñas y
se rotan a mano (abajo). Si se cargan, **cada uno con la contraseña de su base**:
un valor equivocado tumba producción en el siguiente despliegue.

El despliegue corre `deploy/sync-secrets.php` antes de `migrate`, y termina con
`deploy:verify`: si algo quedó mal, el workflow sale en rojo.

> Si el workflow falla en `migrate` con *password authentication failed*, el
> secreto no coincide con la contraseña real del proveedor. El `.env` anterior
> queda respaldado en el servidor como `.env.bak.<fecha>`.

### Procedimiento manual (sin GitHub, o si Actions está caído)

```bash
# 1. Rotar en el proveedor (Supabase → Settings → Database)

# 2. Propagar al droplet — LAS DOS variables
ssh deploy@159.223.140.27
cd /var/www/converza-crm
cp .env .env.bak.$(date +%Y%m%d-%H%M)          # respaldo antes de tocar
sed -i 's|^DB_PASSWORD=.*|DB_PASSWORD=<nueva>|' .env
sed -i 's|^ISPWATCH_DB_PASSWORD=.*|ISPWATCH_DB_PASSWORD=<nueva>|' .env

# 3. Aplicar. SIN config:cache el cambio NO surte efecto: prod cachea la config.
php artisan config:cache
sudo systemctl reload php8.2-fpm
sudo supervisorctl restart converza-worker:*

# 4. Verificar ANTES de irte — comprueba las dos conexiones, no solo una
php artisan deploy:verify
```

`deploy:verify` es el paso que no se salta. Sale con código 1 si algo no
responde e imprime el motivo con la conexión que falló.

### Red de seguridad

Tres capas, en orden de rapidez:

1. **`sync-secrets.php`** escribe cada contraseña desde su propio secreto y
   respalda el `.env` antes de tocarlo.
2. **`deploy:verify`** falla el despliegue si la config publicada no funciona.
3. **El centinela** sobre `/health` avisa en menos de 5 minutos si algo se
   escapó igual.

Desde el 20/08/2026 el despliegue corre `deploy:verify` automáticamente y
**falla el workflow** si alguna dependencia no responde con la config
desplegada. Antes, `migrate --force` solo ejercía `pgsql`, así que una
`ISPWATCH_DB_PASSWORD` vieja pasaba desapercibida hasta que alguien abría el
dashboard.

Y si aun así se escapa, el centinela sobre `/health` avisa en menos de 5
minutos (§4).

---

## 6 ter. Notificaciones push

Avisos al teléfono / navegador del asesor (diseño en
[arquitectura.md §7.1](arquitectura.md#71-avisos-fuera-de-la-pestaña-notificaciones-push)).

### Las llaves VAPID

`VAPID_PUBLIC_KEY` y `VAPID_PRIVATE_KEY` en el `.env` del droplet. **Nadie las
pega a mano:** las genera `deploy/ensure-vapid-keys.php` en el primer deploy que
las necesita (con respaldo `.env.bak.*`) y en los siguientes no hace nada. Sin
llaves, el push queda apagado: la campana no aparece y no se encola ningún aviso.

> ⚠️ **No las cambies ni las borres.** Cada suscripción quedó atada a la llave
> pública con la que se creó: con llaves nuevas, **todos** los dispositivos dejan
> de recibir hasta que cada asesor abra el panel (con permiso ya dado, el panel se
> re-suscribe solo al cargar). Si el `.env` queda con solo una de las dos, el
> script aborta sin generar nada y el deploy muestra un `WARNING`: arreglalo a mano.

`VAPID_SUBJECT` es opcional (por defecto `APP_URL`). Apple exige que sea
`https://…` o `mailto:…`: si `APP_URL` del droplet no es https, ponelo explícito.

### «No me llegan las notificaciones»

1. **¿El dispositivo está suscrito?** Que el asesor toque la campana: debe decir
   *Activas*. Que use **Enviar prueba**.
2. **¿El servidor lo tiene?**
   ```bash
   php artisan tinker --execute="dump(App\Models\PushSubscription::where('user_id', <id>)->get(['id','endpoint','last_seen_at']));"
   ```
3. **¿El chat le corresponde?** Solo se avisa a quien tiene el chat en su bandeja:
   el asignado, o los admins si no tiene dueño. Con el bot atendiendo no se avisa
   hasta el traspaso.
4. **¿Qué dijo el servicio push?** En `storage/logs/laravel.log`:
   - `Push: el servicio push rechazó la notificación` → `status` 400/403 suele
     ser llave VAPID distinta a la de la suscripción (se cambiaron las llaves).
   - `Push: suscripción vencida, se borra` → el dispositivo ya no existe
     (desinstaló la app, borró datos, revocó el permiso). Normal.
   - `Push: no se pudo enviar` → red o llaves del navegador corruptas.
   - `Push: notificación enviada` sale en `info`: con `LOG_LEVEL=warning` (prod)
     no se ve.
5. **Del lado del dispositivo:** modo No molestar / Asistente de concentración,
   ahorro de batería que mata a Chrome, iPhone sin la app instalada desde Safari,
   Brave con «servicios de Google para mensajes push» apagado.

### Sesión: «Mantener la sesión abierta»

La cookie de recuerdo dura 90 días (`AUTH_REMEMBER_MINUTES`, por defecto
129600). El cierre de sesión es **por dispositivo** (`logoutCurrentDevice`): no
invalida el recuerdo de los demás dispositivos del usuario. Para sacar a alguien
de todos sus dispositivos a la vez (equipo perdido, empleado que se fue),
desactivarlo en Staff **no alcanza** —el login no mira `staff_members.is_active`,
ver [seguridad.md §9](seguridad.md#9-endurecimiento-pendiente)—: hay que
**cambiarle la contraseña y rotarle el token**:

```bash
php artisan tinker --execute="\$u = App\Models\User::find(<id>); \$u->forceFill(['remember_token' => Str::random(60)])->save();"
```

`SESSION_LIFETIME` (120 min) sigue aplicando a quien desmarca la casilla.

---

## 7. Incidentes frecuentes

### 🔴 No entra ningún mensaje

**Diagnóstico, en orden:**

```bash
# 1. ¿La app puede hablar con sus dependencias?
curl -s https://converza-crm.duckdns.org/health | jq

# 2. ¿Meta está llamando? El log crudo registra TODO webhook que llega,
#    incluso si después falla el procesamiento.
tail -3 storage/logs/webhook-raw-$(date +%F).log
grep -c inbound storage/logs/webhook-raw-$(date +%F).log

# 3. ¿Se reconoció el tenant?
grep "ningún tenant coincide" storage/logs/laravel.log | tail -5

# 4. ¿Los workers corren?
sudo supervisorctl status converza-worker:*
```

| Qué ves | Causa | Solución |
|---|---|---|
| `/health` da 503 | Una dependencia caída — el JSON dice cuál | Según el check en rojo (§7 «Toda la app devuelve 500») |
| El log crudo del día no existe o no crece | Meta no está llamando | Verificar suscripción (§7.1) |
| Hay eventos en el log crudo pero `ningún tenant coincide` | `phone_number_id` no está en ningún tenant activo | Corregirlo en `/settings` |
| Hay eventos y nada aparece en el chat | La cola no corre | `sudo supervisorctl start converza-worker:*` |
| `Queue::size()` crece sin bajar | Workers muertos | Reiniciar; revisar el log de supervisor |

> El log crudo (`webhook-raw-*.log`) reemplazó al viejo `grep "Webhook received"`
> de `laravel.log`. Aquel era un `Log::info` que `LOG_LEVEL=warning` descarta —
> por eso ya no aparece, y por eso existe el canal aparte.

**Recuperar lo que no se guardó:** si hubo un corte y entraron mensajes durante
él, `webhooks:reconcile` los repara solo cada 5 minutos. La ventana arranca en la
marca de agua de la última corrida con éxito, así que **un corte largo también se
repara solo** al volver, hasta 24 h hacia atrás (`--max-horas`).

Más allá de ese tope el comando avisa en el log (`la marca de agua excede el
tope`) y hay que reprocesar el tramo a mano, con rango explícito:

```bash
sudo -u www-data php artisan webhooks:replay --fecha=2026-08-20 --dry-run
sudo -u www-data php artisan webhooks:replay --desde="2026-08-20 09:51" --hasta="2026-08-20 13:19"
```

Reprocesar es seguro: `wa_message_id` tiene índice único, el bot no responde dos
veces y los acuses de estado no retroceden.

**7.1 Verificar la suscripción en Meta** (read-only, desde tinker):

```php
$t = App\Models\Tenant::find(1);
Http::withToken($t->wa_access_token)
    ->get("https://graph.facebook.com/v20.0/{$t->wa_business_account_id}/subscribed_apps")
    ->json();
```

`data` vacío = el número **no está suscrito**. Los salientes funcionarán y los
entrantes nunca llegarán. Es la causa más frecuente de este síntoma.

### 🔴 Los mensajes salientes quedan en `sent` y no llegan

Mismo diagnóstico que arriba: casi siempre es la suscripción del webhook (los
acuses de entrega llegan por el mismo canal). Verifica también la salud del
número en `/settings`.

### 🔴 Enviar imagen o audio da 500

Permisos de storage (§6). Confirma en el log:
`no se pudo guardar copia local (¿permisos de storage/app/public para www-data?)`.

Nota: desde el arreglo actual esto **no** debería dar 500 — el envío se registra
igual y solo la miniatura queda rota. Un 500 real apunta a otra cosa (revisa el
stack trace).

### 🔴 Grabar audio falla

```bash
which ffmpeg
sudo -u www-data ffmpeg -version | head -1
```

Si `www-data` no puede ejecutarlo, define `FFMPEG_PATH=/usr/bin/ffmpeg` en el
`.env`, `config:cache` y recarga PHP-FPM.

### 🟠 Notas de voz salientes mudas

**No es el servidor.** Es la captura del navegador o del micrófono. Verifica el
archivo:

```bash
ffprobe archivo.ogg
ffmpeg -i archivo.ogg -af volumedetect -f null - 2>&1 | grep mean_volume
```

Si el volumen medio es -91 dB, el audio estaba vacío desde el origen. El chat ya
tiene un medidor de nivel y bloquea el envío en ese caso.

### 🔴 No salen los avisos automáticos

Ver [avisos-automaticos.md §8](avisos-automaticos.md#8-diagnóstico-cuando-no-sale-un-aviso).
Lo primero: ¿corre el cron de `schedule:run`?

```bash
php artisan schedule:list
grep CRON /var/log/syslog | tail -20
```

### 🟠 Un ISP abrió un ticket y no me llegó el correo

Los avisos del portal de tickets (`ticket_notification_logs`) dicen por qué no
salieron. El caso más común no es un fallo: es que **el servidor no tiene
transporte de correo**, y entonces el aviso se registra como omitido en vez de
fingir que salió.

```bash
cd /var/www/converza-crm

# ¿Qué pasó con los últimos avisos?
php artisan tinker --execute="
  dump(\App\Models\Brain\TicketNotificationLog::latest()->take(5)
    ->get(['kind','status','channel','reason','created_at'])->toArray());
"
```

| `reason` | Qué pasa |
|---|---|
| `correo_sin_transporte` | `MAIL_MAILER` está en `log` (o sin definir). Hay que configurar SMTP en el `.env` y `php artisan config:cache` |
| `sin_correo` | `SUPPORT_INTERNAL_EMAIL` quedó vacío |
| `sin_plantilla` | Es un aviso **al ISP** fuera de la ventana de 24 h y no hay plantilla aprobada (ver [core-brain.md §9](core-brain.md)) |
| `apagado` | Esa cuenta no tiene activados los avisos de soporte en su ficha del Brain |
| Cualquier otro texto | Es el error real de Meta o del SMTP |

Si el `reason` está vacío y el `status` es `sent`, el aviso salió: el problema está
del lado del correo (spam, filtros) y no de la app.

```bash
# Probar el transporte sin depender de que entre un ticket
php artisan tinker --execute="Mail::raw('prueba de Converza', fn(\$m) => \$m->to(config('support.notify.internal_email'))->subject('Prueba'));"
```

### 🔴 Un ISP pagó y sigue viendo "servicio suspendido"

El cobro automático ([core-brain.md §8](core-brain.md)) reactiva solo, pero
únicamente si el corte fue **por cobro** y ya **no queda ninguna factura vencida
con saldo**. Al registrar el pago en la ficha se reactiva en el acto; si no:

| Qué mirar en la ficha → Cobros | Qué significa |
|---|---|
| La cabecera dice "Cortado **a mano**" | Lo cortó una persona: el pago no lo levanta. Botón **Reactivar** |
| Queda otra factura **Vencida** con saldo | Pagó una pero debe otra. El pago va a la más vieja primero |
| El pago se registró en otra moneda | La plata libre en COP no cubre una factura en USD |

```bash
# Forzar una pasada solo para esa cuenta (id del Brain): aplica la plata libre,
# y reactiva si quedó al día.
php artisan brain:billing-run --account=1
```

El panel lee el estado de un caché de 60 s que se borra al guardar la cuenta: si
se cambió la BD a mano, `php artisan cache:forget brain.tenant_suspendido.<tenant_id>`.

### 🟠 El cobro automático no creó la factura del mes

`brain:billing-run` solo factura: cuentas con el cobro **encendido**, con
`billing_day`, con productos **mensuales** activos con valor, y períodos que
empiezan **desde el día en que se encendió** (`auto_billing_since`). Si el mes ya
tiene una factura (manual con ese período, o automática aunque esté anulada), no
crea otra. Para ver qué pasa:

```bash
php artisan brain:billing-run --account=1        # dice cuántas creó
php artisan schedule:list | grep brain           # ¿está agendado?
```

Los avisos de cobro dicen por qué no salieron en **Cobros → Avisos de cobro**, o:

```bash
php artisan tinker --execute="
  dump(\App\Models\Brain\AccountBillingNotice::latest()->take(10)
    ->get(['account_id','kind','status','channel','reason','created_at'])->toArray());
"
```

| `reason` | Qué pasa |
|---|---|
| `sin_plantilla` | Fuera de la ventana de 24 h y sin `BRAIN_BILLING_TPL_*` aprobada. La factura se creó igual |
| `sin_telefono` | La cuenta no tiene `contact_phone` |
| `cubierta_con_saldo` | El saldo a favor pagó la factura entera: no había nada que cobrar |

### 🔴 Toda la app devuelve 500 tras un deploy

Casi siempre son assets desincronizados: `manifest.json` apunta a hashes que ya no
existen.

```bash
ls -la /var/www/converza-crm/public/build/
cat /var/www/converza-crm/public/build/manifest.json | head
```

Solución: re-lanzar el workflow (el `rsync --delete` lo corrige).

Si no es eso, mira el error real:

```bash
tail -100 storage/logs/laravel.log
sudo tail -50 /var/log/nginx/error.log
```

### 🟠 Cambié el `.env` y no surte efecto

```bash
php artisan config:cache
sudo systemctl reload php8.2-fpm
```

En producción la config está cacheada. **Editar el `.env` sin re-cachear no hace
nada.**

### 🟠 El sidebar de ispwatch muestra datos viejos

Cache de 60 s → `php artisan cache:clear`.

### 🟠 El disco se llena

```bash
du -sh /var/www/converza-crm/storage/app/public/whatsapp-media
php artisan media:clean --dry-run
php artisan media:clean
```

Baja `MEDIA_CLEANUP_DAYS` o quita `document` de `MEDIA_DOWNLOAD_TYPES`: los
documentos de WhatsApp pesan hasta 100 MB, frente a 16 MB de los vídeos. Son el
mayor riesgo de almacenamiento.

### 🟠 Un contacto aparece con varios chats

Arrastre histórico: hasta agosto 2026 cada punto de envío resolvía la
conversación con `firstOrCreate([... 'status' => 'open'])`, así que con el chat
**cerrado** abría uno nuevo. Un cliente que escribió tres veces quedaba con tres
hilos y el historial partido.

La causa está corregida (`Conversation::resolveForContact()`: un solo hilo por
contacto, se reabre en vez de duplicar). Para limpiar lo que ya está en la BD:

```bash
php artisan chats:merge-duplicates --dry-run          # revisar SIEMPRE primero
php artisan chats:merge-duplicates --tenant=2         # aplicar
```

Conserva el hilo más antiguo, mueve mensajes/notas/logs del bot y consolida los
"leídos" por agente. Si aparecen duplicados **nuevos**, es un bug: algún envío
está creando conversaciones sin pasar por `resolveForContact()`.

### 🟠 Se cierran chats solos

Es el cierre automático por inactividad (`chats:auto-close`, cada 5 min), opt-in
por tenant en Configuración → Cierre automático (`auto_close_enabled` /
`auto_close_hours`, default 2 h). Solo cierra chats cuyo **último mensaje es
saliente**; si el último es del cliente no se toca. No envía nada por WhatsApp:
deja una nota de sistema en el hilo.

```bash
php artisan chats:auto-close --dry-run                # qué cerraría ahora
php artisan chats:auto-close --tenant=2 --hours=1 --dry-run
```

### Flujos del bot

<a id="flujos-del-bot"></a>
Arquitectura en [workflows-bot.md](workflows-bot.md). Lo primero siempre es la
pantalla **Flujos del bot → Actividad** del flujo: cada conversación con su
recorrido bloque a bloque, el motivo por el que terminó y si WhatsApp entregó cada
mensaje. Casi todo se diagnostica ahí sin abrir la base.

#### 🟠 El flujo no respondió

| # | Comprobar | Cómo |
|---|---|---|
| 1 | ¿Está encendido y publicado? | Lista de flujos: «● Atendiendo» y una versión `vN`. Un borrador sin publicar no atiende |
| 2 | ¿El mensaje dispara el flujo? | Inicio de conversación = conversación nueva, **reabierta**, o tras N horas de silencio (si se configuró). Un chat abierto con conversación reciente NO lo vuelve a disparar. Por palabra clave: tiene que estar como palabra completa |
| 3 | ¿La conversación tiene asesor? | Con `assigned_to` el bot nunca arranca: los humanos mandan |
| 4 | ¿Hubo ejecución? | Actividad del flujo, o `SELECT status, ended_reason, created_at FROM bot_flow_runs WHERE conversation_id = ? ORDER BY id DESC LIMIT 5` |
| 5 | ¿Terminó por algo de afuera? | `ended_reason`: `assigned` / `human_replied` (un asesor), `flow_deactivated`, `input_timeout` (el cliente no contestó en 24 h) |
| 6 | ¿No pudo enviar? | `window_closed` (ventana de 24 h cerrada: no se manda nada a Meta) o `send_failed` (WhatsApp rechazó la llamada; el chat muestra el motivo) |
| 7 | ¿Se quedó en `pending`? | El job nunca corrió: workers caídos o la cola equivocada (ver abajo). `flows:tick` lo cierra a los 15 min y pasa el chat al equipo con una nota |
| 8 | Workers y cola | `sudo supervisorctl status converza-worker:*`. El job `RunBotFlow` corre en `config('flows.queue')`, hoy `default` |

```sql
-- Qué hicieron los flujos en las últimas 24 h, por motivo de cierre
SELECT f.name, r.status, r.ended_reason, count(*)
FROM bot_flow_runs r JOIN bot_flows f ON f.id = r.bot_flow_id
WHERE r.tenant_id = 1 AND r.created_at > now() - interval '1 day'
GROUP BY 1, 2, 3 ORDER BY 1, 4 DESC;

-- El recorrido de una ejecución
SELECT node_id, node_type, outcome, input, left(output, 80), message_id, created_at
FROM bot_flow_steps WHERE bot_flow_run_id = ? ORDER BY id;
```

> ⚠️ **No cambies `FLOWS_QUEUE` a `flows` sin agregar antes el programa de
> Supervisor que escuche esa cola**: todos los flujos quedarían mudos, en silencio,
> con las ejecuciones en `pending`. La cola propia la exige el nodo HTTP (CON-50).

#### 🟠 Un flujo se portó mal y hay que frenarlo YA

Desde la UI: apagar el interruptor del flujo. Corta las ejecuciones en curso y
deja una nota en cada conversación afectada para que el equipo la retome. Si la
UI no está disponible:

```bash
sudo -u www-data php /var/www/converza-crm/artisan tinker --execute="
\$f = App\Models\BotFlow::withoutGlobalScopes()->findOrFail(ID_DEL_FLUJO);
echo app(App\Services\Flows\FlowPublisher::class)->setActive(\$f, false) . ' ejecuciones cortadas';"
```

Con el flujo apagado, el tenant vuelve al bot clásico si lo tiene encendido.

#### 🟠 El bot clásico dejó de responder

Si el tenant tiene **cualquier** flujo encendido, el clásico está en pausa por
diseño (nunca contestan los dos). Configuración lo muestra como «en pausa por un
flujo».

### Comprobantes con IA

<a id="comprobantes-con-ia"></a>
Arquitectura en [agente-ia.md](agente-ia.md). Lo primero siempre es la pantalla
**Pagos reportados** (admin): cada comprobante con su imagen, lo transcrito, cada
verificación con su motivo y el `reason` de por qué quedó donde quedó. Y en el
chat, la nota interna `🧾 …` que deja cada paso.

#### Encender, en este orden

1. El worker: `sudo supervisorctl status converza-ai:*` → `RUNNING`
   ([deploy/DEPLOY.md, paso 4 bis](../deploy/DEPLOY.md)).
2. `.env`: `AI_ENABLED=true`. Para registrar pagos, además
   `ISPWATCH_API_URL=https://ispwatch-crm.app`. **No hay llave de IA en el
   `.env`**: es de cada empresa.
3. `php artisan config:cache` **y** `sudo -n /bin/systemctl reload php8.2-fpm`.
4. La empresa: Configuración → Inteligencia artificial → encender. Para el
   registro automático, el superadmin carga la credencial de ispwatch de esa
   empresa en Admin → Tenants y el admin del ISP marca la casilla en el bloque.

#### 🔴 Frenar la IA YA (todas las empresas)

```bash
ssh deploy@159.223.140.27
cd /var/www/converza-crm
cp .env .env.bak.$(date +%Y%m%d-%H%M)
sed -i 's|^AI_ENABLED=.*|AI_ENABLED=false|' .env
php artisan config:cache                  # sin esto no surte efecto: prod cachea la config
sudo -n /bin/systemctl reload php8.2-fpm  # sin esto PHP-FPM sigue con la config vieja
sudo supervisorctl restart converza-ai:*
```

Nada más sale al proveedor; los comprobantes siguen llegando a «Pagos reportados»
sin leer (`reason = ia_apagada_global`). Para frenar solo el **registro**
automático: quitar la credencial de ispwatch de la empresa en Admin → Tenants.

#### 🟠 Un comprobante no se leyó

| `reason` | Qué pasó | Qué hacer |
|---|---|---|
| `ia_sin_respuesta` | El flujo esperó 5 min y la lectura no llegó | ¿Worker `converza-ai` corriendo? ¿Cola `ai` atascada? (comandos de §4.3). Si el worker estaba caído, al volver completa los datos del reporte |
| `ia_error` | El proveedor falló y no se arregla reintentando | `ai_usage_logs.error` (abajo). Un 400 de un parámetro opcional (`reasoning`, schema) ya se repite solo sin él (desde el 19/11/2026); si sigue en 400, suele ser un **modelo que no lee imágenes** (DeepSeek, Groq) o que no existe → que la empresa elija otro en Configuración → Pagos e IA. 401 → la llave |
| `sin_llave` | La empresa no cargó su llave de IA (o no eligió proveedor, o eligió «otro compatible» sin URL) | Configuración → Pagos e IA → proveedor + API key → «Probar llave y ver modelos» |
| `presupuesto_agotado` | La empresa llegó al tope mensual que ella (o el superadmin) se puso | Subirlo o quitarlo (Configuración → Pagos e IA, o Admin → Tenants), o esperar al mes siguiente |
| `ia_apagada` / `ia_apagada_global` | Apagada en la empresa / en Converza | Configuración de la empresa / `AI_ENABLED` |
| `formato_no_soportado` | PDF u otro formato (la Fase 1 solo lee jpg/png) | Revisarlo a mano |
| `imagen_no_disponible` | La descarga del medio desde Meta falló | Ver «Enviar imagen o audio da 500» (permisos de storage) |

```bash
# Las últimas llamadas a la IA con error
sudo -u www-data php /var/www/converza-crm/artisan tinker --execute="
App\Models\AiUsageLog::withoutGlobalScopes()->where('status','error')->latest('id')->limit(10)
  ->get(['tenant_id','model','error','latency_ms','created_at'])->each(fn (\$l) => print(json_encode(\$l).PHP_EOL));"
```

#### 🟠 Un comprobante válido no se registró solo

Es lo esperado mientras falte algo; el detalle está en el reporte:

| `reason` | Por qué |
|---|---|
| `sin_auto` | Vino del chat, o el bloque no tiene marcada «registrar sin revisión» |
| `sin_conexion` | La empresa no tiene credencial de ispwatch, o falta `ISPWATCH_API_URL` |
| `verificacion` | Alguna verificación no dio ✓ (ver la lista en el detalle). La más común al principio: **`cuenta`**, porque la empresa no cargó los números de cuenta en Medios de pago |
| `ispwatch_rechazo` | ispwatch contestó con un error definitivo; el mensaje está en el detalle (`last_error`). Un 404 = el endpoint todavía no existe en ispwatch |
| `ispwatch_error` | ispwatch no respondió tras 3 intentos |

```sql
-- Comprobantes del día por estado y motivo
SELECT status, reason, count(*) FROM payment_reports
WHERE tenant_id = 1 AND created_at > now() - interval '1 day'
GROUP BY 1, 2 ORDER BY 3 DESC;

-- Gasto de IA del mes por empresa
SELECT tenant_id, count(*), round(sum(cost_usd)::numeric, 4) AS usd
FROM ai_usage_logs WHERE created_at >= date_trunc('month', now())
GROUP BY 1 ORDER BY 3 DESC;
```

#### 🟠 El Agente IA no responde o pasa todo a un asesor

Lo primero: la traza del flujo (Flujos → Actividad): el paso del bloque «Agente
IA» dice la salida (`agente.salida`) y el motivo.

| `agente.salida` / motivo | Qué pasó | Qué hacer |
|---|---|---|
| `no_disponible` sin llamada en `ai_usage_logs` | IA apagada (empresa o `AI_ENABLED`), sin llave, tope agotado, o el agente está borrado/apagado | Configuración → Pagos e IA; Agentes IA → «Activo» |
| `no_disponible` con `plazo_vencido` | La respuesta no llegó en 3 min (`AI_AGENT_TASK_TIMEOUT`) | Worker `converza-ai` caído o cola `ai` atascada (§4.3) |
| `no_disponible` con error en `ai_agent_turns.reason` | El proveedor respondió error (401 llave, 404 modelo inexistente…) | Ver `reason` (abajo); que la empresa pruebe su llave y elija un modelo de la lista |
| `tope` | Se alcanzó el tope de respuestas del bloque | Subirlo en el bloque (1-30) si es una conversación normal |
| `asesor` | El agente pidió una persona (`[ASESOR]`) | Lo esperado ante quejas, temas delicados o lo que el prompt no cubre: ampliar el prompt |

```bash
# Las últimas respuestas de agente que fallaron
sudo -u www-data php /var/www/converza-crm/artisan tinker --execute="
App\Models\AiAgentTurn::withoutGlobalScopes()->whereIn('status',['failed','unavailable'])->latest('id')->limit(10)
  ->get(['id','tenant_id','ai_agent_id','bot_flow_run_id','status','reason','created_at'])->each(fn (\$t) => print(json_encode(\$t).PHP_EOL));"
```

#### 🟠 Un pago quedó registrado dos veces

No debería poder pasar: cada pedido a ispwatch lleva la llave
`converza-payment-report-{id}` (la misma en cada reintento) y los repetidos por
referencia o por imagen quedan como `duplicate`. Si pasa, buscar en ispwatch los
pagos con esa referencia y `source = converza_whatsapp`, reversar allá el
sobrante, y revisar si las dos fotos tenían referencias distintas (la IA leyó
mal una) — en ese caso el comprobante era el mismo y la verificación `repetido`
solo vio la imagen distinta.

### 🔴 Un tenant ve datos de otro

**Incidente crítico.** Actuación:

1. Identificar el job o petición implicada en los logs.
2. Comprobar que el job rebindea el tenant (patrón forget/bind/finally).
3. Detener los workers si sigue ocurriendo:
   `sudo supervisorctl stop converza-worker:*`.
4. Corregir, desplegar, reanudar.

Ver [seguridad.md §2](seguridad.md#2-aislamiento-multi-tenant).

---

## 8. Mantenimiento periódico

| Tarea | Frecuencia | Cómo |
|---|---|---|
| Revisar `queue:failed` | Diaria | `queue:failed` / `queue:retry all`. **No reintentes `RunBotFlow`**: falló a propósito sin reintento para no reenviarle mensajes al cliente, y su conversación ya pasó al equipo |
| Revisar la salud del número | Semanal | `/settings` de cada tenant |
| Espacio en disco | Semanal | `df -h` |
| Limpieza de medios | Automática (dom. 03:00) | `media:clean` |
| Renovación SSL | Automática (cron) | `sudo certbot renew --dry-run` para verificar |
| Backup de base | **Supabase** | Verificar que la política de retención esté activa |
| Actualizar dependencias | Trimestral | `composer outdated`, `npm outdated` |

> ⚠️ **No hay backup propio de la base.** Se depende íntegramente de la política
> de Supabase. Verifícala.

---

## 9. Rollback

No hay procedimiento automatizado. Manual:

```bash
ssh deploy@159.223.140.27
cd /var/www/converza-crm
git log --oneline -10
git reset --hard <sha-anterior>
composer install --no-dev --optimize-autoloader
php artisan config:cache && php artisan route:cache
sudo systemctl reload php8.2-fpm
sudo supervisorctl restart converza-worker:*
```

⚠️ **Los assets no vuelven atrás con esto.** Hay que reconstruirlos desde ese
commit y subirlos, o re-lanzar el workflow desde el commit anterior.

⚠️ **Las migraciones tampoco.** Si el commit fallido migró el esquema, hay que
revertirlo a mano. Por eso las migraciones deben ser aditivas siempre que se
pueda.

Ver [mejoras.md](mejoras.md#m-07-no-hay-rollback-ni-staging).

---

## 10. Contactos y accesos

| Recurso | Dónde |
|---|---|
| Servidor | `ssh deploy@159.223.140.27` |
| Base de datos | Panel de Supabase |
| Dominio | DuckDNS |
| WhatsApp | Meta Business Manager / developers.facebook.com |
| CI/CD | Pestaña Actions del repo |
| Soporte del SaaS | +57 312 575 9381 (botón flotante en la app) |
