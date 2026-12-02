<script setup>
/**
 * Campana del encabezado: activar / probar / desactivar las notificaciones en
 * ESTE dispositivo, e instrucciones cuando el navegador no puede (iPhone sin
 * instalar, permiso bloqueado). La lógica vive en resources/js/push.js.
 */
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { usePush, activarPush, desactivarPush, probarPush, instalarApp, esIOS } from '@/push';

const { estado, ocupado, puedeInstalar, errorActivar } = usePush();

const abierto = ref(false);
const raiz = ref(null);
const resultadoPrueba = ref(null);

const visible = computed(() => estado.value !== 'apagado');
// Punto ámbar: hay algo que el asesor puede hacer para empezar a recibir avisos.
const pideAtencion = computed(() => ['inactivo', 'ios-instalar'].includes(estado.value));
const ios = esIOS();

// Sugerencia que aparece sola bajo la campana: sin ella casi nadie descubre
// que puede activar los avisos. "Ahora no" la calla una semana en este
// dispositivo. Flotante a propósito: un banner empujaría el alto del chat.
const CLAVE_SUGERENCIA = 'converza-push-sugerencia-hasta';
const sugerenciaCallada = ref(true);
try {
    sugerenciaCallada.value = Number(localStorage.getItem(CLAVE_SUGERENCIA) || 0) > Date.now();
} catch {
    // Sin localStorage (modo privado estricto): se muestra.
    sugerenciaCallada.value = false;
}
const mostrarSugerencia = computed(() => pideAtencion.value && !sugerenciaCallada.value && !abierto.value);

function callarSugerencia() {
    sugerenciaCallada.value = true;
    try {
        localStorage.setItem(CLAVE_SUGERENCIA, String(Date.now() + 7 * 24 * 3600 * 1000));
    } catch {
        // Se vuelve a mostrar en la próxima carga; no es grave.
    }
}

function activarDesdeSugerencia() {
    // Primero el permiso (activarPush lo pide antes de cualquier await: el
    // toque tiene que seguir "vivo" para el navegador). Si el asesor cierra el
    // cuadro sin responder, la sugerencia no vuelve a insistir en cada página:
    // Chrome silencia a los sitios que preguntan de más. Le queda la campana.
    activarPush().then(() => {
        // Si falló, el motivo está en el panel: se abre para que se vea.
        if (errorActivar.value) abierto.value = true;
    });
    callarSugerencia();
}

function verComoInstalar() {
    callarSugerencia();
    abierto.value = true;
}

function alternar() {
    abierto.value = !abierto.value;
    resultadoPrueba.value = null;
}

function clicFuera(e) {
    if (abierto.value && raiz.value && !raiz.value.contains(e.target)) abierto.value = false;
}

async function probar() {
    resultadoPrueba.value = 'enviando';
    try {
        const { entregadas } = await probarPush();
        resultadoPrueba.value = entregadas > 0 ? 'ok' : 'nada';
    } catch {
        resultadoPrueba.value = 'error';
    }
}

onMounted(() => document.addEventListener('mousedown', clicFuera));
onUnmounted(() => document.removeEventListener('mousedown', clicFuera));
</script>

<template>
    <div v-if="visible" ref="raiz" class="relative">
        <button
            @click="alternar"
            class="relative p-2 rounded-lg text-gray-500 hover:bg-gray-100 transition"
            :title="estado === 'activo' ? 'Notificaciones activas en este dispositivo' : 'Notificaciones'"
        >
            <!-- Campana (tachada si están bloqueadas) -->
            <svg v-if="estado === 'bloqueado'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9.143 17.082a24.248 24.248 0 003.844.148m-3.844-.148a23.856 23.856 0 01-5.455-1.31 8.964 8.964 0 002.3-5.542m3.155 6.852a3 3 0 005.667 1.97m1.965-2.277L21 21m-4.225-4.225a23.81 23.81 0 003.536-1.003A8.967 8.967 0 0118 9.75V9A6 6 0 006.53 6.53m10.245 10.245L6.53 6.53M3 3l3.53 3.53" /></svg>
            <svg v-else class="w-5 h-5" :class="estado === 'activo' ? 'text-accent' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" /></svg>
            <span v-if="pideAtencion" class="absolute top-1.5 right-1.5 w-2 h-2 rounded-full bg-amber-500 ring-2 ring-white"></span>
        </button>

        <!-- Sugerencia flotante (una vez por semana mientras no estén activas) -->
        <!-- En el teléfono la campana no está pegada al borde (a su derecha van el
             tema y la cuenta): anclado a ella, el panel se salía de la pantalla.
             Ahí va fijo al ancho de la pantalla, justo bajo el encabezado. -->
        <div v-if="mostrarSugerencia" class="fixed left-3 right-3 top-16 sm:absolute sm:left-auto sm:right-0 sm:top-11 sm:w-72 bg-white rounded-xl shadow-xl border border-amber-200 z-40 p-3 text-sm text-gray-700">
            <p class="font-medium text-gray-900">🔔 {{ estado === 'ios-instalar' ? 'Instala Converza para recibir avisos' : '¿Te avisamos cuando un cliente escriba?' }}</p>
            <p class="text-xs text-gray-500 mt-1">
                {{ estado === 'ios-instalar'
                    ? 'En iPhone las notificaciones llegan solo con la app agregada a la pantalla de inicio.'
                    : 'Llegan a este dispositivo aunque Converza esté cerrado o el teléfono bloqueado.' }}
            </p>
            <div class="flex gap-2 mt-3">
                <button v-if="estado === 'ios-instalar'" @click="verComoInstalar" class="flex-1 py-1.5 rounded-lg bg-accent text-white font-medium hover:bg-accent-hover transition">Ver cómo</button>
                <button v-else @click="activarDesdeSugerencia" class="flex-1 py-1.5 rounded-lg bg-accent text-white font-medium hover:bg-accent-hover transition">Activar</button>
                <button @click="callarSugerencia" class="py-1.5 px-3 rounded-lg text-gray-500 hover:bg-gray-100 transition">Ahora no</button>
            </div>
        </div>

        <Transition enter-active-class="transition ease-out duration-150" enter-from-class="opacity-0 scale-95" enter-to-class="opacity-100 scale-100" leave-active-class="transition ease-in duration-100" leave-from-class="opacity-100 scale-100" leave-to-class="opacity-0 scale-95">
            <div v-if="abierto" class="fixed left-3 right-3 top-16 sm:absolute sm:left-auto sm:right-0 sm:top-11 sm:w-80 bg-white rounded-xl shadow-xl border border-gray-200 z-50 p-4 text-sm text-gray-700 space-y-3">
                <p class="font-semibold text-gray-900">Notificaciones en este dispositivo</p>

                <!-- Activas -->
                <template v-if="estado === 'activo'">
                    <p class="flex items-center gap-2 text-accent font-medium">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                        Activas
                    </p>
                    <p class="text-gray-500 text-xs">Te avisamos cuando un cliente escribe en un chat tuyo (o sin asignar, si eres admin), cuando el bot te pasa una conversación y cuando te asignan una.</p>
                    <p v-if="!ios" class="text-gray-500 text-xs">En el PC llegan aunque cierres la pestaña, mientras el navegador siga abierto.</p>
                    <div class="flex gap-2">
                        <button @click="probar" :disabled="resultadoPrueba === 'enviando'" class="flex-1 py-2 rounded-lg bg-accent/10 text-accent font-medium hover:bg-accent/20 transition disabled:opacity-60">
                            {{ resultadoPrueba === 'enviando' ? 'Enviando…' : 'Enviar prueba' }}
                        </button>
                        <button @click="desactivarPush" :disabled="ocupado" class="py-2 px-3 rounded-lg text-gray-500 hover:bg-gray-100 transition disabled:opacity-60">Desactivar</button>
                    </div>
                    <p v-if="resultadoPrueba === 'ok'" class="text-xs text-accent">Enviada. Si no la ves, revisa que el sistema no tenga las notificaciones del navegador silenciadas (modo No molestar, Asistente de concentración).</p>
                    <p v-else-if="resultadoPrueba === 'nada'" class="text-xs text-amber-700">El servidor no pudo entregarla. Desactiva y vuelve a activar las notificaciones.</p>
                    <p v-else-if="resultadoPrueba === 'error'" class="text-xs text-red-600">No se pudo enviar la prueba. Recarga la página e inténtalo de nuevo.</p>
                </template>

                <!-- Se pueden activar -->
                <template v-else-if="estado === 'inactivo'">
                    <p class="text-gray-500">Recibe un aviso cuando un cliente te escriba, aunque Converza esté cerrado o el teléfono bloqueado.</p>
                    <button @click="activarPush" :disabled="ocupado" class="w-full py-2.5 rounded-lg bg-accent text-white font-semibold hover:bg-accent-hover transition disabled:opacity-60">
                        {{ ocupado ? 'Activando…' : 'Activar notificaciones' }}
                    </button>
                    <p v-if="errorActivar" class="text-xs text-red-600">{{ errorActivar }}</p>
                    <p v-else class="text-xs text-gray-400">El navegador te va a pedir permiso: toca «Permitir».</p>
                </template>

                <!-- iPhone / iPad sin instalar -->
                <template v-else-if="estado === 'ios-instalar'">
                    <p class="text-gray-500">En iPhone las notificaciones solo funcionan con Converza instalado en la pantalla de inicio (iOS 16.4 o más nuevo):</p>
                    <ol class="list-decimal pl-5 space-y-1 text-gray-600">
                        <li>Abre Converza en <b>Safari</b>.</li>
                        <li>Toca <b>Compartir</b> (el cuadro con la flecha hacia arriba).</li>
                        <li>Elige <b>Agregar a pantalla de inicio</b>.</li>
                        <li>Abre Converza desde el ícono nuevo, inicia sesión y toca esta campana para activarlas.</li>
                    </ol>
                </template>

                <!-- Bloqueadas -->
                <template v-else-if="estado === 'bloqueado'">
                    <p class="text-gray-500">Las notificaciones de Converza están bloqueadas en este navegador. Solo se pueden reactivar desde su configuración:</p>
                    <ul class="list-disc pl-5 space-y-1 text-gray-600 text-xs">
                        <li><b>PC (Chrome / Edge):</b> clic en el candado junto a la dirección → Notificaciones → Permitir, y recarga.</li>
                        <li><b>Android:</b> mantén presionado el ícono de Converza → Información de la app → Notificaciones → Activar.</li>
                        <li><b>iPhone:</b> Configuración → Notificaciones → Converza → Permitir notificaciones.</li>
                    </ul>
                </template>

                <!-- Navegador sin push -->
                <template v-else>
                    <p class="text-gray-500">Este navegador no admite notificaciones. Usa Chrome, Edge o Firefox en el PC o en Android.</p>
                </template>

                <!-- Instalar como app (Android / PC con Chrome o Edge) -->
                <div v-if="puedeInstalar" class="pt-3 border-t border-gray-100">
                    <button @click="instalarApp" class="w-full py-2 rounded-lg border border-accent/40 text-accent font-medium hover:bg-accent/5 transition">
                        Instalar Converza como app
                    </button>
                </div>
            </div>
        </Transition>
    </div>
</template>
