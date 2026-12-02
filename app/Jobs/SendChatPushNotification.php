<?php

namespace App\Jobs;

use App\Services\Push\ChatPushNotifier;
use App\Services\Push\WebPushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Notificación push al teléfono / navegador del asesor (docs/arquitectura.md §7.1).
 *
 * Va por la cola porque habla con servicios externos (FCM, Apple…) y la ingesta
 * de un mensaje no puede esperar a que respondan.
 */
class SendChatPushNotification implements ShouldQueue
{
    use Queueable;

    public const ENTRANTE   = 'entrante';
    public const TRASPASO   = 'traspaso';
    public const ASIGNACION = 'asignacion';

    // Un solo intento: si se cayó a la mitad, reintentar duplicaría el aviso a
    // los que ya lo recibieron. Un push perdido no pierde el mensaje: el chat
    // sigue marcado como no leído.
    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(
        public readonly string $kind,
        public readonly int $conversationId,
        public readonly ?int $messageId = null,
        public readonly ?int $actorUserId = null,
    ) {}

    /**
     * Encola el aviso sin que un fallo de la cola rompa a quien lo llama: el
     * push es un extra, la ingesta del mensaje o la asignación no pueden
     * fallar por él. Sin llaves VAPID no encola nada.
     */
    public static function encolar(
        string $kind,
        int $conversationId,
        ?int $messageId = null,
        ?int $actorUserId = null,
        int $retrasoSegundos = 0,
    ): void {
        try {
            if (! app(WebPushSender::class)->enabled()) {
                return;
            }

            $job = new static($kind, $conversationId, $messageId, $actorUserId);

            if ($retrasoSegundos > 0) {
                $job->delay(now()->addSeconds($retrasoSegundos));
            }

            // dispatch() encola en el destructor de PendingDispatch. Como
            // sentencia suelta, el temporal se destruye acá mismo, DENTRO del
            // try: con `$pending = static::dispatch(...)` se destruiría al salir
            // de la función y un Redis caído escaparía del catch.
            dispatch($job);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function handle(ChatPushNotifier $notifier): void
    {
        // Las consultas del notificador no dependen del binding 'tenant' (usan
        // tenant_id explícito), pero uno heredado de otro job del mismo worker
        // filtraría las relaciones. Se descarta antes y después.
        app()->forgetInstance('tenant');

        try {
            $entregadas = match ($this->kind) {
                self::ENTRANTE   => $this->messageId ? $notifier->mensajeEntrante($this->messageId) : 0,
                self::TRASPASO   => $notifier->traspaso($this->conversationId),
                self::ASIGNACION => $notifier->asignacion($this->conversationId, $this->actorUserId),
                default          => 0,
            };

            if ($entregadas > 0) {
                Log::info('Push: notificación enviada', [
                    'kind'            => $this->kind,
                    'conversation_id' => $this->conversationId,
                    'dispositivos'    => $entregadas,
                ]);
            }
        } finally {
            app()->forgetInstance('tenant');
        }
    }
}
