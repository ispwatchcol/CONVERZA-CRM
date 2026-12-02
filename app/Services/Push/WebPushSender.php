<?php

namespace App\Services\Push;

use App\Models\PushSubscription;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;

/**
 * Envía notificaciones push del navegador (Web Push con llaves VAPID).
 *
 * Es el único punto que habla con los servicios push (FCM de Google, Apple,
 * Mozilla, WNS de Windows). El contenido viaja cifrado de punta a punta hasta
 * el navegador: el servicio push no puede leerlo.
 *
 * Sin llaves en el .env el push queda apagado (enabled() = false) y nada se
 * encola: así el entorno local y las pruebas no salen a internet.
 */
class WebPushSender
{
    /**
     * Servicios push aceptados. El endpoint lo manda el navegador y el servidor
     * le hace un POST: sin esta lista, cualquier usuario con sesión podría
     * registrar una URL interna y usar al droplet de proxy (SSRF).
     */
    private const HOSTS_PERMITIDOS = [
        'fcm.googleapis.com',          // Chrome, Android, Samsung Internet, Opera, Brave
        'push.services.mozilla.com',   // Firefox
        'push.apple.com',              // Safari en Mac y iPhone (app instalada)
        'notify.windows.com',          // Edge en Windows (WNS)
    ];

    /** Segundos de espera por servicio push. Corre dentro de un worker de la cola. */
    private const TIMEOUT = 10;

    private ?WebPush $webPush = null;

    public function enabled(): bool
    {
        return filled(config('services.webpush.public_key'))
            && filled(config('services.webpush.private_key'));
    }

    public function publicKey(): ?string
    {
        return $this->enabled() ? (string) config('services.webpush.public_key') : null;
    }

    public static function endpointPermitido(string $endpoint): bool
    {
        $partes = parse_url($endpoint);

        if (($partes['scheme'] ?? null) !== 'https' || empty($partes['host'])) {
            return false;
        }

        $host = strtolower($partes['host']);

        foreach (self::HOSTS_PERMITIDOS as $permitido) {
            if ($host === $permitido || str_ends_with($host, '.' . $permitido)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Envía el mismo contenido a cada suscripción. Devuelve cuántas lo aceptaron.
     *
     * Una suscripción que el servicio push da por muerta (404/410: el usuario
     * desinstaló la app, borró los datos del sitio o revocó el permiso) se borra
     * acá mismo: seguir enviándole solo gasta tiempo del worker.
     *
     * @param  iterable<PushSubscription>  $subscriptions
     * @param  array<string, mixed>  $payload  Lo que recibe public/sw.js en el evento push.
     * @param  array{TTL?: int, urgency?: string, topic?: string}  $options
     */
    public function send(iterable $subscriptions, array $payload, array $options = []): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $entregadas = 0;

        foreach ($subscriptions as $sub) {
            try {
                $report = $this->client()->sendOneNotification(
                    Subscription::create([
                        'endpoint'        => $sub->endpoint,
                        'publicKey'       => $sub->public_key,
                        'authToken'       => $sub->auth_token,
                        'contentEncoding' => $sub->content_encoding ?: 'aes128gcm',
                    ]),
                    $json,
                    $options,
                );
            } catch (\Throwable $e) {
                // Llaves del navegador corruptas, red caída… Una suscripción rota
                // no puede impedir que les llegue a los demás dispositivos.
                Log::warning('Push: no se pudo enviar', [
                    'subscription_id' => $sub->id,
                    'user_id'         => $sub->user_id,
                    'error'           => $e->getMessage(),
                ]);
                continue;
            }

            if ($report->isSuccess()) {
                $entregadas++;
                continue;
            }

            if ($report->isSubscriptionExpired()) {
                Log::info('Push: suscripción vencida, se borra', [
                    'subscription_id' => $sub->id,
                    'user_id'         => $sub->user_id,
                ]);
                $sub->delete();
                continue;
            }

            Log::warning('Push: el servicio push rechazó la notificación', [
                'subscription_id' => $sub->id,
                'user_id'         => $sub->user_id,
                'status'          => $report->getResponse()?->getStatusCode(),
                'reason'          => $report->getReason(),
            ]);
        }

        return $entregadas;
    }

    private function client(): WebPush
    {
        if ($this->webPush) {
            return $this->webPush;
        }

        $this->webPush = new WebPush(
            [
                'VAPID' => [
                    'subject'    => (string) config('services.webpush.subject'),
                    'publicKey'  => (string) config('services.webpush.public_key'),
                    'privateKey' => (string) config('services.webpush.private_key'),
                ],
            ],
            [],
            $this->httpClient(),
        );

        return $this->webPush;
    }

    /** Separado para que las pruebas pongan un cliente falso y nada salga a internet. */
    protected function httpClient(): ClientInterface
    {
        return new GuzzleClient(['timeout' => self::TIMEOUT, 'connect_timeout' => 5]);
    }
}
