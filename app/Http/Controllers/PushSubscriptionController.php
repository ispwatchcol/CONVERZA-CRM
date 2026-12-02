<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Services\Push\ChatPushNotifier;
use App\Services\Push\WebPushSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Alta y baja de los dispositivos que reciben notificaciones push.
 *
 * Lo llama resources/js/push.js con axios (JSON), no Inertia: es trabajo de
 * fondo que no cambia de página.
 */
class PushSubscriptionController extends Controller
{
    public function store(Request $request, WebPushSender $sender): JsonResponse
    {
        abort_unless($sender->enabled(), 503, 'Las notificaciones push no están configuradas en este servidor.');

        $data = $request->validate([
            'endpoint' => [
                'required', 'string', 'max:2048',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (! is_string($value) || ! WebPushSender::endpointPermitido($value)) {
                        $fail('El navegador entregó un servicio de notificaciones que no reconocemos.');
                    }
                },
            ],
            'keys.p256dh'     => ['required', 'string', 'max:255'],
            'keys.auth'       => ['required', 'string', 'max:255'],
            'contentEncoding' => ['nullable', 'string', 'in:aesgcm,aes128gcm'],
        ]);

        // Por endpoint y no por usuario: si en este navegador inicia sesión otra
        // persona, el dispositivo pasa a ser suyo en vez de avisarle a los dos.
        PushSubscription::updateOrCreate(
            ['endpoint' => $data['endpoint']],
            [
                'user_id'          => $request->user()->id,
                'public_key'       => $data['keys']['p256dh'],
                'auth_token'       => $data['keys']['auth'],
                'content_encoding' => $data['contentEncoding'] ?? 'aes128gcm',
                'user_agent'       => Str::limit((string) $request->userAgent(), 250, ''),
                'last_seen_at'     => now(),
            ],
        );

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $endpoint = $request->input('endpoint');

        if (is_string($endpoint) && $endpoint !== '') {
            PushSubscription::where('user_id', $request->user()->id)
                ->where('endpoint', $endpoint)
                ->delete();
        }

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, ChatPushNotifier $notifier): JsonResponse
    {
        $dispositivos = PushSubscription::where('user_id', $request->user()->id)->count();
        $entregadas = $dispositivos > 0 ? $notifier->prueba($request->user()) : 0;

        return response()->json([
            'dispositivos' => $dispositivos,
            'entregadas'   => $entregadas,
        ]);
    }
}
