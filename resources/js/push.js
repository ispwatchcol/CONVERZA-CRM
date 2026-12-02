/**
 * Notificaciones push de ESTE dispositivo (navegador o app instalada).
 *
 * Flujo:
 *   1. Al abrir el panel se registra public/sw.js y, si el dispositivo YA dio
 *      permiso, se confirma la suscripción con el servidor (sin preguntar nada).
 *   2. La primera vez, el asesor toca "Activar" (el permiso SOLO se puede pedir
 *      desde un toque: iPhone lo exige y Chrome bloquea a quien pregunta solo).
 *   3. El servidor guarda el dispositivo y le envía los avisos de sus chats
 *      (app/Services/Push/ChatPushNotifier.php).
 *
 * En iPhone el push solo existe dentro de la app instalada desde Safari
 * ("Agregar a pantalla de inicio", iOS 16.4+). En el navegador normal no hay
 * PushManager y se muestran las instrucciones para instalarla.
 */
import { ref } from 'vue';

const SW_URL = '/sw.js';

/**
 * 'apagado'      → el servidor no tiene llaves VAPID: no se muestra nada.
 * 'no-soportado' → este navegador no tiene push.
 * 'ios-instalar' → iPhone/iPad en el navegador: hay que instalar la app.
 * 'bloqueado'    → el usuario negó el permiso; solo se cambia desde el navegador.
 * 'inactivo'     → se puede activar con un toque.
 * 'activo'       → este dispositivo recibe avisos.
 */
const estado = ref('apagado');
const ocupado = ref(false);
const puedeInstalar = ref(false);
const errorActivar = ref(null);

let vapidKey = null;
let registro = null;
let sincronizado = false;
let eventoInstalar = null;

// ── Detección ────────────────────────────────────────────────────────────────

function soportado() {
    return typeof window !== 'undefined'
        && 'serviceWorker' in navigator
        && 'PushManager' in window
        && 'Notification' in window;
}

export function esIOS() {
    if (typeof navigator === 'undefined') return false;
    const ua = navigator.userAgent || '';
    // iPadOS se presenta como Mac; lo delata la pantalla táctil.
    return /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
}

export function esAppInstalada() {
    if (typeof window === 'undefined') return false;
    return window.matchMedia?.('(display-mode: standalone)').matches || navigator.standalone === true;
}

// ── Ayudantes ────────────────────────────────────────────────────────────────

function llaveABytes(base64url) {
    const relleno = '='.repeat((4 - (base64url.length % 4)) % 4);
    const base64 = (base64url + relleno).replace(/-/g, '+').replace(/_/g, '/');
    const crudo = atob(base64);
    return Uint8Array.from(crudo, (c) => c.charCodeAt(0));
}

/** ¿La suscripción del navegador se creó con la llave actual del servidor? */
function mismaLlave(sub) {
    const actual = sub.options?.applicationServerKey;
    if (!actual) return true; // el navegador no la expone: no hay con qué comparar
    const a = new Uint8Array(actual);
    const b = llaveABytes(vapidKey);
    return a.length === b.length && a.every((v, i) => v === b[i]);
}

async function registrar() {
    if (registro) return registro;
    try {
        registro = await navigator.serviceWorker.register(SW_URL, { scope: '/' });
    } catch (e) {
        console.warn('[push] no se pudo registrar el service worker', e);
        registro = null;
    }
    return registro;
}

async function suscripcionActual() {
    const reg = await registrar();
    return reg ? reg.pushManager.getSubscription() : null;
}

async function suscribirYGuardar() {
    const reg = await registrar();
    if (!reg) throw new Error('sin service worker');
    await navigator.serviceWorker.ready;

    let sub = await reg.pushManager.getSubscription();
    // Si el servidor cambió de llaves, la suscripción vieja ya no sirve.
    if (sub && !mismaLlave(sub)) {
        await sub.unsubscribe();
        sub = null;
    }
    if (!sub) {
        sub = await reg.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: llaveABytes(vapidKey),
        });
    }

    const json = sub.toJSON();
    const codificaciones = window.PushManager?.supportedContentEncodings || ['aesgcm'];
    await window.axios.post('/push/subscriptions', {
        endpoint: json.endpoint,
        keys: json.keys,
        contentEncoding: codificaciones.includes('aes128gcm') ? 'aes128gcm' : 'aesgcm',
    });
}

async function recalcularEstado() {
    if (!vapidKey) return (estado.value = 'apagado');
    if (!soportado()) return (estado.value = esIOS() && !esAppInstalada() ? 'ios-instalar' : 'no-soportado');
    if (Notification.permission === 'denied') return (estado.value = 'bloqueado');
    const sub = await suscripcionActual();
    estado.value = sub && Notification.permission === 'granted' ? 'activo' : 'inactivo';
}

// ── API para los componentes ─────────────────────────────────────────────────

/**
 * Se llama al montar el layout del panel. Una sola vez por carga de página:
 * el layout se vuelve a montar en cada navegación de Inertia.
 */
export async function iniciarPush(llavePublica) {
    vapidKey = llavePublica || null;
    if (sincronizado) return;
    sincronizado = true;

    if (soportado()) {
        navigator.serviceWorker.addEventListener('message', (e) => {
            if (e.data?.type === 'converza:push') window.dispatchEvent(new CustomEvent('converza:push'));
            if (e.data?.type === 'converza:open' && e.data.url) window.location.href = e.data.url;
        });
    }

    // Con permiso ya dado, se confirma la suscripción en silencio: cubre al
    // que vuelve a iniciar sesión en este dispositivo y al navegador que
    // renovó su suscripción por su cuenta.
    if (vapidKey && soportado() && Notification.permission === 'granted') {
        try {
            await suscribirYGuardar();
        } catch (e) {
            console.warn('[push] no se pudo confirmar la suscripción', e);
        }
    }

    await recalcularEstado();
}

/** Traduce los fallos típicos de la suscripción a algo que el asesor pueda resolver. */
function explicarError(e) {
    if (e?.response) return 'El servidor no pudo guardar este dispositivo. Recarga la página e inténtalo de nuevo.';
    const texto = `${e?.name ?? ''} ${e?.message ?? ''}`.toLowerCase();
    if (texto.includes('permission') || texto.includes('notallowed')) {
        return 'Este navegador no permite notificaciones aquí (¿ventana de incógnito?). Ábrelo en una ventana normal.';
    }
    if (texto.includes('push service') || texto.includes('abort')) {
        // Brave trae el servicio push apagado de fábrica.
        return 'El servicio de notificaciones del navegador no respondió. En Brave: Configuración → Privacidad → activa «Usar los servicios de Google para mensajes push».';
    }
    return 'No se pudieron activar las notificaciones en este navegador. Prueba con Chrome o Edge.';
}

/** Tiene que llamarse directo desde un clic: el permiso se pide antes de cualquier await. */
export async function activarPush() {
    if (!soportado() || !vapidKey) return;
    const pedido = Notification.requestPermission();
    ocupado.value = true;
    errorActivar.value = null;
    try {
        const permiso = await pedido;
        if (permiso === 'granted') await suscribirYGuardar();
    } catch (e) {
        console.warn('[push] no se pudo activar', e);
        errorActivar.value = explicarError(e);
    } finally {
        ocupado.value = false;
        await recalcularEstado();
    }
}

export async function desactivarPush() {
    ocupado.value = true;
    try {
        const sub = await suscripcionActual();
        if (sub) {
            try {
                await window.axios.delete('/push/subscriptions', { data: { endpoint: sub.endpoint } });
            } catch {
                // Si el servidor no responde, igual se desuscribe el navegador:
                // el próximo envío dará 410 y el servidor la borrará solo.
            }
            await sub.unsubscribe();
        }
    } finally {
        ocupado.value = false;
        await recalcularEstado();
    }
}

/** @returns {Promise<{dispositivos: number, entregadas: number}>} */
export async function probarPush() {
    const { data } = await window.axios.post('/push/test');
    return data;
}

/**
 * Endpoint de este dispositivo, para que el logout deje de enviarle avisos.
 * Con tope de tiempo: cerrar sesión no puede quedarse esperando al navegador.
 */
export async function endpointDeEsteDispositivo() {
    if (!soportado()) return null;
    // getRegistration() solo consulta: cerrar sesión no debe registrar el
    // service worker en un servidor que tiene el push apagado.
    const buscar = navigator.serviceWorker.getRegistration('/')
        .then((reg) => (reg ? reg.pushManager.getSubscription() : null));
    const tope = new Promise((resolve) => setTimeout(() => resolve(null), 1500));
    try {
        const sub = await Promise.race([buscar, tope]);
        return sub?.endpoint ?? null;
    } catch {
        return null;
    }
}

// ── Instalar la app (Android / PC con Chrome o Edge) ─────────────────────────
// El navegador avisa que la app se puede instalar con 'beforeinstallprompt';
// se guarda el evento para ofrecer el botón dentro del panel.
if (typeof window !== 'undefined') {
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        eventoInstalar = e;
        puedeInstalar.value = true;
    });
    window.addEventListener('appinstalled', () => {
        eventoInstalar = null;
        puedeInstalar.value = false;
    });
}

export async function instalarApp() {
    if (!eventoInstalar) return;
    eventoInstalar.prompt();
    await eventoInstalar.userChoice.catch(() => null);
    eventoInstalar = null;
    puedeInstalar.value = false;
}

export function usePush() {
    return { estado, ocupado, puedeInstalar, errorActivar };
}
