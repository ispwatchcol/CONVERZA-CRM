<?php

namespace App\Services\Push;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PushSubscription;
use App\Models\StaffMember;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Decide QUIÉN recibe la notificación push de un chat y QUÉ dice.
 *
 * A quién: a quien tiene la conversación en su bandeja, con la misma regla de
 * visibilidad que ChatController::index —
 *   - asignada → solo a esa persona (los admins la ven, pero avisarles de
 *     cada chat ajeno los ahogaría en notificaciones);
 *   - sin asignar → a los admins, que son los únicos que la ven (un agente
 *     solo ve lo que tiene asignado).
 *
 * Todo se consulta sin el global scope de tenant y con tenant_id explícito:
 * esto corre en un worker de la cola, donde el binding 'tenant' no es
 * confiable (ver ProcessIncomingWhatsAppMessage::handle).
 */
class ChatPushNotifier
{
    /**
     * Ventana en la que mensajes seguidos del mismo chat ACTUALIZAN la
     * notificación sin volver a sonar. Un cliente que manda cinco mensajes
     * cortos seguidos no debería hacer vibrar el teléfono cinco veces.
     */
    public const SILENCIO_SEGUNDOS = 30;

    /** Tipos de mensaje entrante que no merecen una notificación. */
    private const TIPOS_SIN_AVISO = ['reaction', 'system'];

    public function __construct(private readonly WebPushSender $sender) {}

    /** El cliente escribió. */
    public function mensajeEntrante(int $messageId): int
    {
        $message = Message::withoutGlobalScopes()->find($messageId);

        if (! $message || $message->status !== 'received' || in_array($message->type, self::TIPOS_SIN_AVISO, true)) {
            return 0;
        }

        $conversation = $this->conversacion($message->conversation_id);

        // Mientras el bot atiende, el asesor no tiene nada que hacer: se le
        // avisa cuando el bot le pasa la conversación (ver traspaso()).
        if (! $conversation || $conversation->bot_active) {
            return 0;
        }

        return $this->enviar($conversation, $this->recipientes($conversation), [
            'title' => $this->nombre($conversation),
            'body'  => $this->resumen($message),
        ]);
    }

    /** El bot terminó y le pasa la conversación a una persona. */
    public function traspaso(int $conversationId): int
    {
        $conversation = $this->conversacion($conversationId);

        if (! $conversation) {
            return 0;
        }

        return $this->enviar($conversation, $this->recipientes($conversation), [
            'title' => '🙋 ' . $this->nombre($conversation) . ' necesita un asesor',
            'body'  => $this->resumen($this->ultimoEntrante($conversation)) ?: 'El bot te pasó la conversación.',
        ]);
    }

    /** Alguien le asignó (o transfirió) la conversación a otra persona. */
    public function asignacion(int $conversationId, ?int $actorUserId): int
    {
        $conversation = $this->conversacion($conversationId);

        if (! $conversation || ! $conversation->assigned_to) {
            return 0;
        }

        // Asignarse uno mismo no es una novedad para nadie.
        $recipientes = array_values(array_diff($this->recipientes($conversation), [$actorUserId]));

        $actor = $actorUserId ? User::find($actorUserId)?->name : null;
        $previa = $this->resumen($this->ultimoEntrante($conversation));

        return $this->enviar($conversation, $recipientes, [
            'title' => $actor ? "{$actor} te asignó un chat" : 'Te asignaron un chat',
            'body'  => $this->nombre($conversation) . ($previa !== '' ? ": {$previa}" : ''),
        ], ruidosa: true);
    }

    /** Notificación de prueba a todos los dispositivos de un usuario. */
    public function prueba(User $user): int
    {
        return $this->sender->send(
            PushSubscription::where('user_id', $user->id)->get(),
            [
                'title'    => '🔔 Notificaciones activas',
                'body'     => 'Así te avisará Converza cuando un cliente escriba.',
                'url'      => '/chat',
                'tag'      => 'converza-prueba',
                'renotify' => true,
            ],
            ['TTL' => 300, 'urgency' => 'high'],
        );
    }

    /**
     * Ids de usuario que tienen esta conversación en su bandeja.
     *
     * @return array<int, int>
     */
    public function recipientes(Conversation $conversation): array
    {
        if ($conversation->assigned_to) {
            $userId = StaffMember::withoutGlobalScopes()
                ->where('tenant_id', $conversation->tenant_id)
                ->whereKey($conversation->assigned_to)
                ->where('is_active', true)
                ->value('user_id');

            if ($userId) {
                return [(int) $userId];
            }
            // Asignada a alguien que ya no está activo: la conversación quedó
            // huérfana y solo un admin puede rescatarla. Se avisa como sin dueño.
        }

        $admins = StaffMember::withoutGlobalScopes()
            ->where('tenant_id', $conversation->tenant_id)
            ->where('is_active', true)
            ->where('role', 'admin')
            ->whereNotNull('user_id')
            ->pluck('user_id');

        // El superadmin del SaaS actúa como admin en su propio tenant (User::staffRole).
        $superadmins = User::where('tenant_id', $conversation->tenant_id)
            ->where('is_superadmin', true)
            ->pluck('id');

        return $admins->merge($superadmins)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * @param  array<int, int>  $userIds
     * @param  array{title: string, body: string}  $contenido
     */
    private function enviar(Conversation $conversation, array $userIds, array $contenido, bool $ruidosa = false): int
    {
        if ($userIds === [] || ! $this->sender->enabled()) {
            return 0;
        }

        $porUsuario = PushSubscription::whereIn('user_id', $userIds)->get()->groupBy('user_id');
        $entregadas = 0;

        foreach ($porUsuario as $userId => $subs) {
            // Cache::add solo escribe si la clave no existe: el primer mensaje de
            // la ráfaga suena, los siguientes reemplazan el texto en silencio.
            $suena = $ruidosa || Cache::add(
                "push:suena:{$userId}:{$conversation->id}", true, self::SILENCIO_SEGUNDOS,
            );

            $entregadas += $this->sender->send($subs, $contenido + [
                'url'      => '/chat?conversation=' . $conversation->id,
                // Misma etiqueta por conversación: el teléfono muestra UNA
                // notificación por chat, con el último mensaje, no una pila.
                'tag'      => 'conv-' . $conversation->id,
                'renotify' => $suena,
            ], [
                // Si el teléfono está apagado, el aviso espera hasta 6 h. Más
                // tarde ya no sirve: el asesor verá el chat al abrir el panel.
                'TTL'     => 6 * 3600,
                // 'high' despierta a Android del modo de ahorro (Doze) al instante.
                'urgency' => 'high',
                // Mientras el teléfono no lo haya recibido, uno nuevo del mismo
                // chat reemplaza al pendiente en vez de acumularse.
                'topic'   => 'conv' . $conversation->id,
            ]);
        }

        return $entregadas;
    }

    private function conversacion(int $id): ?Conversation
    {
        return Conversation::withoutGlobalScopes()->find($id);
    }

    private function ultimoEntrante(Conversation $conversation): ?Message
    {
        return Message::withoutGlobalScopes()
            ->where('conversation_id', $conversation->id)
            ->where('status', 'received')
            ->where(fn ($q) => $q->whereNull('type')->orWhereNotIn('type', self::TIPOS_SIN_AVISO))
            ->latest('id')
            ->first();
    }

    private function nombre(Conversation $conversation): string
    {
        $contact = Contact::withoutGlobalScopes()->find($conversation->contact_id);

        return $contact?->display_name ?? 'Cliente';
    }

    private function resumen(?Message $message): string
    {
        if (! $message) {
            return '';
        }

        $texto = trim(preg_replace('/\s+/u', ' ', (string) ($message->body ?: $message->caption)) ?? '');

        return $texto !== '' ? Str::limit($texto, 140) : 'Nuevo mensaje';
    }
}
