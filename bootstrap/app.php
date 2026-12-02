<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        // /health se registra acá, y no en routes/web.php, para que quede FUERA
        // del grupo `web`: sin sesión, sin CSRF, sin Inertia, sin ResolveTenant.
        // Esos middlewares dependen de Redis y de la BD —justo lo que /health
        // tiene que poder diagnosticar—, así que dentro del grupo un Redis caído
        // reventaría la ruta antes de llegar a comprobar nada.
        //
        // /up (el health de Laravel) se queda: es superficial y solo confirma que
        // PHP responde. /health es el que mira las dependencias.
        then: function () {
            Route::get('/health', [\App\Http\Controllers\HealthController::class, 'check'])
                ->name('health');

            // Estado del servicio de un ISP, para que ispwatch sepa si cortarle el
            // panel (Converza lee ispwatch en solo lectura y no puede hacerlo él).
            // Fuera del grupo `web` por lo mismo que /health: es una API con token,
            // no necesita sesión, CSRF ni Inertia.
            Route::get('/saas/estado/{ispwatchTenantId}', [\App\Http\Controllers\SaasStatusController::class, 'show'])
                ->whereNumber('ispwatchTenantId')
                ->middleware('throttle:120,1')
                ->name('saas.estado');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\ResolveTenant::class,
            \App\Http\Middleware\EnsureConsistentIdentity::class,
            // Después de los de arriba: necesita al usuario resuelto y las props
            // compartidas de Inertia para pintar la pantalla de suspendido.
            \App\Http\Middleware\EnsureServicioActivo::class,
        ]);
        $middleware->alias([
            'superadmin' => \App\Http\Middleware\EnsureSuperadmin::class,
            'role'       => \App\Http\Middleware\EnsureStaffRole::class,
            'internal'   => \App\Http\Middleware\EnsureInternalAccess::class,
        ]);
        $middleware->validateCsrfTokens(except: [
            'webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 419 = el token CSRF de la página ya no coincide con la sesión. Pasa
        // cuando la sesión expiró con la página abierta y el "Mantener la sesión
        // abierta" la renovó: la sesión nueva trae otro token. Inertia mostraba
        // la pantalla cruda "419 Page Expired" en un modal. Se vuelve a la
        // página con un aviso; ese GET trae el token nuevo y el reintento pasa.
        //
        // Solo para navegación (Inertia/HTML): una llamada que espera JSON
        // (axios, resources/js/push.js) recibe el 419 tal cual.
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, \Illuminate\Http\Request $request) {
            if ($response->getStatusCode() === 419 && ! $request->expectsJson()) {
                // 303 y no 302: el CSRF corre ANTES que HandleInertiaRequests, que es
                // quien convierte 302→303. Con 302 el navegador repite un PATCH o un
                // DELETE contra la página anterior (405); con 303 siempre vuelve por GET.
                return back(303)->with('error', 'La página llevaba mucho tiempo abierta. Vuelve a intentarlo.');
            }

            return $response;
        });
    })->create();
