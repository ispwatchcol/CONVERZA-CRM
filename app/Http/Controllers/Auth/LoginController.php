<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\PushSubscription;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        // Este dispositivo deja de recibir los avisos push de esta persona. El
        // navegador manda su endpoint (resources/js/push.js); sin él no se toca
        // nada, y los demás dispositivos del usuario siguen recibiendo.
        $endpoint = $request->input('push_endpoint');
        if (is_string($endpoint) && $endpoint !== '') {
            PushSubscription::where('user_id', $request->user()->id)
                ->where('endpoint', $endpoint)
                ->delete();
        }

        // logoutCurrentDevice y NO logout(): logout() rota el remember_token del
        // usuario, y eso invalida el "Recordarme" de TODOS sus dispositivos.
        // Cerrar sesión en el PC terminaba sacando al asesor del teléfono la
        // próxima vez que la sesión expiraba. Así solo sale este navegador.
        Auth::guard('web')->logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
