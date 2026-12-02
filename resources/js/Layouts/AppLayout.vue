<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import Logo from '@/Components/Logo.vue';
import PushNotificationsMenu from '@/Components/PushNotificationsMenu.vue';
import { iniciarPush, endpointDeEsteDispositivo } from '@/push';

const page = usePage();
// En el editor de flujos el menú arranca plegado: el lienzo necesita el ancho.
const startsCollapsed = () => { try { return route().current() === 'flows.edit'; } catch { return false; } };
const sidebarOpen = ref(typeof window !== 'undefined' ? window.innerWidth >= 768 && !startsCollapsed() : true);
const flashMessage = ref(null);
const flashType = ref('success');

// ─── User ─────────────────────────────────────────────────────────────────────
const authUser = computed(() => page.props.auth?.user ?? null);
const userInitial = computed(() => (authUser.value?.name?.[0] ?? 'U').toUpperCase());

// Session identity guard: detects when another tab replaces the shared session cookie
// by logging in as a different user. Uses flush:'sync' so the flag is set BEFORE Vue
// flushes DOM updates — the blocking screen renders instead of the new tenant's data.
// Also watches tenant.slug as defense-in-depth (tenant change without user change
// should be impossible architecturally, but we guard it anyway).
const mountedUserId = page.props.auth?.user?.id ?? null;
const mountedTenantSlug = page.props.tenant?.slug ?? null;
const isSessionValid = ref(true);
watch(
    () => [page.props.auth?.user?.id, page.props.tenant?.slug],
    ([newUserId, newTenantSlug]) => {
        if (mountedUserId === null) return;
        if (
            newUserId !== mountedUserId ||
            (mountedTenantSlug !== null && newTenantSlug !== mountedTenantSlug)
        ) {
            isSessionValid.value = false;
            window.location.href = '/login';
        }
    },
    { flush: 'sync' }
);
const showUserMenu = ref(false);

async function logout() {
    // Notifica a otras pestañas para que cierren la sesión antes de que el
    // servidor la invalide — así el estado visual es inmediato.
    localStorage.setItem('converza-tab-logout', Date.now().toString());
    // Con el endpoint, el servidor deja de mandar avisos push a ESTE
    // dispositivo (los demás del usuario siguen). Ver LoginController::destroy.
    const pushEndpoint = await endpointDeEsteDispositivo();
    router.post(route('logout'), pushEndpoint ? { push_endpoint: pushEndpoint } : {});
}

function handleTabLogout(e) {
    if (e.key === 'converza-tab-logout') {
        // Otra pestaña cerró sesión → hard-redirect para limpiar todo el estado
        window.location.href = '/login';
    }
}

// ─── Theme ────────────────────────────────────────────────────────────────────
// Modes: 'light' | 'dark' | 'system'
const theme = ref(localStorage.getItem('converza-theme') || 'system');

function applyTheme(mode) {
    const html = document.documentElement;
    if (mode === 'dark' || (mode === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
        html.classList.add('dark');
    } else {
        html.classList.remove('dark');
    }
}

function setTheme(mode) {
    theme.value = mode;
    localStorage.setItem('converza-theme', mode);
    applyTheme(mode);
    showThemeMenu.value = false;
}

onMounted(() => {
    // Service worker + suscripción push de este dispositivo (una vez por carga).
    iniciarPush(page.props.push?.vapidPublicKey);
    applyTheme(theme.value);
    // Listen for system preference changes
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if (theme.value === 'system') applyTheme('system');
    });
});

const showThemeMenu = ref(false);
const themeMenuRef = ref(null);
const userMenuRef = ref(null);

// Toggle exclusivo: abrir uno cierra el otro.
function toggleThemeMenu() {
    showUserMenu.value = false;
    showThemeMenu.value = !showThemeMenu.value;
}
function toggleUserMenu() {
    showThemeMenu.value = false;
    showUserMenu.value = !showUserMenu.value;
}

// Click fuera de cualquier dropdown abierto → lo cierra.
function handleDocumentClick(e) {
    if (showThemeMenu.value && themeMenuRef.value && !themeMenuRef.value.contains(e.target)) {
        showThemeMenu.value = false;
    }
    if (showUserMenu.value && userMenuRef.value && !userMenuRef.value.contains(e.target)) {
        showUserMenu.value = false;
    }
}

const themeIcon = computed(() => {
    if (theme.value === 'dark') return 'moon';
    if (theme.value === 'light') return 'sun';
    return 'system';
});

// ─── Support WhatsApp ─────────────────────────────────────────────────────────
// Soporte del SaaS: número de Axel que ven los admins de tenants cuando
// necesitan ayuda con Converza. El saludo se arma dinámicamente con el nombre
// del user y del workspace para que sepamos al toque quién escribe.
const SUPPORT_PHONE = '573125759381'; // +57 312 575 9381

const SUPPORT_WHATSAPP = computed(() => {
    const userName = authUser.value?.name?.split(' ')[0] || 'Hola';
    const tenantName = page.props.tenant?.name || 'mi workspace';
    const greeting = `¡Hola! Soy ${userName} del workspace "${tenantName}" en Converza CRM y necesito ayuda con:`;
    return `https://wa.me/${SUPPORT_PHONE}?text=${encodeURIComponent(greeting)}`;
});

// ─── WhatsApp API status ──────────────────────────────────────────────────────
const whatsappConnected = computed(() => page.props.whatsappStatus?.connected === true);
const whatsappStatusLabel = computed(() => whatsappConnected.value ? 'Conectado' : 'Desconectado');

// ─── Navigation ───────────────────────────────────────────────────────────────
const currentRoute = computed(() => {
    try { return route().current(); } catch { return ''; }
});

// El menú va en grupos según lo que se hace, no en una lista plana de 17:
// atender, automatizar (todo lo del bot junto), equipo y cuenta. `match` son los
// patrones de ruta que dejan el ítem resaltado (por defecto, su familia de rutas).
const navGroups = [
    {
        label: null,
        items: [
            { name: 'Dashboard', route: 'dashboard', icon: 'dashboard' },
        ],
    },
    {
        label: 'Atención',
        items: [
            { name: 'Chat', route: 'chat.index', icon: 'chat' },
            { name: 'Contactos', route: 'contacts.index', icon: 'contacts' },
            { name: 'Etiquetas', route: 'labels.index', icon: 'labels' },
            { name: 'Respuestas Rápidas', route: 'quick-replies.index', icon: 'quickreplies' },
            { name: 'Notas de Cierre', route: 'closing-notes.index', icon: 'closingnotes' },
        ],
    },
    {
        label: 'Bot y automatización',
        items: [
            // El Workspace de flujos decide qué se le dice a TODOS los clientes:
            // solo admin. La ruta también está cerrada con 'role:admin'.
            { name: 'Flujos del bot', route: 'flows.index', icon: 'flows', adminOnly: true },
            // El prompt y el modelo de cada agente IA (bloque «Agente IA» de un flujo).
            { name: 'Agentes IA', route: 'ai-agents.index', icon: 'agents', adminOnly: true },
            // El bot clásico (menú fijo) vive en /settings/bot: se muestra aquí,
            // con los flujos, y no escondido dentro de Configuración.
            { name: 'Bot clásico', route: 'settings.bot.index', icon: 'bot', match: ['settings.bot.*'] },
            // Comprobantes de pago de TODAS las conversaciones y registro de
            // plata en ispwatch: solo admin.
            { name: 'Pagos reportados', route: 'payments.index', icon: 'payments', adminOnly: true },
            { name: 'Notificaciones', route: 'notifications.index', icon: 'bell' },
            { name: 'Plantillas', route: 'templates.index', icon: 'templates' },
            { name: 'Campañas', route: 'campaigns.index', icon: 'campaigns' },
        ],
    },
    {
        label: 'Equipo',
        items: [
            { name: 'Staff', route: 'staff.index', icon: 'staff' },
            { name: 'Equipos', route: 'teams.index', icon: 'teams' },
            { name: 'Métricas', route: 'metrics.index', icon: 'metrics' },
        ],
    },
    {
        label: 'Cuenta',
        items: [
            // Conexiones (WhatsApp, ispwatch), IA, medios de pago, asignación…
            { name: 'Configuración', route: 'settings.index', icon: 'settings' },
            { name: 'Manual', route: 'manual.index', icon: 'manual' },
            // Soporte con NOSOTROS (no con los clientes del ISP): es la relación
            // comercial del workspace, así que solo la ve el admin. La ruta
            // también está cerrada con 'role:admin' — esto es cortesía visual.
            { name: 'Soporte', route: 'support.index', icon: 'support', adminOnly: true },
        ],
    },
];

const navItems = navGroups.flatMap(g => g.items);

// Items que solo ven los superadmins del SaaS (no admins de tenants).
const superadminNavItems = [
    { name: 'Tenants', route: 'admin.tenants.index', icon: 'tenants' },
];

const isSuperadmin = computed(() => authUser.value?.is_superadmin === true);
const canBrain     = computed(() => authUser.value?.can_brain === true);
const isTenantAdmin = computed(() => authUser.value?.role === 'admin');

// Los items marcados adminOnly no se le pintan al asesor. La autorización real
// vive en las rutas; esto solo evita ofrecerle un enlace que le daría 403.
const visibleNavGroups = computed(() => navGroups
    .map(g => ({ ...g, items: g.items.filter(i => !i.adminOnly || isTenantAdmin.value) }))
    .filter(g => g.items.length > 0));

// Items del Core Brain (equipo interno del founder).
const brainNavItems = [
    { name: 'Cockpit', route: 'brain.cockpit', activePrefix: 'brain.cockpit', icon: 'brain-cockpit' },
    { name: 'Cuentas', route: 'brain.accounts.index', activePrefix: 'brain.accounts', icon: 'brain-accounts' },
    { name: 'Tickets', route: 'brain.tickets.index', activePrefix: 'brain.tickets', icon: 'brain-tickets', badge: 'pendientes' },
    { name: 'Finanzas', route: 'brain.finance.index', activePrefix: 'brain.finance', icon: 'brain-finance' },
];

// Tickets esperando respuesta nuestra. El badge existe por la misma razón que la
// bandeja: si nadie mira, el portal del ISP es peor que el WhatsApp de siempre,
// porque el cliente cree que ya lo recibimos.
const brainPendientes = computed(() => page.props.brainPendientes ?? 0);

function isBrainActive(prefix) {
    return currentRoute.value?.startsWith(prefix);
}

function isActive(routeName) {
    return currentRoute.value?.startsWith(routeName.split('.')[0]);
}

// Un ítem está activo por sus patrones `match` o, si no los tiene, por su
// familia de rutas. «Bot clásico» (settings.bot.*) y «Configuración»
// (settings.index) comparten familia: sin `match` se resaltarían los dos.
function isItemActive(item) {
    if (item.match) {
        return item.match.some(p => { try { return route().current(p); } catch { return false; } });
    }
    if (item.route === 'settings.index') return currentRoute.value === 'settings.index';
    return isActive(item.route);
}

// El FAB de soporte es fixed bottom-6 right-6 en todo el viewport. En el Chat
// (resources/js/Pages/Chat/Index.vue) el composer tiene su propio botón de
// enviar en esa misma esquina, y en mobile el FAB queda encima tapándolo o
// impidiendo el tap. El agente ya está dentro de la herramienta de WhatsApp
// en esa página, así que el acceso directo de soporte es redundante ahí.
const isChatPage = computed(() => currentRoute.value === 'chat.index');

// En el editor de flujos el FAB tapa el minimapa y el panel del simulador.
const hideSupportFab = computed(() => isChatPage.value || currentRoute.value === 'flows.edit');

// ─── Flash ────────────────────────────────────────────────────────────────────
// Sin { deep: true }: Vue usa Object.is() para comparar el valor retornado por
// el getter. El polling reutiliza la misma referencia del objeto flash (Inertia
// solo hace spread del top-level page.props), así que Object.is retorna true y
// el callback NO se dispara. Una respuesta real del servidor siempre produce un
// objeto nuevo desde JSON → referencia distinta → callback sí se dispara.
// lastShownFlash es defensa adicional: si por alguna razón el watcher sí
// dispara con la misma referencia, la comparación === lo descarta.
let flashTimeout = null;
let lastShownFlash = null;
watch(() => page.props.flash, (flash) => {
    const msg = flash?.success || flash?.error;
    if (!msg || flash === lastShownFlash) return;
    lastShownFlash = flash;
    if (flashTimeout) clearTimeout(flashTimeout);
    flashMessage.value = msg;
    flashType.value = flash?.success ? 'success' : 'error';
    flashTimeout = setTimeout(() => {
        flashMessage.value = null;
        flashTimeout = null;
    }, 4000);
}, { immediate: true });

watch(currentRoute, () => { 
    if (typeof window !== 'undefined' && window.innerWidth < 768) {
        sidebarOpen.value = false; 
    }
});

function handleEsc(e) {
    if (e.key === 'Escape') {
        if (typeof window !== 'undefined' && window.innerWidth < 768) {
            sidebarOpen.value = false;
        }
        showThemeMenu.value = false;
        showUserMenu.value = false;
    }
}
onMounted(() => {
    document.addEventListener('keydown', handleEsc);
    document.addEventListener('mousedown', handleDocumentClick);
    window.addEventListener('storage', handleTabLogout);
});
onUnmounted(() => {
    document.removeEventListener('keydown', handleEsc);
    document.removeEventListener('mousedown', handleDocumentClick);
    window.removeEventListener('storage', handleTabLogout);
});
</script>

<template>
    <!-- Session invalidation screen: shown synchronously before any DOM update when
         another tab replaces the session cookie. Prevents rendering sensitive data. -->
    <div v-if="!isSessionValid" class="h-screen flex items-center justify-center bg-gray-50">
        <p class="text-gray-400 text-sm">Redirigiendo…</p>
    </div>

    <div v-else class="h-screen flex overflow-hidden bg-gray-100">

        <!-- Mobile overlay -->
        <div v-if="sidebarOpen" class="fixed inset-0 z-40 bg-black/50 md:hidden" @click="sidebarOpen = false"></div>

        <!-- ── Sidebar ──────────────────────────────────────────────────────── -->
        <aside
            class="fixed inset-y-0 left-0 z-50 bg-sidebar flex flex-col transform transition-all duration-300 ease-in-out md:relative"
            :class="[
                sidebarOpen ? 'w-64 translate-x-0' : 'w-20 -translate-x-full md:translate-x-0'
            ]"
        >
            <!-- Logo -->
            <div class="flex items-center h-16 shrink-0 border-b border-white/10"
                 :class="sidebarOpen ? 'px-5 justify-between' : 'justify-center'">
                 
                <!-- Logo & Title -->
                <Link
                    v-show="sidebarOpen"
                    :href="route('dashboard')"
                    class="flex items-center space-x-3 overflow-hidden group"
                    title="Ir al inicio"
                >
                    <Logo size="sm" />
                    <div class="truncate">
                        <h1 class="text-white font-bold text-lg tracking-tight group-hover:text-accent transition-colors">CONVERZA</h1>
                        <p class="text-text-muted text-[10px] uppercase tracking-widest">CRM &amp; Chatbot</p>
                    </div>
                </Link>

                <!-- Hamburger inside sidebar -->
                <button @click="sidebarOpen = !sidebarOpen" class="p-2 rounded-lg text-gray-400 hover:text-white hover:bg-white/10 transition hidden md:block shrink-0" title="Alternar menú">
                   <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" /></svg>
                </button>
            </div>

            <!-- Nav -->
            <nav class="flex-1 overflow-y-auto py-4 px-3 space-y-0.5"
                 :class="!sidebarOpen && 'flex flex-col items-center px-0 space-y-2'">
                <template v-for="(group, gi) in visibleNavGroups" :key="group.label ?? 'inicio'">
                <!-- Etiqueta del grupo (plegado: una raya) -->
                <div v-if="group.label" class="pt-3 pb-1" :class="sidebarOpen ? 'px-3' : 'flex justify-center'">
                    <p v-if="sidebarOpen" class="text-[10px] uppercase tracking-wider font-semibold text-text-muted/70">{{ group.label }}</p>
                    <div v-else class="h-px bg-white/10 w-8"></div>
                </div>
                <Link
                    v-for="item in group.items"
                    :key="item.route"
                    :href="route(item.route)"
                    class="group flex items-center rounded-lg font-medium transition-all duration-200"
                    :class="[
                        sidebarOpen ? 'px-3 py-2.5 text-sm w-full' : 'p-3 justify-center w-12 h-12',
                        isItemActive(item)
                            ? (sidebarOpen ? 'bg-sidebar-active text-white border-l-[3px] border-accent' : 'bg-sidebar-active text-white')
                            : 'text-text-muted hover:bg-sidebar-hover hover:text-white'
                    ]"
                    :title="!sidebarOpen ? item.name : ''"
                >
                    <span class="shrink-0 flex items-center justify-center transition-transform group-hover:scale-110" :class="sidebarOpen ? 'w-5 h-5 mr-3' : 'w-6 h-6'">
                        <svg v-if="item.icon === 'dashboard'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z" /></svg>
                        <svg v-else-if="item.icon === 'contacts'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z" /></svg>
                        <svg v-else-if="item.icon === 'labels'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9.568 3H5.25A2.25 2.25 0 003 5.25v4.318c0 .597.237 1.17.659 1.591l9.581 9.581c.699.699 1.78.872 2.607.33a18.095 18.095 0 005.223-5.223c.542-.827.369-1.908-.33-2.607L11.16 3.66A2.25 2.25 0 009.568 3z" /><path stroke-linecap="round" stroke-linejoin="round" d="M6 6h.008v.008H6V6z" /></svg>
                        <svg v-else-if="item.icon === 'chat'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M20.25 8.511c.884.284 1.5 1.128 1.5 2.097v4.286c0 1.136-.847 2.1-1.98 2.193-.34.027-.68.052-1.02.072v3.091l-3-3c-1.354 0-2.694-.055-4.02-.163a2.115 2.115 0 01-.825-.242m9.345-8.334a2.126 2.126 0 00-.476-.095 48.64 48.64 0 00-8.048 0c-1.131.094-1.976 1.057-1.976 2.192v4.286c0 .837.46 1.58 1.155 1.951m9.345-8.334V6.637c0-1.621-1.152-3.026-2.76-3.235A48.455 48.455 0 0011.25 3c-2.115 0-4.198.137-6.24.402-1.608.209-2.76 1.614-2.76 3.235v6.226c0 1.621 1.152 3.026 2.76 3.235.577.075 1.157.14 1.74.194V21l4.155-4.155" /></svg>
                        <svg v-else-if="item.icon === 'templates'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
        <svg v-else-if="item.icon === 'campaigns'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M6 12L3.269 3.126A59.768 59.768 0 0121.485 12 59.77 59.77 0 013.27 20.876L5.999 12zm0 0h7.5" /></svg>
                        <svg v-else-if="item.icon === 'flows'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 5.25h4.5v4.5h-4.5zM15.75 14.25h4.5v4.5h-4.5zM15.75 3.75h4.5v4.5h-4.5zM8.25 7.5h3a1.5 1.5 0 011.5 1.5v6a1.5 1.5 0 001.5 1.5h1.5M12.75 6h3" /></svg>
                        <svg v-else-if="item.icon === 'bot'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 3v1.5M15.75 3v1.5M12 3v1.5M4.5 8.25H3m18 0h-1.5M4.5 12H3m18 0h-1.5m-16.5 3.75H3m18 0h-1.5M8.25 19.5V21M12 19.5V21m3.75-1.5V21m-9-1.5h10.5a2.25 2.25 0 002.25-2.25V6.75a2.25 2.25 0 00-2.25-2.25H6.75A2.25 2.25 0 004.5 6.75v10.5a2.25 2.25 0 002.25 2.25zm.75-12h9v9h-9v-9z" /></svg>
                        <svg v-else-if="item.icon === 'agents'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09zM18.259 8.715L18 9.75l-.259-1.035a3.375 3.375 0 00-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 002.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 002.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 00-2.456 2.456z" /></svg>
                        <svg v-else-if="item.icon === 'payments'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 14.25l6-6m4.5-3.493V21.75l-3.75-1.5-3.75 1.5-3.75-1.5-3.75 1.5V4.757c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0111.186 0c1.1.128 1.907 1.077 1.907 2.185zM9.75 9h.008v.008H9.75V9zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm4.125 4.5h.008v.008h-.008V13.5zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z" /></svg>
                        <svg v-else-if="item.icon === 'bell'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" /></svg>
                        <svg v-else-if="item.icon === 'staff'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z" /></svg>
                        <svg v-else-if="item.icon === 'teams'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M18 18.72a9.094 9.094 0 003.741-.479 3 3 0 00-4.682-2.72m.94 3.198l.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0112 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 016 18.719m12 0a5.971 5.971 0 00-.941-3.197m0 0A5.995 5.995 0 0012 12.75a5.995 5.995 0 00-5.058 2.772m0 0a3 3 0 00-4.681 2.72 8.986 8.986 0 003.74.477m.94-3.197a5.971 5.971 0 00-.94 3.197M15 6.75a3 3 0 11-6 0 3 3 0 016 0zm6 3a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0zm-13.5 0a2.25 2.25 0 11-4.5 0 2.25 2.25 0 014.5 0z" /></svg>
                        <svg v-else-if="item.icon === 'quickreplies'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z" /></svg>
                        <svg v-else-if="item.icon === 'closingnotes'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                        <svg v-else-if="item.icon === 'metrics'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" /></svg>
                        <svg v-else-if="item.icon === 'manual'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 006 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 016 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 016-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0018 18a8.967 8.967 0 00-6 2.292m0-14.25v14.25" /></svg>
                        <svg v-else-if="item.icon === 'support'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9 5.25h.008v.008H12v-.008z" /></svg>
                        <svg v-else-if="item.icon === 'settings'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 011.37.49l1.296 2.247a1.125 1.125 0 01-.26 1.431l-1.003.827c-.293.24-.438.613-.431.992a6.759 6.759 0 010 .255c-.007.378.138.75.43.99l1.005.828c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 01-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 01-.22.128c-.331.183-.581.495-.644.869l-.213 1.28c-.09.543-.56.941-1.11.941h-2.594c-.55 0-1.02-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 01-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 01-1.369-.49l-1.297-2.247a1.125 1.125 0 01.26-1.431l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 010-.255c.007-.378-.138-.75-.43-.99l-1.004-.828a1.125 1.125 0 01-.26-1.43l1.297-2.247a1.125 1.125 0 011.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.281z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                    </span>
                    <span v-show="sidebarOpen" class="truncate">{{ item.name }}</span>
                </Link>
                </template>

                <!-- ── SaaS Admin + Core Brain (sección unificada) ────────── -->
                <template v-if="isSuperadmin || canBrain">
                    <div class="mt-4 mb-2 px-3" :class="!sidebarOpen && 'flex justify-center px-0'">
                        <div v-if="sidebarOpen" class="flex items-center gap-2">
                            <div class="h-px bg-white/10 flex-1"></div>
                            <span class="text-[9px] uppercase tracking-wider text-amber-300/70 font-semibold whitespace-nowrap">SaaS Admin</span>
                            <div class="h-px bg-white/10 flex-1"></div>
                        </div>
                        <div v-else class="h-px bg-white/10 w-8"></div>
                    </div>

                    <!-- Tenants (solo superadmin) -->
                    <Link
                        v-if="isSuperadmin"
                        :href="route('admin.tenants.index')"
                        class="group flex items-center rounded-lg font-medium transition-all duration-200"
                        :class="[
                            sidebarOpen ? 'px-3 py-2.5 text-sm w-full' : 'p-3 justify-center w-12 h-12',
                            isActive('admin.tenants.index')
                                ? (sidebarOpen ? 'bg-amber-500/20 text-amber-100 border-l-[3px] border-amber-400' : 'bg-amber-500/20 text-amber-100')
                                : 'text-amber-200/70 hover:bg-amber-500/10 hover:text-amber-100'
                        ]"
                        :title="!sidebarOpen ? 'Tenants' : ''"
                    >
                        <span class="shrink-0 flex items-center justify-center transition-transform group-hover:scale-110" :class="sidebarOpen ? 'w-5 h-5 mr-3' : 'w-6 h-6'">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 21h19.5m-18-18v18m10.5-18v18m6-13.5V21M6.75 6.75h.75m-.75 3h.75m-.75 3h.75m3-6h.75m-.75 3h.75m-.75 3h.75M6.75 21v-3.375c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21M3 3h12m-.75 4.5H21m-3.75 3.75h.008v.008h-.008v-.008zm0 3h.008v.008h-.008v-.008zm0 3h.008v.008h-.008v-.008z"/></svg>
                        </span>
                        <span v-show="sidebarOpen" class="truncate">Tenants</span>
                    </Link>

                    <!-- Core Brain items -->
                    <Link
                        v-for="item in brainNavItems"
                        :key="item.route"
                        :href="route(item.route)"
                        class="group relative flex items-center rounded-lg font-medium transition-all duration-200"
                        :class="[
                            sidebarOpen ? 'px-3 py-2.5 text-sm w-full' : 'p-3 justify-center w-12 h-12',
                            isBrainActive(item.activePrefix)
                                ? (sidebarOpen ? 'bg-amber-500/20 text-amber-100 border-l-[3px] border-amber-400' : 'bg-amber-500/20 text-amber-100')
                                : 'text-amber-200/70 hover:bg-amber-500/10 hover:text-amber-100'
                        ]"
                        :title="!sidebarOpen ? item.name : ''"
                    >
                        <span class="shrink-0 flex items-center justify-center transition-transform group-hover:scale-110" :class="sidebarOpen ? 'w-5 h-5 mr-3' : 'w-6 h-6'">
                            <svg v-if="item.icon === 'brain-cockpit'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M7.5 14.25v2.25m3-4.5v4.5m3-6.75v6.75m3-9v9M6 20.25h12A2.25 2.25 0 0020.25 18V6A2.25 2.25 0 0018 3.75H6A2.25 2.25 0 003.75 6v12A2.25 2.25 0 006 20.25z" /></svg>
                            <svg v-else-if="item.icon === 'brain-accounts'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21" /></svg>
                            <svg v-else-if="item.icon === 'brain-tickets'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 6v.75m0 3v.75m0 3v.75m0 3V18m-9-5.25h5.25M7.5 15h3M3.375 5.25c-.621 0-1.125.504-1.125 1.125v3.026a2.999 2.999 0 010 5.198v3.026c0 .621.504 1.125 1.125 1.125h17.25c.621 0 1.125-.504 1.125-1.125v-3.026a2.999 2.999 0 010-5.198V6.375c0-.621-.504-1.125-1.125-1.125H3.375z" /></svg>
                            <svg v-else-if="item.icon === 'brain-finance'" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0115.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 013 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 00-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 01-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 003 15h-.75M15 10.5a3 3 0 11-6 0 3 3 0 016 0zm3 0h.008v.008H18V10.5zm-12 0h.008v.008H6V10.5z" /></svg>
                        </span>
                        <span v-show="sidebarOpen" class="truncate">{{ item.name }}</span>
                        <!-- Cuántos nos están esperando. En rojo y visible también con
                             el sidebar plegado: si hay que abrirlo para enterarse, no
                             sirve de aviso. -->
                        <span v-if="item.badge === 'pendientes' && brainPendientes > 0"
                              class="inline-flex items-center justify-center text-[10px] font-bold bg-red-500 text-white rounded-full"
                              :class="sidebarOpen ? 'ml-auto min-w-[18px] h-[18px] px-1' : 'absolute top-1.5 right-1.5 min-w-[16px] h-[16px] px-0.5'">
                            {{ brainPendientes > 99 ? '99+' : brainPendientes }}
                        </span>
                    </Link>
                </template>
            </nav>

            <!-- WhatsApp API badge -->
            <div class="mb-3 transition-all duration-300" :class="sidebarOpen ? 'p-3 mx-3 rounded-xl bg-sidebar-hover border border-white/5' : 'flex justify-center'">
                <div class="flex items-center" :class="sidebarOpen ? 'space-x-3' : 'flex-col'">
                    <div
                        class="w-8 h-8 rounded-full flex items-center justify-center shrink-0 relative"
                        :class="whatsappConnected ? 'bg-accent/20' : 'bg-red-500/20'"
                        :title="!sidebarOpen ? `WhatsApp API: ${whatsappStatusLabel}` : ''"
                    >
                        <svg class="w-4 h-4" :class="whatsappConnected ? 'text-accent' : 'text-red-400'" viewBox="0 0 24 24" fill="currentColor"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/></svg>
                        <span
                            class="absolute -top-0.5 -right-0.5 w-2.5 h-2.5 rounded-full ring-2 ring-sidebar"
                            :class="whatsappConnected ? 'bg-accent' : 'bg-red-500'"
                        ></span>
                    </div>
                    <div v-show="sidebarOpen" class="truncate">
                        <p class="text-xs text-white font-medium">WhatsApp API</p>
                        <p class="text-[10px]" :class="whatsappConnected ? 'text-accent' : 'text-red-400'">{{ whatsappStatusLabel }}</p>
                    </div>
                </div>
            </div>
        </aside>

        <!-- ── Main content ──────────────────────────────────────────────────── -->
        <div class="flex-1 flex flex-col overflow-hidden">

            <!-- Top bar -->
            <header class="bg-white border-b border-gray-200 h-16 flex items-center justify-between px-3 sm:px-4 md:px-6 shrink-0 relative z-20 gap-2">
                <div class="flex items-center space-x-2 sm:space-x-3 min-w-0 flex-1">
                    <!-- Mobile menu -->
                    <button @click="sidebarOpen = !sidebarOpen" class="md:hidden p-2 rounded-lg text-gray-500 hover:bg-gray-100 transition shrink-0">
                        <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" /></svg>
                    </button>
                    <h2 class="text-base font-semibold text-gray-800 truncate">
                        {{ navItems.find(i => isItemActive(i))?.name
                            || superadminNavItems.find(i => isActive(i.route))?.name
                            || brainNavItems.find(i => isBrainActive(i.activePrefix))?.name
                            || 'Dashboard' }}
                    </h2>
                </div>

                <div class="flex items-center space-x-1 sm:space-x-2 shrink-0">

                    <!-- ── Notificaciones push de este dispositivo ─────────── -->
                    <PushNotificationsMenu />

                    <!-- ── Theme switcher ──────────────────────────────────── -->
                    <div ref="themeMenuRef" class="relative">
                        <button
                            @click="toggleThemeMenu"
                            class="p-2 rounded-lg text-gray-500 hover:bg-gray-100 transition"
                            title="Cambiar tema"
                        >
                            <!-- Sun (light) -->
                            <svg v-if="themeIcon === 'sun'" class="w-5 h-5 text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z" />
                            </svg>
                            <!-- Moon (dark) -->
                            <svg v-else-if="themeIcon === 'moon'" class="w-5 h-5 text-indigo-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.718 9.718 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z" />
                            </svg>
                            <!-- System -->
                            <svg v-else class="w-5 h-5 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0V12a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 12V5.25" />
                            </svg>
                        </button>

                        <!-- Dropdown -->
                        <Transition enter-active-class="transition ease-out duration-150" enter-from-class="opacity-0 scale-95" enter-to-class="opacity-100 scale-100" leave-active-class="transition ease-in duration-100" leave-from-class="opacity-100 scale-100" leave-to-class="opacity-0 scale-95">
                            <div v-if="showThemeMenu" class="absolute right-0 top-11 w-40 bg-white rounded-xl shadow-xl border border-gray-200 py-1.5 z-50 animate-scale-in">
                                <button @click="setTheme('light')" class="flex items-center w-full px-4 py-2 text-sm hover:bg-gray-50 transition" :class="theme === 'light' ? 'text-accent font-medium' : 'text-gray-700'">
                                    <svg class="w-4 h-4 mr-3 text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z" /></svg>
                                    Claro
                                    <svg v-if="theme === 'light'" class="w-4 h-4 ml-auto text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                </button>
                                <button @click="setTheme('dark')" class="flex items-center w-full px-4 py-2 text-sm hover:bg-gray-50 transition" :class="theme === 'dark' ? 'text-accent font-medium' : 'text-gray-700'">
                                    <svg class="w-4 h-4 mr-3 text-indigo-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.718 9.718 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z" /></svg>
                                    Oscuro
                                    <svg v-if="theme === 'dark'" class="w-4 h-4 ml-auto text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                </button>
                                <button @click="setTheme('system')" class="flex items-center w-full px-4 py-2 text-sm hover:bg-gray-50 transition" :class="theme === 'system' ? 'text-accent font-medium' : 'text-gray-700'">
                                    <svg class="w-4 h-4 mr-3 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0V12a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 12V5.25" /></svg>
                                    Sistema
                                    <svg v-if="theme === 'system'" class="w-4 h-4 ml-auto text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                </button>
                            </div>
                        </Transition>
                    </div>


                    <!-- ── User menu ───────────────────────────────────────── -->
                    <div ref="userMenuRef" class="relative">
                        <button
                            @click="toggleUserMenu"
                            class="flex items-center space-x-2 p-1 pr-2 rounded-full hover:bg-gray-100 transition group"
                            title="Mi cuenta"
                        >
                            <span class="w-9 h-9 rounded-full bg-gradient-to-br from-accent to-accent-light flex items-center justify-center text-white text-sm font-bold shadow-sm">
                                {{ userInitial }}
                            </span>
                            <svg class="w-4 h-4 text-gray-400 group-hover:text-gray-600 transition" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                            </svg>
                        </button>

                        <Transition enter-active-class="transition ease-out duration-150" enter-from-class="opacity-0 scale-95" enter-to-class="opacity-100 scale-100" leave-active-class="transition ease-in duration-100" leave-from-class="opacity-100 scale-100" leave-to-class="opacity-0 scale-95">
                            <div v-if="showUserMenu" class="absolute right-0 top-12 w-60 bg-white rounded-xl shadow-xl border border-gray-200 z-50 overflow-hidden animate-scale-in">
                                <div class="px-4 py-3 border-b border-gray-100">
                                    <p class="text-sm font-semibold text-gray-900 truncate">{{ authUser?.name ?? 'Usuario' }}</p>
                                    <p class="text-xs text-gray-500 truncate">{{ authUser?.email ?? '' }}</p>
                                </div>
                                <button
                                    @click="logout"
                                    class="w-full flex items-center px-4 py-2.5 text-sm text-red-600 hover:bg-red-50 transition"
                                >
                                    <svg class="w-4 h-4 mr-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75" />
                                    </svg>
                                    Cerrar sesión
                                </button>
                            </div>
                        </Transition>
                    </div>
                </div>
            </header>

            <!-- Page content -->
            <main class="flex-1 overflow-y-auto bg-gray-50">
                <slot />
            </main>
        </div>

        <!-- ── Floating WhatsApp Support Button (oculto para superadmins del SaaS
             y en el Chat, donde taparía el composer — ver isChatPage) ── -->
        <a
            v-if="!isSuperadmin && !hideSupportFab"
            :href="SUPPORT_WHATSAPP"
            target="_blank"
            rel="noopener noreferrer"
            title="Soporte por WhatsApp"
            class="fixed bottom-6 right-6 z-[90] w-14 h-14 bg-[#25D366] hover:bg-[#1ebe5d] rounded-full flex items-center justify-center shadow-2xl hover:shadow-[0_0_0_6px_rgba(37,211,102,0.25)] transition-all duration-300 group"
        >
            <svg class="w-7 h-7 text-white group-hover:scale-110 transition-transform duration-200" viewBox="0 0 24 24" fill="currentColor">
                <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/>
            </svg>
        </a>

        <!-- ── Toast ─────────────────────────────────────────────────────────── -->
        <Transition enter-active-class="transition ease-out duration-300" enter-from-class="translate-y-4 opacity-0" enter-to-class="translate-y-0 opacity-100" leave-active-class="transition ease-in duration-200" leave-from-class="translate-y-0 opacity-100" leave-to-class="translate-y-4 opacity-0">
            <div v-if="flashMessage" class="fixed bottom-6 right-6 z-[100] max-w-sm px-4 py-3 rounded-xl shadow-2xl text-white text-sm font-medium flex items-center space-x-2" :class="flashType === 'success' ? 'bg-accent' : 'bg-red-500'">
                <svg v-if="flashType === 'success'" class="w-5 h-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                <svg v-else class="w-5 h-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" /></svg>
                <span>{{ flashMessage }}</span>
            </div>
        </Transition>
    </div>
</template>
