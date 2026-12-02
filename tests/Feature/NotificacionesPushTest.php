<?php

namespace Tests\Feature;

use App\Jobs\HandleBotResponse;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Jobs\SendChatPushNotification;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PushSubscription;
use App\Models\StaffMember;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Push\ChatPushNotifier;
use App\Services\Push\WebPushSender;
use App\Services\WhatsAppService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Minishlink\WebPush\VAPID;
use Psr\Http\Client\ClientInterface;
use Tests\TestCase;

/**
 * Notificaciones push al teléfono / navegador del asesor, y la sesión que ya no
 * se cierra sola varias veces al día.
 *
 * Hasta el 02/12/2026 Converza no avisaba nada fuera de la pestaña abierta: con
 * el teléfono bloqueado o la app instalada cerrada, el asesor no se enteraba de
 * que un cliente le escribía. Y la sesión moría tras 2 h sin actividad.
 */
class NotificacionesPushTest extends TestCase
{
    private FakePushSender $sender;
    private Tenant $tenant;
    private User $admin;
    private User $agente;
    private StaffMember $staffAdmin;
    private StaffMember $staffAgente;
    private Contact $contact;
    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        // Esquema mínimo: las migraciones reales son de Postgres y acá el motor
        // es sqlite en memoria.
        foreach (['push_subscriptions', 'campaign_recipients', 'bot_flow_runs', 'bot_flows', 'messages', 'conversations', 'contacts', 'staff_members', 'users', 'tenants'] as $tabla) {
            Schema::dropIfExists($tabla);
        }

        Schema::create('tenants', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->nullable();
            $t->string('name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('auto_assign_enabled')->default(false);
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password')->nullable();
            $t->string('remember_token')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->boolean('is_superadmin')->default(false);
            $t->string('internal_role')->nullable();
            $t->timestamps();
        });

        Schema::create('staff_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('team_id')->nullable();
            $t->string('role')->default('agent');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('contacts', function (Blueprint $t) {
            $t->id();
            $t->string('phone')->nullable();
            $t->string('wa_user_id')->nullable();
            $t->string('wa_username')->nullable();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'phone']);
        });

        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contact_id');
            $t->string('status')->default('open');
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('team_id')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->boolean('bot_active')->default(false);
            $t->string('bot_step')->nullable();
            $t->smallInteger('bot_failed_intents')->default(0);
            $t->json('bot_context')->nullable();
            $t->timestamps();
        });

        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->text('body')->nullable();
            $t->string('status')->nullable();
            $t->string('wa_message_id')->nullable()->unique();
            $t->string('type')->nullable();
            $t->string('media_id')->nullable();
            $t->string('media_path')->nullable();
            $t->string('media_mime')->nullable();
            $t->string('media_filename')->nullable();
            $t->text('caption')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('sent_by_user_id')->nullable();
            $t->json('raw_metadata')->nullable();
            $t->timestamps();
        });

        Schema::create('push_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->text('endpoint')->unique();
            $t->string('public_key');
            $t->string('auth_token');
            $t->string('content_encoding', 20)->default('aes128gcm');
            $t->string('user_agent')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
        });

        // Lo que la ingesta consulta además del chat: el enrutador del bot y
        // las campañas. Vacías: ningún flujo, ninguna campaña.
        Schema::create('bot_flows', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->boolean('is_active')->default(false);
            $t->unsignedBigInteger('published_version_id')->nullable();
            $t->integer('priority')->default(0);
            $t->string('trigger_type')->nullable();
            $t->json('trigger_config')->nullable();
            $t->timestamps();
        });
        Schema::create('bot_flow_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('live_conversation_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('last_activity_at')->nullable();
            $t->timestamps();
        });
        Schema::create('campaign_recipients', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('campaign_id')->nullable();
            $t->string('phone')->nullable();
            $t->string('enrollment_status')->nullable();
            $t->timestamp('replied_at')->nullable();
            $t->timestamps();
        });

        $this->sender = new FakePushSender();
        $this->app->instance(WebPushSender::class, $this->sender);
        Cache::flush();

        // Slug distinto de 'default': WhatsAppService queda en modo simulado y
        // ninguna prueba puede mandarle nada a Meta.
        $this->tenant = Tenant::create(['slug' => 'isp-prueba', 'name' => 'ISP de prueba', 'is_active' => true]);

        $this->admin = User::create(['name' => 'Ana Admin', 'email' => 'admin@test.local', 'password' => 'x', 'tenant_id' => $this->tenant->id]);
        $this->agente = User::create(['name' => 'Beto Agente', 'email' => 'agente@test.local', 'password' => 'x', 'tenant_id' => $this->tenant->id]);

        $this->staffAdmin = StaffMember::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->admin->id, 'role' => 'admin', 'is_active' => true]);
        $this->staffAgente = StaffMember::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->agente->id, 'role' => 'agent', 'is_active' => true]);

        $this->contact = Contact::create(['phone' => '573001112233', 'tenant_id' => $this->tenant->id, 'name' => 'Carla Cliente']);
        $this->conversation = Conversation::create(['contact_id' => $this->contact->id, 'tenant_id' => $this->tenant->id, 'status' => 'open']);

        foreach ([$this->admin, $this->agente] as $user) {
            PushSubscription::create([
                'user_id'    => $user->id,
                'endpoint'   => "https://fcm.googleapis.com/fcm/send/dispositivo-{$user->id}",
                'public_key' => 'p256dh',
                'auth_token' => 'auth',
            ]);
        }
    }

    private function entrante(string $body = 'Hola, no tengo internet', ?string $type = 'text'): Message
    {
        return Message::create([
            'tenant_id'       => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'contact_id'      => $this->contact->id,
            'body'            => $body,
            'status'          => 'received',
            'type'            => $type,
        ]);
    }

    private function notifier(): ChatPushNotifier
    {
        return app(ChatPushNotifier::class);
    }

    // ── A quién le llega ─────────────────────────────────────────────────────

    public function test_un_chat_asignado_le_avisa_solo_a_su_asesor(): void
    {
        $this->conversation->update(['assigned_to' => $this->staffAgente->id]);
        $mensaje = $this->entrante('Hola, no tengo internet');

        $entregadas = $this->notifier()->mensajeEntrante($mensaje->id);

        $this->assertSame(1, $entregadas);
        $this->assertCount(1, $this->sender->envios);
        $envio = $this->sender->envios[0];
        $this->assertSame([$this->agente->id], $envio['user_ids'], 'El admin ve el chat, pero avisarle de cada chat ajeno lo ahogaría.');
        $this->assertSame('Carla Cliente', $envio['payload']['title']);
        $this->assertSame('Hola, no tengo internet', $envio['payload']['body']);
        $this->assertSame('/chat?conversation=' . $this->conversation->id, $envio['payload']['url']);
        $this->assertSame('conv-' . $this->conversation->id, $envio['payload']['tag']);
        $this->assertSame('high', $envio['options']['urgency']);
    }

    public function test_un_chat_sin_asignar_le_avisa_a_los_admins_que_son_quienes_lo_ven(): void
    {
        $mensaje = $this->entrante();

        $this->notifier()->mensajeEntrante($mensaje->id);

        $this->assertSame([$this->admin->id], $this->sender->envios[0]['user_ids'], 'Un agente solo ve lo asignado a él (ChatController::index).');
    }

    public function test_asignado_a_un_asesor_desactivado_cae_a_los_admins(): void
    {
        $this->conversation->update(['assigned_to' => $this->staffAgente->id]);
        $this->staffAgente->update(['is_active' => false]);

        $this->notifier()->mensajeEntrante($this->entrante()->id);

        $this->assertSame([$this->admin->id], $this->sender->envios[0]['user_ids']);
    }

    public function test_cada_dispositivo_del_asesor_recibe_el_aviso(): void
    {
        $this->conversation->update(['assigned_to' => $this->staffAgente->id]);
        PushSubscription::create([
            'user_id'    => $this->agente->id,
            'endpoint'   => 'https://web.push.apple.com/QGuQyavXutnMH',
            'public_key' => 'p256dh',
            'auth_token' => 'auth',
        ]);

        $this->assertSame(2, $this->notifier()->mensajeEntrante($this->entrante()->id));
    }

    // ── Cuándo no se avisa ───────────────────────────────────────────────────

    public function test_mientras_el_bot_atiende_no_se_avisa_y_si_en_el_traspaso(): void
    {
        $this->conversation->update(['bot_active' => true]);
        $mensaje = $this->entrante('quiero hablar con un asesor');

        $this->assertSame(0, $this->notifier()->mensajeEntrante($mensaje->id));
        $this->assertSame([], $this->sender->envios);

        $this->conversation->updateQuietly(['bot_active' => false]);
        $this->notifier()->traspaso($this->conversation->id);

        $this->assertCount(1, $this->sender->envios);
        $this->assertStringContainsString('Carla Cliente necesita un asesor', $this->sender->envios[0]['payload']['title']);
        $this->assertSame('quiero hablar con un asesor', $this->sender->envios[0]['payload']['body']);
    }

    public function test_reacciones_y_avisos_de_sistema_no_avisan(): void
    {
        $this->assertSame(0, $this->notifier()->mensajeEntrante($this->entrante('Reaccionó con 👍', 'reaction')->id));
        $this->assertSame(0, $this->notifier()->mensajeEntrante($this->entrante('ℹ️ cambió de número', 'system')->id));
        $this->assertSame([], $this->sender->envios);
    }

    public function test_una_rafaga_del_mismo_chat_suena_una_sola_vez(): void
    {
        $this->notifier()->mensajeEntrante($this->entrante('hola')->id);
        $this->notifier()->mensajeEntrante($this->entrante('sigo sin internet')->id);
        $this->notifier()->mensajeEntrante($this->entrante('???')->id);

        $suena = array_map(fn ($e) => $e['payload']['renotify'], $this->sender->envios);
        $this->assertSame([true, false, false], $suena, 'Los siguientes actualizan el texto en silencio.');
        $this->assertSame('???', $this->sender->envios[2]['payload']['body'], 'La notificación muestra el último mensaje.');
    }

    public function test_sin_llaves_vapid_no_se_encola_nada(): void
    {
        Queue::fake();
        $this->sender->activo = false;

        SendChatPushNotification::encolar(SendChatPushNotification::ENTRANTE, $this->conversation->id, $this->entrante()->id);

        Queue::assertNothingPushed();
    }

    // ── Asignación manual ────────────────────────────────────────────────────

    public function test_asignar_un_chat_le_avisa_al_nuevo_duenio(): void
    {
        $this->entrante('¿me pueden ayudar?');
        $this->conversation->update(['assigned_to' => $this->staffAgente->id]);

        $this->notifier()->asignacion($this->conversation->id, $this->admin->id);

        $envio = $this->sender->envios[0];
        $this->assertSame([$this->agente->id], $envio['user_ids']);
        $this->assertSame('Ana Admin te asignó un chat', $envio['payload']['title']);
        $this->assertSame('Carla Cliente: ¿me pueden ayudar?', $envio['payload']['body']);
        $this->assertTrue($envio['payload']['renotify'], 'Una asignación siempre suena.');
    }

    public function test_asignarse_uno_mismo_no_avisa(): void
    {
        $this->conversation->update(['assigned_to' => $this->staffAgente->id]);

        $this->notifier()->asignacion($this->conversation->id, $this->agente->id);

        $this->assertSame([], $this->sender->envios);
    }

    public function test_el_endpoint_de_asignar_encola_el_aviso(): void
    {
        Queue::fake();
        Http::fake();

        $this->actingAs($this->admin)
            ->from('/chat')
            ->patch("/chat/conversations/{$this->conversation->id}/assign", ['staff_member_id' => $this->staffAgente->id])
            ->assertRedirect('/chat');

        Queue::assertPushed(SendChatPushNotification::class, fn ($job) => $job->kind === SendChatPushNotification::ASIGNACION
            && $job->conversationId === $this->conversation->id
            && $job->actorUserId === $this->admin->id);
    }

    // ── Desde la ingesta del webhook ─────────────────────────────────────────

    private function ingerir(string $texto, string $wamid): void
    {
        $whatsapp = $this->createMock(WhatsAppService::class);
        $whatsapp->method('forTenant')->willReturnSelf();

        (new ProcessIncomingWhatsAppMessage(
            ['from' => '573001112233', 'id' => $wamid, 'type' => 'text', 'text' => ['body' => $texto]],
            [['profile' => ['name' => 'Carla Cliente']]],
            $this->tenant->id,
        ))->handle($whatsapp);
    }

    public function test_un_mensaje_entrante_del_webhook_encola_el_aviso(): void
    {
        Queue::fake();

        $this->ingerir('hola, otra vez sin servicio', 'wamid.1');

        $mensaje = Message::where('wa_message_id', 'wamid.1')->firstOrFail();
        Queue::assertPushed(SendChatPushNotification::class, fn ($job) => $job->kind === SendChatPushNotification::ENTRANTE
            && $job->messageId === $mensaje->id
            && $job->delay === null);
    }

    public function test_si_el_bot_clasico_toma_el_chat_el_aviso_le_da_ventaja(): void
    {
        Queue::fake();
        // Conversación nueva: el bot clásico la saluda y la reclama en SU job,
        // que corre después. El aviso espera para no adelantársele.
        Conversation::query()->delete();

        $this->ingerir('buenas', 'wamid.2');

        Queue::assertPushed(HandleBotResponse::class);
        Queue::assertPushed(SendChatPushNotification::class, fn ($job) => $job->kind === SendChatPushNotification::ENTRANTE
            && $job->delay !== null);
    }

    // ── Suscripciones ────────────────────────────────────────────────────────

    private function suscribir(User $user, string $endpoint)
    {
        return $this->actingAs($user)->postJson('/push/subscriptions', [
            'endpoint'        => $endpoint,
            'keys'            => ['p256dh' => 'BNcRdreALRFX', 'auth' => 'tBHItJI5svbpez7KI4CCXg'],
            'contentEncoding' => 'aes128gcm',
        ]);
    }

    public function test_un_dispositivo_se_suscribe(): void
    {
        PushSubscription::query()->delete();

        $this->suscribir($this->agente, 'https://fcm.googleapis.com/fcm/send/abc123')->assertOk();

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id'  => $this->agente->id,
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
        ]);
    }

    public function test_un_endpoint_que_no_es_de_un_servicio_push_se_rechaza(): void
    {
        // El servidor le hace POST al endpoint: sin la lista de servicios, un
        // usuario con sesión podría apuntarlo a la red interna del droplet.
        foreach ([
            'http://fcm.googleapis.com/fcm/send/x',          // sin https
            'https://169.254.169.254/latest/meta-data',      // metadata de la nube
            'https://fcm.googleapis.com.evil.test/send/x',   // sufijo falso
            'https://localhost/x',
        ] as $endpoint) {
            $this->suscribir($this->agente, $endpoint)->assertStatus(422);
        }
    }

    public function test_si_otra_persona_entra_en_el_mismo_navegador_el_dispositivo_cambia_de_duenio(): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/compartido';

        $this->suscribir($this->agente, $endpoint)->assertOk();
        $this->suscribir($this->admin, $endpoint)->assertOk();

        $this->assertSame(1, PushSubscription::where('endpoint', $endpoint)->count());
        $this->assertSame($this->admin->id, PushSubscription::where('endpoint', $endpoint)->value('user_id'));
    }

    public function test_solo_se_puede_borrar_el_dispositivo_propio(): void
    {
        $ajeno = "https://fcm.googleapis.com/fcm/send/dispositivo-{$this->admin->id}";

        $this->actingAs($this->agente)->deleteJson('/push/subscriptions', ['endpoint' => $ajeno])->assertOk();

        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => $ajeno]);
    }

    public function test_sin_llaves_el_servidor_rechaza_suscripciones(): void
    {
        $this->sender->activo = false;

        $this->suscribir($this->agente, 'https://fcm.googleapis.com/fcm/send/x')->assertStatus(503);
    }

    // ── Sesión ───────────────────────────────────────────────────────────────

    public function test_cerrar_sesion_no_saca_al_usuario_de_sus_otros_dispositivos(): void
    {
        // logout() rotaba el remember_token: cerrar sesión en el PC invalidaba
        // el "mantener la sesión abierta" del teléfono.
        $this->agente->forceFill(['remember_token' => 'token-del-telefono'])->saveQuietly();

        $this->actingAs($this->agente)->post('/logout')->assertRedirect('/login');

        $this->assertSame('token-del-telefono', $this->agente->fresh()->remember_token);
        $this->assertGuest();
    }

    public function test_cerrar_sesion_deja_de_avisarle_a_ese_dispositivo_y_solo_a_ese(): void
    {
        $esteNavegador = "https://fcm.googleapis.com/fcm/send/dispositivo-{$this->agente->id}";
        PushSubscription::create([
            'user_id' => $this->agente->id, 'endpoint' => 'https://web.push.apple.com/telefono',
            'public_key' => 'p', 'auth_token' => 'a',
        ]);

        $this->actingAs($this->agente)->post('/logout', ['push_endpoint' => $esteNavegador]);

        $this->assertDatabaseMissing('push_subscriptions', ['endpoint' => $esteNavegador]);
        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => 'https://web.push.apple.com/telefono']);
    }

    public function test_mantener_la_sesion_dura_90_dias(): void
    {
        $this->assertSame(60 * 24 * 90, config('auth.guards.web.remember'));
    }

    public function test_un_token_vencido_vuelve_a_la_pagina_con_aviso_en_vez_del_419(): void
    {
        Route::middleware('web')->match(['post', 'patch'], '/_prueba-419', fn () => throw new TokenMismatchException());

        $this->from('/chat')->post('/_prueba-419')
            ->assertRedirect('/chat')
            ->assertSessionHas('error');

        // 303: con 302 el navegador repetiría el PATCH contra /chat (405).
        $this->from('/chat')->patch('/_prueba-419')->assertStatus(303);

        // Quien espera JSON (axios) sigue recibiendo el 419 tal cual.
        $this->postJson('/_prueba-419')->assertStatus(419);
    }

    // ── El envío real (librería + cifrado), sin salir a internet ─────────────

    public function test_el_envio_real_cifra_firma_y_borra_las_suscripciones_vencidas(): void
    {
        // El PHP portable de Windows no crea llaves EC sin un openssl.cnf
        // (OPENSSL_CONF). En Linux —el droplet— viene configurado.
        if (@openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]) === false) {
            $this->markTestSkipped('OpenSSL no crea llaves EC aquí: exportá OPENSSL_CONF apuntando a un openssl.cnf.');
        }

        $vapid = VAPID::createVapidKeys();
        config()->set('services.webpush', [
            'public_key'  => $vapid['publicKey'],
            'private_key' => $vapid['privateKey'],
            'subject'     => 'https://converza.test',
        ]);

        // Llaves de un "navegador" de verdad (P-256), para que el cifrado corra.
        $navegador = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($navegador)['ec'];
        $b64 = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $p256dh = $b64("\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
        $auth = $b64(random_bytes(16));

        PushSubscription::query()->delete();
        $viva = PushSubscription::create(['user_id' => $this->agente->id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/viva', 'public_key' => $p256dh, 'auth_token' => $auth]);
        $muerta = PushSubscription::create(['user_id' => $this->agente->id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/muerta', 'public_key' => $p256dh, 'auth_token' => $auth]);

        $sender = new SenderConClienteFalso([new Response(201), new Response(410)]);

        $entregadas = $sender->send([$viva, $muerta], ['title' => 'Hola', 'body' => 'Prueba'], ['TTL' => 60, 'urgency' => 'high']);

        $this->assertSame(1, $entregadas);
        $this->assertNotNull($viva->fresh());
        $this->assertNull($muerta->fresh(), 'Un 410 significa que el dispositivo ya no existe: se borra.');

        $peticion = $sender->historial[0]['request'];
        $this->assertSame('https://fcm.googleapis.com/fcm/send/viva', (string) $peticion->getUri());
        $this->assertStringStartsWith('vapid t=', $peticion->getHeaderLine('Authorization'));
        $this->assertSame('aes128gcm', $peticion->getHeaderLine('Content-Encoding'));
        $this->assertSame('high', $peticion->getHeaderLine('Urgency'));
        $this->assertStringNotContainsString('Prueba', (string) $peticion->getBody(), 'El contenido viaja cifrado.');
    }

    public function test_solo_se_aceptan_servicios_push_conocidos(): void
    {
        $this->assertTrue(WebPushSender::endpointPermitido('https://fcm.googleapis.com/fcm/send/x'));
        $this->assertTrue(WebPushSender::endpointPermitido('https://web.push.apple.com/x'));
        $this->assertTrue(WebPushSender::endpointPermitido('https://updates.push.services.mozilla.com/wpush/v2/x'));
        $this->assertTrue(WebPushSender::endpointPermitido('https://wns2-bl2p.notify.windows.com/w/?token=x'));
        $this->assertFalse(WebPushSender::endpointPermitido('https://evilfcm.googleapis.com.attacker.test/x'));
        $this->assertFalse(WebPushSender::endpointPermitido('https://notapush.apple.com.evil/x'));
        $this->assertFalse(WebPushSender::endpointPermitido('ftp://fcm.googleapis.com/x'));
    }
}

/** Registra lo que se habría enviado, sin salir a internet. */
class FakePushSender extends WebPushSender
{
    /** @var list<array{user_ids: list<int>, endpoints: list<string>, payload: array, options: array}> */
    public array $envios = [];

    public bool $activo = true;

    public function enabled(): bool
    {
        return $this->activo;
    }

    public function publicKey(): ?string
    {
        return $this->activo ? 'BFakeVapidKey' : null;
    }

    public function send(iterable $subscriptions, array $payload, array $options = []): int
    {
        $subs = collect($subscriptions);
        $this->envios[] = [
            'user_ids'  => $subs->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'endpoints' => $subs->pluck('endpoint')->all(),
            'payload'   => $payload,
            'options'   => $options,
        ];

        return $subs->count();
    }
}

/** El WebPushSender real, con las respuestas de los servicios push simuladas. */
class SenderConClienteFalso extends WebPushSender
{
    /** Peticiones que habrían salido (Middleware::history de Guzzle). */
    public array $historial = [];

    public function __construct(private array $respuestas) {}

    protected function httpClient(): ClientInterface
    {
        $stack = HandlerStack::create(new MockHandler($this->respuestas));
        $stack->push(Middleware::history($this->historial));

        return new GuzzleClient(['handler' => $stack]);
    }
}
