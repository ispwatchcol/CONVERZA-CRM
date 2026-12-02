<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import MediaViewerModal from '@/Components/MediaViewerModal.vue';
import LinkedText from '@/Components/LinkedText.vue';
import MessageStatus from '@/Components/MessageStatus.vue';
import { useForm, router, Link, Head, usePage } from '@inertiajs/vue3';
import { ref, onMounted, onUnmounted, nextTick, watch, computed } from 'vue';
import axios from 'axios';

const props = defineProps({
    conversations: { type: Array, default: () => [] },
    search: { type: String, default: '' },
    listLimit: { type: Number, default: 50 },
    hasMoreConversations: { type: Boolean, default: false },
    activeChat: { type: Array, default: () => [] },
    activeConversationId: { type: Number, default: null },
    activePhone: { type: String, default: null },
    activeUsername: { type: String, default: null },
    activeSinTelefono: { type: Boolean, default: false },
    activeName: { type: String, default: null },
    activeWhatsappName: { type: String, default: null },
    activeStatus: { type: String, default: null },
    activeAssignedTo: { type: Object, default: null },
    quickReplies: { type: Array, default: () => [] },
    ispwatchCustomer: { type: Object, default: null },
    ispwatchInvoices: { type: Array, default: () => [] },
    staffMembers: { type: Array, default: () => [] },
    myStaffMemberId: { type: Number, default: null },
    filter: { type: String, default: 'all' },
    filterCounts: { type: Object, default: () => ({}) },
    presence: { type: Object, default: () => ({ viewers: [] }) },
    activeContactId: { type: Number, default: null },
    contactLabels: { type: Array, default: () => [] }, // etiquetas asignadas al contacto activo
    labels: { type: Array, default: () => [] },         // todas las etiquetas (tipo contact) del tenant
    newChatPhone: { type: String, default: null }, // precarga del modal "Nuevo chat" (viene de Contactos)
    newChatName: { type: String, default: null },
    serviceWindowExpiresAt: { type: String, default: null }, // fin de la ventana de 24h; null = cerrada
    templates: { type: Array, default: () => [] },           // plantillas aprobadas del tenant
    aiReceipts: { type: Boolean, default: false },           // la empresa lee comprobantes con IA
});

// ── Comprobantes de pago (IA) ────────────────────────────────────────────────
// «Leer comprobante» en una imagen o PDF del cliente: la IA la lee en segundo
// plano y el resultado llega como nota interna en este mismo chat (y a «Pagos
// reportados»). Desde aquí nunca se registra un pago solo.
const RECEIPT_STATUS = {
    reading: 'leyendo…',
    pending_review: 'por revisar',
    registering: 'registrando…',
    registered: 'registrado ✓',
    rejected: 'descartado',
    duplicate: 'repetido',
    not_receipt: 'no es comprobante',
};
const readingReceipt = ref({});
const receiptNotice = ref(null);

function canReadReceipt(msg) {
    return props.aiReceipts && canWrite.value && !isOutgoing(msg) && msg.media_url
        && (msg.type === 'image' || (msg.type === 'document' && msg.media_mime === 'application/pdf'));
}

async function readReceipt(msg) {
    if (readingReceipt.value[msg.id]) return;
    readingReceipt.value[msg.id] = true;
    receiptNotice.value = null;

    try {
        const { data } = await axios.post(route('chat.messages.receipt', msg.id));
        receiptNotice.value = { ok: true, text: data.message };
        router.reload({ only: ['activeChat'], preserveScroll: true });
    } catch (e) {
        receiptNotice.value = { ok: false, text: e.response?.data?.message ?? 'No se pudo leer el comprobante.' };
    } finally {
        readingReceipt.value[msg.id] = false;
        setTimeout(() => { receiptNotice.value = null; }, 6000);
    }
}

// ── Ventana de servicio de 24 h ──────────────────────────────────────────────
// WhatsApp solo acepta texto libre dentro de las 24 h siguientes al último
// mensaje DEL CLIENTE. Fuera de ella Meta acepta el envío (200 + wamid) y lo
// rechaza DESPUÉS por webhook: el agente creía haber respondido y el cliente
// nunca recibía nada. Avisamos antes de escribir y ofrecemos la única salida
// real, que es mandar una plantilla.
//
// No bloqueamos el envío: la ventana se infiere de los mensajes que tenemos
// guardados, y Meta es la autoridad. Si por un fallo de webhook nos faltara un
// entrante, bloquear dejaría al agente sin poder responder algo que sí era
// válido.
//
// Lo que sí cambió (CON-75): "avisar + hacer visible el fallo" NO alcanzó. En 30
// días se perdieron 783 mensajes de asesores hacia 564 clientes distintos, 518 de
// una sola persona. Con ese volumen no es descuido: el aviso es un cartel al lado
// del campo de texto, y quien está escribiendo no lo mira. Así que ahora se
// interpone una confirmación —que hay que leer para pasar— en vez de bloquear.
// Se pregunta UNA vez por conversación: la fricción tiene que enseñar, no estorbar.
const clockNow = ref(Date.now());
let windowClockInterval = null;

const windowMsLeft = computed(() => {
    if (!props.serviceWindowExpiresAt) return 0;
    return new Date(props.serviceWindowExpiresAt).getTime() - clockNow.value;
});
const windowOpen = computed(() => windowMsLeft.value > 0);
// Aviso preventivo: mejor reaccionar antes de que se cierre, no después.
const windowClosingSoon = computed(() => windowOpen.value && windowMsLeft.value < 2 * 60 * 60 * 1000);

const windowLeftLabel = computed(() => {
    const ms = windowMsLeft.value;
    if (ms <= 0) return '';
    const h = Math.floor(ms / 3600000);
    const m = Math.floor((ms % 3600000) / 60000);
    return h > 0 ? `${h} h ${m} min` : `${m} min`;
});

onMounted(() => { windowClockInterval = setInterval(() => { clockNow.value = Date.now(); }, 30000); });
onUnmounted(() => { if (windowClockInterval) clearInterval(windowClockInterval); });

// ── Envío de plantilla ───────────────────────────────────────────────────────
const showTemplatePicker = ref(false);
const templateSearch = ref('');
const selectedTemplateId = ref(null);
const templateForm = useForm({ phone: '', template_id: null, conversation_id: null });

const filteredTemplates = computed(() => {
    const q = templateSearch.value.trim().toLowerCase();
    if (!q) return props.templates;
    return props.templates.filter(t =>
        (t.name || '').toLowerCase().includes(q) || (t.body || '').toLowerCase().includes(q)
    );
});

const selectedTemplate = computed(
    () => props.templates.find(t => t.id === selectedTemplateId.value) || null
);

function openTemplatePicker() {
    templateSearch.value = '';
    selectedTemplateId.value = null;
    showTemplatePicker.value = true;
}

// Cualquier error del envío de plantilla, no solo el de la clave `template`:
// una falla de validación de `phone` o `conversation_id` quedaba invisible y el
// botón simplemente "no hacía nada".
const templateError = computed(() => Object.values(templateForm.errors)[0] || null);

function sendTemplate() {
    if (!selectedTemplateId.value) return;
    // Puede ser null: si el cliente ocultó su número, el hilo (conversation_id)
    // es lo que identifica al destinatario. El backend resuelve el contacto desde
    // la conversación y le escribe por su BSUID.
    templateForm.phone = props.activePhone;
    templateForm.template_id = selectedTemplateId.value;
    templateForm.conversation_id = props.activeConversationId;
    templateForm.post(route('chat.send-template'), {
        preserveScroll: true,
        onSuccess: () => {
            showTemplatePicker.value = false;
            selectedTemplateId.value = null;
        },
    });
}

// Nombres de otros agentes viendo este chat ahora (detección de colisión).
const viewerNames = computed(() => (props.presence?.viewers ?? []).map(v => v.name).join(', '));

// ── Permisos según rol (viewer < agent < admin) ──────────────────────────────
// El backend ya bloquea estas acciones; aquí solo ocultamos la UI para no
// mostrar botones que devolverían 403.
const page = usePage();
const myRole   = computed(() => page.props.auth?.user?.role ?? 'agent');
const canWrite = computed(() => myRole.value !== 'viewer'); // agent o admin
const isAdmin  = computed(() => myRole.value === 'admin');
const isAgent  = computed(() => myRole.value === 'agent');

// Puede cerrar: admin siempre; agent solo si es el asesor asignado a esta conv.
const canClose = computed(() => {
    if (!canWrite.value || props.activeStatus === 'closed') return false;
    if (isAdmin.value) return true;
    return props.activeAssignedTo?.id === props.myStaffMemberId;
});

// ── Etiquetas del contacto (asignar/quitar desde la ficha) ───────────────────
// assignedLabelIds es el estado local (optimista): se actualiza al instante al
// hacer clic y se persiste en el backend; al recargar contactLabels se reconcilia.
const assignedLabelIds = ref((props.contactLabels || []).map(l => l.id));
const showLabelPicker = ref(false);

watch(() => props.contactLabels, (v) => { assignedLabelIds.value = (v || []).map(l => l.id); });
watch(() => props.activeConversationId, () => { showLabelPicker.value = false; showLabelsPopover.value = false; });

const assignedLabels  = computed(() => props.labels.filter(l => assignedLabelIds.value.includes(l.id)));
const availableLabels = computed(() => props.labels.filter(l => !assignedLabelIds.value.includes(l.id)));

function persistLabels() {
    if (!props.activeContactId) return;
    router.post(route('chat.contacts.labels', props.activeContactId),
        { label_ids: assignedLabelIds.value },
        { preserveScroll: true, preserveState: true, only: ['contactLabels'] },
    );
}
function addLabel(label) {
    if (!props.activeContactId || assignedLabelIds.value.includes(label.id)) return;
    assignedLabelIds.value = [...assignedLabelIds.value, label.id];
    showLabelPicker.value = false;
    persistLabels();
}
function removeLabel(label) {
    if (!assignedLabelIds.value.includes(label.id)) return;
    assignedLabelIds.value = assignedLabelIds.value.filter(id => id !== label.id);
    persistLabels();
}

const showNewChatModal = ref(false);
const showQuickReplies = ref(false);
const messagesContainer = ref(null);
const search = ref(props.search || '');
const mobileShowChat = ref(false);

// `out_of_window_ack` viaja al servidor: desde CON-77 el envío fuera de ventana
// lo corta el BACKEND, y esta marca es lo que dice "el asesor ya lo confirmó".
// Sin ella el servidor no llama a Meta, que es justo lo que evita gastar quality
// rating por los caminos que no pasan por este modal.
const form = useForm({ phone: '', message: '', conversation_id: null, out_of_window_ack: false });
// Sin `out_of_window_ack` a propósito: desde "Nuevo chat" no hay confirmación que
// ofrecer, porque a alguien que nunca nos escribió WhatsApp no le entrega texto
// libre nunca. La salida es la plantilla, y el error del servidor lo dice.
const newChatForm = useForm({ phone: '', message: '' });
const mediaForm = useForm({ phone: '', file: null, caption: '', conversation_id: null, out_of_window_ack: false });

const fileInputRef = ref(null);
const selectedFile = ref(null);
const filePreviewUrl = ref(null);

onMounted(() => {
    if (props.activePhone) {
        form.phone = props.activePhone;
        form.conversation_id = props.activeConversationId;
        scrollToBottom();
    }
    // Cuando el servidor auto-selecciona la primera conversación (carga inicial sin
    // ?conversation= en la URL), la URL queda sin el param. El polling hace GET a
    // esa URL y el backend vuelve a elegir first() — que puede cambiar si llega un
    // mensaje nuevo. Resultado: activeChat se actualiza a otra conversación mientras
    // activeName/activeConversationId siguen en la anterior (no están en el only list).
    // Solución: fijar silenciosamente la URL para que todos los polls incluyan el param.
    if (props.activeConversationId) {
        const url = new URL(window.location.href);
        if (!url.searchParams.has('conversation')) {
            url.searchParams.set('conversation', String(props.activeConversationId));
            window.history.replaceState(history.state, '', url.toString());
        }
        // Si la página carga (o se refresca) con una conversación ya abierta por
        // la URL, el backend recién la marca leída DESPUÉS de armar esta misma
        // respuesta — se autocorrige en el próximo poll (~5s), pero mientras
        // tanto la damos por leída al instante, igual que al hacer clic.
        optimisticRead.value[props.activeConversationId] = true;
    }
    // Inicializar el rastreo del scroll inteligente con el estado actual,
    // así el primer polling no arrastra al usuario hacia abajo.
    trackedConvForScroll = props.activeConversationId;
    lastChatSignature = chatSignature(props.activeChat);

    // Viene desde Contactos y el contacto no tiene conversación previa: abrir
    // "Nuevo chat" precargado en vez de dejar la pantalla vacía. Se limpia la
    // URL para que un refresh o el polling no reabran el modal.
    if (props.newChatPhone) {
        newChatForm.phone = props.newChatPhone;
        showNewChatModal.value = true;
        const url = new URL(window.location.href);
        url.searchParams.delete('new_phone');
        url.searchParams.delete('new_name');
        window.history.replaceState(history.state, '', url.toString());
    }
});

watch(() => props.activeConversationId, (val) => {
    form.conversation_id = val;
    form.phone = props.activePhone || '';
    clearSelectedFile();
    if (recording.value) cancelRecording();
    noteMode.value = false;
    // El scroll al cambiar de conversación lo maneja el watch de activeChat
    // (detecta convChanged), para no competir con el scroll inteligente.
});

// Auto-scroll inteligente: solo bajamos al final cuando el usuario ya estaba
// abajo, cuando cambia de conversación, o cuando llega un mensaje nuevo estando
// cerca del final. Así el polling de cada 5s no lo arrastra hacia abajo mientras
// lee mensajes antiguos.
let lastChatSignature = null;
let trackedConvForScroll = null;

function chatSignature(chat) {
    return chat.length ? `${chat.length}:${chat[chat.length - 1]?.id}` : '0';
}

function isNearBottom(threshold = 140) {
    const el = messagesContainer.value;
    if (!el) return true;
    return el.scrollHeight - el.scrollTop - el.clientHeight < threshold;
}

watch(() => props.activeChat, (newChat) => {
    const convChanged = props.activeConversationId !== trackedConvForScroll;
    const sig = chatSignature(newChat);
    const appended = sig !== lastChatSignature;
    const wasNearBottom = isNearBottom();
    trackedConvForScroll = props.activeConversationId;
    lastChatSignature = sig;
    if (convChanged || (appended && wasNearBottom)) {
        scrollToBottom();
    }
// Sin `deep`: Inertia reemplaza el array entero en cada respuesta, así que el
// watch superficial ya dispara. Recorrer mensaje por mensaje cada 5 s solo
// gastaba tiempo del hilo principal —el mismo que necesita atender los clics—.
});

function scrollToBottom() {
    nextTick(() => {
        if (messagesContainer.value) {
            messagesContainer.value.scrollTop = messagesContainer.value.scrollHeight;
        }
    });
}

// ── Indicador flotante de fecha (estilo WhatsApp) ────────────────────────────
// Al hacer scroll mostramos la fecha del bloque de mensajes que está en la
// parte superior visible, y la ocultamos con fade tras un momento sin scroll.
// Para encontrar el bloque visible solo recorremos los separadores de día (uno
// por día con actividad) en vez de los mensajes — en un chat largo eso puede
// ser cientos de nodos en lugar de miles, así que el costo en scroll no crece
// con el volumen de mensajes.
const floatingDateLabel = ref('');
const showFloatingDate = ref(false);
let floatingDateHideTimer = null;
let floatingDateRAF = null;

function updateFloatingDate() {
    const container = messagesContainer.value;
    if (!container) return;
    const separators = container.querySelectorAll('[data-date-sep]');
    if (!separators.length) return;
    const containerTop = container.getBoundingClientRect().top;
    let current = separators[0];
    for (const sep of separators) {
        if (sep.getBoundingClientRect().top - containerTop <= 8) {
            current = sep;
        } else {
            break;
        }
    }
    floatingDateLabel.value = current.dataset.dateSep;
}

function onMessagesScroll() {
    if (floatingDateRAF) return; // ya hay una lectura de layout agendada para este frame
    floatingDateRAF = requestAnimationFrame(() => {
        floatingDateRAF = null;
        updateFloatingDate();
    });
    showFloatingDate.value = true;
    clearTimeout(floatingDateHideTimer);
    floatingDateHideTimer = setTimeout(() => { showFloatingDate.value = false; }, 1200);
}

onUnmounted(() => {
    if (floatingDateRAF) cancelAnimationFrame(floatingDateRAF);
    clearTimeout(floatingDateHideTimer);
});

// ── Nota interna vs. mensaje al cliente ──────────────────────────────────────
// Cuando noteMode está activo, el composer escribe una nota interna (solo el
// equipo la ve) en vez de enviar un WhatsApp al cliente.
const noteMode = ref(false);
const noteSending = ref(false);

// ¿Hay un envío en curso? Mientras lo haya, pausamos el polling para que un
// router.reload no cancele el request en vuelo (causa de imágenes que "se
// quedaban" sin enviarse).
const sending = computed(() => form.processing || mediaForm.processing || noteSending.value);

// ── Confirmación de envío fuera de la ventana de 24 h (CON-75) ───────────────
// Reconocimiento por conversación: una vez que el asesor confirmó que sabe que
// este chat está fuera de ventana, no se le vuelve a preguntar en ESE hilo. Si
// el cliente responde, la ventana se reabre y el reconocimiento se descarta
// solo, porque deja de haber nada que confirmar.
const outOfWindowAck = ref({});
const showOutOfWindowModal = ref(false);
// Qué envío quedó esperando la confirmación: 'text' | 'media', o el cuerpo de la
// respuesta rápida que se iba a mandar.
const pendingSend = ref(null);

// Las notas internas nunca se preguntan: no salen hacia WhatsApp.
function needsWindowConfirm() {
    return !windowOpen.value
        && !noteMode.value
        && !outOfWindowAck.value[props.activeConversationId];
}

function askOutOfWindow(accion) {
    pendingSend.value = accion;
    showOutOfWindowModal.value = true;
}

// "Enviar de todas formas": se deja porque la ventana es inferida de NUESTROS
// registros y Meta es la autoridad — si nos faltara un entrante, esta es la
// única salida para responder algo que sí era válido.
function confirmOutOfWindowSend() {
    outOfWindowAck.value = { ...outOfWindowAck.value, [props.activeConversationId]: true };
    showOutOfWindowModal.value = false;
    const accion = pendingSend.value;
    pendingSend.value = null;
    if (accion === 'text') enviarTexto();
    else if (accion === 'media') enviarMedia();
    else if (accion && accion.body) enviarTexto(accion.body);
}

// El camino correcto, y por eso es la acción primaria del modal.
function templateFromOutOfWindow() {
    showOutOfWindowModal.value = false;
    pendingSend.value = null;
    openTemplatePicker();
}

// Envío real de texto, ya sin más preguntas. `cuerpo` viene de una respuesta
// rápida; si no, se manda lo que hay escrito en el composer.
function enviarTexto(cuerpo = null) {
    if (cuerpo !== null) form.message = cuerpo;
    form.out_of_window_ack = !!outOfWindowAck.value[props.activeConversationId];
    form.post(route('chat.send'), {
        onSuccess: () => { form.reset('message'); scrollToBottom(); },
        preserveScroll: true,
    });
}

const submit = () => {
    if (!form.message.trim()) return;

    if (noteMode.value) {
        noteSending.value = true;
        router.post(route('chat.notes.store', props.activeConversationId), { note: form.message }, {
            preserveScroll: true,
            onSuccess: () => { form.reset('message'); scrollToBottom(); },
            onFinish: () => { noteSending.value = false; },
        });
        return;
    }

    if (needsWindowConfirm()) {
        askOutOfWindow('text');
        return;
    }

    enviarTexto();
};

const startNewChat = () => {
    if (!newChatForm.phone || !newChatForm.message) return;
    newChatForm.post(route('chat.send'), {
        onSuccess: () => { newChatForm.reset(); showNewChatModal.value = false; },
    });
};

// Al elegir una respuesta rápida se envía directamente (un solo clic), sin
// pasar por nota interna: siempre va al cliente.
function useQuickReply(qr) {
    showQuickReplies.value = false;
    closeComposerMenu();
    if (!qr.body?.trim() || form.processing) return;

    // Las respuestas rápidas son de un solo clic: sin esto eran la vía más fácil
    // de mandar algo fuera de ventana sin enterarse.
    if (needsWindowConfirm()) {
        askOutOfWindow({ body: qr.body });
        return;
    }

    enviarTexto(qr.body);
}

// ── Composer compacto ────────────────────────────────────────────────────────
// En pantallas angostas (móvil, o desktop con el panel del cliente abierto) los
// 6 botones de acciones aplastaban el campo de texto y dejaban el botón de
// enviar casi fuera de la barra. Ahí las acciones se colapsan en un menú "+".
// Medimos el ANCHO REAL del composer, no el de la ventana: en desktop el chat
// puede quedar tan angosto como en un móvil cuando la lista y la ficha del
// cliente están abiertas.
const composerRef = ref(null);
// Arrancamos con el ancho de la ventana (cota superior del composer) para que en
// móvil ya se pinte compacto antes de la primera medición y no haya parpadeo.
const composerWidth = ref(typeof window !== 'undefined' ? window.innerWidth : 9999);
const compactComposer = computed(() => composerWidth.value < 520);

const showComposerMenu = ref(false);
const composerMenuView = ref('root'); // 'root' | 'quick'

let composerResizeObserver = null;
onMounted(() => {
    if (typeof ResizeObserver === 'undefined') return;
    composerResizeObserver = new ResizeObserver((entries) => {
        composerWidth.value = entries[0].contentRect.width;
    });
    // El composer se monta/desmonta con la conversación activa, así que hay que
    // (re)observarlo cada vez que aparece.
    watch(composerRef, (el, prev) => {
        if (prev) composerResizeObserver.unobserve(prev);
        if (el) composerResizeObserver.observe(el);
    }, { immediate: true });
});
onUnmounted(() => composerResizeObserver?.disconnect());

// Al pasar a modo ancho el menú deja de existir: cerrarlo evita que quede
// abierto e invisible bloqueando clics con su backdrop.
watch(compactComposer, (compact) => { if (!compact) closeComposerMenu(); });

function closeComposerMenu() {
    showComposerMenu.value = false;
    composerMenuView.value = 'root';
}

function toggleComposerMenu() {
    if (showComposerMenu.value) return closeComposerMenu();
    composerMenuView.value = 'root';
    showComposerMenu.value = true;
}

// Ejecutar una acción del menú y cerrarlo (el input de archivo se abre después
// de cerrar para que el menú no quede encima del diálogo del sistema).
function runFromComposerMenu(fn) {
    closeComposerMenu();
    fn();
}

// ── Adjuntar medios (imagen / audio / video / documento) ─────────────────────
// Debe coincidir con la regla `mimes:` de ChatController@sendMedia.
const DOC_ACCEPT = '.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,application/pdf';
const MAX_FILE_MB = 16;

function openFileInput(accept) {
    if (fileInputRef.value) {
        fileInputRef.value.accept = accept;
        fileInputRef.value.click();
    }
}

function setSelectedFile(file) {
    if (!file) return;
    if (filePreviewUrl.value) URL.revokeObjectURL(filePreviewUrl.value);
    selectedFile.value = file;
    filePreviewUrl.value = file.type.startsWith('image/') ? URL.createObjectURL(file) : null;
    mediaForm.clearErrors();
    mediaForm.phone = props.activePhone || '';
    mediaForm.conversation_id = props.activeConversationId;
    // Avisar acá evita subir 40 MB para que el servidor los rechace al final.
    if (fileTooBig.value) {
        mediaForm.setError('file', `El archivo pesa ${(file.size / 1048576).toFixed(1)} MB y el límite es ${MAX_FILE_MB} MB.`);
    }
}

const fileTooBig = computed(() => !!selectedFile.value && selectedFile.value.size > MAX_FILE_MB * 1024 * 1024);

function onFileSelected(event) {
    setSelectedFile(event.target.files[0]);
    // Reset the input so the same file can be re-selected after clearing
    event.target.value = '';
}

// Pegar un archivo desde el portapapeles (Ctrl+V dentro del cuadro de mensaje).
// Acepta cualquier `kind === 'file'`, no solo imágenes: copiar un PDF desde el
// explorador de archivos y pegarlo acá lo adjunta igual que en WhatsApp Web.
function onPaste(event) {
    const items = event.clipboardData?.items;
    if (!items) return;
    for (const item of items) {
        if (item.kind !== 'file') continue;
        const blob = item.getAsFile();
        if (!blob) continue;
        event.preventDefault();
        // Una captura de pantalla llega como blob sin nombre ("image.png" genérico);
        // un archivo copiado del explorador sí trae su nombre real, que hay que
        // conservar porque es el que ve el destinatario en su WhatsApp.
        const name = blob.name && blob.name !== 'image.png'
            ? blob.name
            : `pegado-${Date.now()}.${(item.type.split('/')[1] || 'png').replace('jpeg', 'jpg')}`;
        setSelectedFile(new File([blob], name, { type: blob.type || item.type }));
        break;
    }
}

// Arrastrar y soltar sobre el panel de conversación.
const isDraggingFile = ref(false);
let dragDepth = 0;

function onDragEnter(event) {
    if (!event.dataTransfer?.types?.includes('Files')) return;
    dragDepth++;
    isDraggingFile.value = true;
}
function onDragOver(event) {
    if (!event.dataTransfer?.types?.includes('Files')) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'copy';
}
// dragleave dispara también al pasar entre hijos del contenedor; el contador
// evita que el overlay parpadee mientras se arrastra por encima.
function onDragLeave() {
    dragDepth = Math.max(0, dragDepth - 1);
    if (dragDepth === 0) isDraggingFile.value = false;
}
function onDrop(event) {
    dragDepth = 0;
    isDraggingFile.value = false;
    const file = event.dataTransfer?.files?.[0];
    if (file) setSelectedFile(file);
}

// Etiqueta e ícono del archivo adjunto en la tarjeta de previsualización.
function fileKind(file) {
    const t = file?.type || '';
    if (t.startsWith('image/')) return 'image';
    if (t.startsWith('audio/')) return 'audio';
    if (t.startsWith('video/')) return 'video';
    return 'document';
}
function fileKindLabel(file) {
    return { image: 'Imagen', audio: 'Audio', video: 'Video', document: 'Documento' }[fileKind(file)];
}

// ── Grabación de audio con el micrófono ───────────────────────────────────────
// Graba con MediaRecorder (webm/opus en Chrome/Edge). El backend lo transcodifica
// a OGG/opus con ffmpeg antes de enviarlo a WhatsApp.
const recording = ref(false);
const recordingTime = ref(0);
const recordError = ref(null);
let mediaRecorder = null;
let recordedChunks = [];
let recordTimer = null;
let recordStream = null;
// Medidor de nivel de micrófono + detección de notas mudas. Si el mic entrega
// señal ~cero (mute, dispositivo equivocado, otra app lo tiene tomado), la nota
// saldría sin voz; lo detectamos antes de enviar en vez de mandar silencio.
const micLevel = ref(0);      // nivel en vivo (0-100) para la barra del medidor
let audioCtx = null;
let analyser = null;
let meterRaf = null;
let meterRan = false;         // ¿el medidor llegó a leer? si AudioContext falla, NO bloqueamos
let recordPeak = 0;           // amplitud máxima observada (0-128); ~0 ⇒ grabación muda
const SILENCE_PEAK = 4;       // por debajo de este pico se considera silencio (mic mudo)

function startMeter(stream) {
    micLevel.value = 0;
    recordPeak = 0;
    meterRan = false;
    try {
        audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const src = audioCtx.createMediaStreamSource(stream);
        analyser = audioCtx.createAnalyser();
        analyser.fftSize = 1024;
        src.connect(analyser);
        const buf = new Uint8Array(analyser.fftSize);
        const tick = () => {
            if (!analyser) return;
            meterRan = true;
            analyser.getByteTimeDomainData(buf);
            let peak = 0;
            for (let i = 0; i < buf.length; i++) {
                const dev = Math.abs(buf[i] - 128);
                if (dev > peak) peak = dev;
            }
            if (peak > recordPeak) recordPeak = peak;
            micLevel.value = Math.min(100, Math.round((peak / 128) * 250)); // ganancia visual ×2.5
            meterRaf = requestAnimationFrame(tick);
        };
        tick();
    } catch (e) {
        // Sin AudioContext seguimos grabando, pero sin medidor ni guard de silencio.
        audioCtx = null;
        analyser = null;
    }
}

function stopMeter() {
    if (meterRaf) { cancelAnimationFrame(meterRaf); meterRaf = null; }
    analyser = null;
    if (audioCtx) { try { audioCtx.close(); } catch (e) {} audioCtx = null; }
    micLevel.value = 0;
}

function pickRecordMime() {
    if (typeof MediaRecorder === 'undefined') return '';
    const candidates = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'];
    for (const c of candidates) {
        try { if (MediaRecorder.isTypeSupported(c)) return c; } catch (e) {}
    }
    return '';
}

async function startRecording() {
    recordError.value = null;
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
        recordError.value = 'Tu navegador no permite grabar audio.';
        return;
    }
    try {
        recordStream = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch (e) {
        recordError.value = 'No se pudo acceder al micrófono. Revisa los permisos.';
        return;
    }
    startMeter(recordStream); // medidor en vivo + captura del pico para detectar silencio
    const mime = pickRecordMime();
    recordedChunks = [];
    try {
        mediaRecorder = mime ? new MediaRecorder(recordStream, { mimeType: mime }) : new MediaRecorder(recordStream);
    } catch (e) {
        mediaRecorder = new MediaRecorder(recordStream);
    }
    mediaRecorder.ondataavailable = (e) => { if (e.data && e.data.size > 0) recordedChunks.push(e.data); };
    mediaRecorder.onstop = () => finalizeRecording();
    // timeslice de 1s: vuelca datos cada segundo en vez de un único blob al
    // detener. Sin esto el .webm de MediaRecorder queda sin duración/cues válidos
    // y ffmpeg lo transcodifica truncado o vacío → la nota llegaba SIN voz.
    mediaRecorder.start(1000);
    recording.value = true;
    recordingTime.value = 0;
    recordTimer = setInterval(() => { recordingTime.value += 1; }, 1000);
}

function stopTracks() {
    stopMeter();
    if (recordStream) { recordStream.getTracks().forEach(t => t.stop()); recordStream = null; }
    if (recordTimer) { clearInterval(recordTimer); recordTimer = null; }
}

function stopRecording() {
    if (mediaRecorder && mediaRecorder.state !== 'inactive') {
        mediaRecorder.stop(); // dispara onstop → finalizeRecording
    }
    recording.value = false;
    if (recordTimer) { clearInterval(recordTimer); recordTimer = null; }
}

function cancelRecording() {
    recordedChunks = [];
    if (mediaRecorder && mediaRecorder.state !== 'inactive') {
        mediaRecorder.onstop = null;
        try { mediaRecorder.stop(); } catch (e) {}
    }
    mediaRecorder = null;
    recording.value = false;
    stopTracks();
}

function finalizeRecording() {
    const type = (mediaRecorder?.mimeType || recordedChunks[0]?.type || 'audio/webm').split(';')[0];
    const blob = new Blob(recordedChunks, { type });
    // Pico capturado por el medidor ANTES de cerrar el AudioContext. Si el medidor
    // corrió y nunca pasó el umbral, el mic entregó silencio → la nota saldría muda.
    const wasSilent = meterRan && recordPeak < SILENCE_PEAK;
    stopTracks();
    mediaRecorder = null;
    recordedChunks = [];
    if (!blob.size) return;
    // Salvaguarda: no adjuntamos una nota muda; avisamos para revisar el micrófono
    // en vez de enviar silencio sin que nadie se dé cuenta.
    if (wasSilent) {
        recordError.value = 'La grabación salió sin sonido. Revisá que esté seleccionado el micrófono correcto, que no esté en mute y que ninguna otra app lo esté usando.';
        return;
    }
    const ext = type.includes('ogg') ? 'ogg' : type.includes('mp4') ? 'm4a' : 'webm';
    const file = new File([blob], `nota-voz-${Date.now()}.${ext}`, { type });
    setSelectedFile(file);
}

function fmtRecordTime(sec) {
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${m}:${s.toString().padStart(2, '0')}`;
}

onUnmounted(() => { stopTracks(); });

function clearSelectedFile() {
    if (filePreviewUrl.value) URL.revokeObjectURL(filePreviewUrl.value);
    selectedFile.value = null;
    filePreviewUrl.value = null;
    mediaForm.reset();
}

function submitMedia() {
    if (!selectedFile.value || fileTooBig.value) return;

    if (needsWindowConfirm()) {
        askOutOfWindow('media');
        return;
    }

    enviarMedia();
}

function enviarMedia() {
    mediaForm.file = selectedFile.value;
    mediaForm.phone = props.activePhone || '';
    mediaForm.conversation_id = props.activeConversationId;
    mediaForm.out_of_window_ack = !!outOfWindowAck.value[props.activeConversationId];
    mediaForm.post(route('chat.send-media'), {
        forceFormData: true,
        onSuccess: () => { clearSelectedFile(); scrollToBottom(); },
        preserveScroll: true,
    });
}

function isAudioFile(file) {
    return file?.type?.startsWith('audio/');
}

// Normaliza el MIME para el atributo type del <source>.
// WhatsApp envía p.ej. "audio/ogg; codecs=opus" que algunos navegadores
// no reconocen correctamente en el atributo type.
function normalizeAudioMime(mime) {
    if (!mime) return 'audio/ogg';
    // Quitar parámetros (codecs=opus, etc.)
    const base = mime.split(';')[0].trim();
    return base || 'audio/ogg';
}
// ─────────────────────────────────────────────────────────────────────────────

function formatDate(dateString) {
    if (!dateString) return '';
    const date = new Date(dateString);
    const now = new Date();
    const isToday = date.toDateString() === now.toDateString();
    return new Intl.DateTimeFormat('es-ES', {
        hour: '2-digit', minute: '2-digit',
        day: isToday ? undefined : 'numeric',
        month: isToday ? undefined : 'short',
    }).format(date);
}

function formatTime(dateString) {
    if (!dateString) return '';
    return new Date(dateString).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

// ── Separadores de fecha (estilo WhatsApp) ───────────────────────────────────
// Cada mensaje trae created_at en ISO 8601 con offset; al construir un Date()
// con eso, getFullYear/Month/Date ya reflejan la timezone local del navegador
// del agente, igual que formatTime/formatDate arriba — así el separador y la
// hora de cada burbuja siempre caen en el mismo "día" percibido por el usuario.
function dayKey(dateString) {
    const d = new Date(dateString);
    return `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`;
}

function formatDateSeparator(dateString) {
    if (!dateString) return '';
    const date = new Date(dateString);
    const startOfDay = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
    const diffDays = Math.round((startOfDay(new Date()) - startOfDay(date)) / 86400000);
    if (diffDays === 0) return 'Hoy';
    if (diffDays === 1) return 'Ayer';
    return new Intl.DateTimeFormat('es-ES', { day: '2-digit', month: '2-digit', year: 'numeric' }).format(date);
}

// true cuando msg es el primero de su día dentro de activeChat (mensajes vienen
// ordenados ascendente por created_at desde el backend). O(1) por mensaje.
function isFirstOfDay(msg, index) {
    if (!msg?.created_at) return false;
    if (index === 0) return true;
    const prev = props.activeChat[index - 1];
    if (!prev?.created_at) return true;
    return dayKey(prev.created_at) !== dayKey(msg.created_at);
}

function formatPhone(phone) {
    if (!phone) return '';
    if (phone.startsWith('57') && phone.length === 12) return phone.substring(2);
    return phone;
}

// ── Abrir una conversación ───────────────────────────────────────────────────
// Antes esto era un <Link> pelado, y cambiar de chat pedía al servidor la página
// ENTERA: plantillas con su análisis de variables, respuestas rápidas, etiquetas
// y staff. Nada de eso cambia al pasar de un chat a otro. Con la lista grande eso
// tardaba, y como el <Link> no daba ninguna señal —la fila ni se marcaba— el
// asesor volvía a hacer clic; cada clic nuevo ABORTA el anterior (Inertia deja
// una sola navegación en vuelo), así que insistir era justo lo que impedía que
// cargara. De ahí los "20 clics". CON-73.
//
// Ahora: solo se piden las props del hilo, la fila se marca al instante y un
// segundo clic sobre el mismo chat se ignora en vez de reiniciar la petición.
//
// `filterCounts` SÍ va en la lista aunque no sea del hilo: abrir un chat lo marca
// leído, y hasta ahora esos contadores se refrescaban justamente porque cambiar
// de chat era una visita completa. Dejarlos fuera los habría congelado hasta el
// próximo F5 —el poll tampoco los pide—. Son dos consultas agregadas, baratas.
const CHAT_SWITCH_PROPS = [
    'conversations', 'activeChat', 'activeConversationId', 'activePhone', 'activeUsername',
    'activeSinTelefono', 'activeName', 'activeWhatsappName', 'activeStatus', 'activeAssignedTo',
    'activeContactId', 'serviceWindowExpiresAt', 'contactLabels', 'ispwatchCustomer',
    'ispwatchInvoices', 'presence', 'filterCounts', 'search', 'listLimit', 'hasMoreConversations',
];

// Espeja ChatController::CONVERSATIONS_PER_PAGE: es el tamaño que el backend
// asume cuando la URL no trae `list_limit`, así que solo se manda si creció.
const DEFAULT_LIST_LIMIT = 50;

const pendingConversationId = ref(null);

// Lo que la UI resalta: el chat pedido si hay uno en camino, el cargado si no.
// Sin esto el resaltado llegaba con la respuesta y el clic parecía perdido.
const selectedConversationId = computed(
    () => pendingConversationId.value ?? props.activeConversationId
);

// Los parámetros que definen la vista actual de la lista. Viajan en la URL para
// que el poll (que recarga window.location.href) no revierta el filtro, el
// término buscado ni el "Cargar más".
function listQuery(overrides = {}) {
    const q = {
        conversation: props.activeConversationId || undefined,
        filter: props.filter && props.filter !== 'all' ? props.filter : undefined,
        q: search.value || undefined,
        list_limit: props.listLimit !== DEFAULT_LIST_LIMIT ? props.listLimit : undefined,
        ...overrides,
    };
    Object.keys(q).forEach(k => q[k] === undefined && delete q[k]);
    return q;
}

function openConversation(conv) {
    // Clic repetido sobre el chat que ya se está trayendo: ignorarlo. Repetir la
    // navegación cancelaría la que está en vuelo y volvería a empezar de cero.
    if (pendingConversationId.value === conv.id) return;

    // Ya está abierto y no hay nada en camino: en móvil solo hay que mostrar el
    // panel del chat, no volver a pedirlo.
    if (pendingConversationId.value === null && props.activeConversationId === conv.id) {
        mobileShowChat.value = true;
        return;
    }

    pendingConversationId.value = conv.id;
    mobileShowChat.value = true;
    // El backend marca la conversación como leída (conversation_reads) en la
    // próxima carga; mientras tanto, la damos por leída al instante en la UI.
    optimisticRead.value[conv.id] = true;

    router.get(route('chat.index', listQuery({ conversation: conv.id })), {}, {
        only: CHAT_SWITCH_PROPS,
        preserveState: true,
        preserveScroll: true,
        onFinish: () => { pendingConversationId.value = null; },
    });
}

// Se mantiene el <a href> real (clic con rueda o con Ctrl abre pestaña nueva);
// solo el clic normal se intercepta.
function onConversationClick(event, conv) {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
    event.preventDefault();
    openConversation(conv);
}

// ── Búsqueda ─────────────────────────────────────────────────────────────────
// El filtro local ya no alcanza: la lista viene paginada desde el servidor, así
// que buscar tiene que preguntarle a él. Se sigue filtrando lo que ya está
// cargado mientras llega la respuesta, para que escribir se sienta inmediato.
const visibleConversations = computed(() => {
    // Sin término, o con el término que el servidor ya aplicó: su lista manda —el
    // filtro local no puede ver los chats que no están cargados—.
    if (!search.value || props.search === search.value) return props.conversations;

    const s = search.value.toLowerCase();
    // whatsapp_name: cuando se muestra el titular de ISPWatch, el chat se sigue
    // encontrando buscando por el nombre del perfil de WhatsApp.
    return props.conversations.filter(c =>
        c.name?.toLowerCase().includes(s)
        || c.whatsapp_name?.toLowerCase().includes(s)
        || c.phone?.includes(s));
});

const searching = ref(false);
let searchTimer = null;

watch(search, (term) => {
    if (searchTimer) clearTimeout(searchTimer);
    if (term === props.search) { searching.value = false; return; }
    searching.value = true;
    // 350 ms: sin esto cada tecla dispara una consulta a la lista completa.
    searchTimer = setTimeout(() => {
        // Puede haberse resuelto ya: abrir un chat mientras se escribía manda el
        // término en la misma petición. Repetirla sería una consulta de más.
        if (search.value === props.search) { searching.value = false; return; }

        router.get(route('chat.index', listQuery({ q: term || undefined, list_limit: undefined })), {}, {
            only: ['conversations', 'search', 'listLimit', 'hasMoreConversations'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => { searching.value = false; },
        });
    }, 350);
});

const loadingMore = ref(false);

function loadMoreConversations() {
    if (loadingMore.value) return;
    loadingMore.value = true;
    router.get(route('chat.index', listQuery({ list_limit: props.listLimit + DEFAULT_LIST_LIMIT })), {}, {
        only: ['conversations', 'search', 'listLimit', 'hasMoreConversations'],
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onFinish: () => { loadingMore.value = false; },
    });
}

const deleteConfirm = ref({ show: false, id: null, name: '' });

function confirmDelete(conv) {
    deleteConfirm.value = { show: true, id: conv.id, name: conv.name || conv.phone || 'este chat' };
}

function executeDelete() {
    router.delete(route('chat.conversations.destroy', { conversation: deleteConfirm.value.id }), {
        onSuccess: () => { deleteConfirm.value = { show: false, id: null, name: '' }; },
    });
}

// ── Notificaciones: sonido + título + badge de no leídos ─────────────────────
// El estado "no leído" real vive en el backend (tabla conversation_reads,
// conv.is_unread / conv.unread_count) — persiste entre refrescos, pestañas y
// agentes, a diferencia de lo que había antes (un ref en memoria que se
// reseteaba en cada carga de página). optimisticRead es solo un override
// LOCAL e instantáneo: al abrir un chat lo marcamos leído en la UI de
// inmediato, sin esperar el próximo poll (~5s) a que el backend lo confirme.
let sharedAudioCtx = null;
const optimisticRead = ref({});
let _unreadTotal = 0;
const prevConvTimestamps = ref({});
const docTitle = typeof document !== 'undefined' ? document.title : 'Converza';
let titleBlinker = null;

function isConvUnread(conv) {
    return !!conv.is_unread && !optimisticRead.value[conv.id];
}

function unlockAudio() {
    try {
        if (!sharedAudioCtx) sharedAudioCtx = new (window.AudioContext || window.webkitAudioContext)();
        if (sharedAudioCtx.state === 'suspended') sharedAudioCtx.resume();
    } catch (e) {}
}

function playNotificationSound() {
    if (!sharedAudioCtx || sharedAudioCtx.state !== 'running') return;
    try {
        const ctx = sharedAudioCtx;
        const t = ctx.currentTime;
        [{ f: 523.25, s: 0, d: 0.3 }, { f: 659.25, s: 0.12, d: 0.4 }].forEach(({ f, s, d }) => {
            const osc = ctx.createOscillator();
            const g = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.value = f;
            g.gain.setValueAtTime(0.4, t + s);
            g.gain.exponentialRampToValueAtTime(0.001, t + s + d);
            osc.connect(g);
            g.connect(ctx.destination);
            osc.start(t + s);
            osc.stop(t + s + d);
        });
    } catch (e) {}
}

function blinkTitle(count) {
    if (titleBlinker) clearInterval(titleBlinker);
    let show = true;
    titleBlinker = setInterval(() => {
        document.title = show ? `(${count}) Nuevo mensaje` : docTitle;
        show = !show;
    }, 1000);
}

// Limpia SOLO las alertas globales que piden atención: el contador y el
// parpadeo del título. El estado "no leído" de cada chat lo maneja el
// backend (conv.is_unread), no esta función.
function clearAlerts() {
    _unreadTotal = 0;
    if (titleBlinker) { clearInterval(titleBlinker); titleBlinker = null; }
    document.title = docTitle;
}

// Reset completo. Solo al desmontar.
function clearNotifications() {
    clearAlerts();
    optimisticRead.value = {};
}

watch(() => props.conversations, (newConvs) => {
    const activeId = props.activeConversationId;
    const focused = typeof document !== 'undefined' && document.hasFocus();
    let incoming = 0;
    newConvs.forEach(c => {
        const prev = prevConvTimestamps.value[c.id];
        const isNewIncoming = prev !== undefined && c.last_message_at !== prev && c.last_message_status === 'received';
        if (isNewIncoming) {
            // No alertamos (sonido/título) por la conversación que el agente ya
            // está viendo con la ventana enfocada: la está leyendo.
            const viewingThis = c.id === activeId && focused;
            if (!viewingThis) incoming++;
        }
        // El backend ya confirmó el estado real en este poll. Si dice "leído",
        // soltamos el override optimista para no enmascarar un futuro mensaje
        // nuevo en la misma conversación.
        if (!c.is_unread && optimisticRead.value[c.id]) delete optimisticRead.value[c.id];
        prevConvTimestamps.value[c.id] = c.last_message_at;
    });
    if (incoming > 0) {
        _unreadTotal += incoming;
        playNotificationSound();
        blinkTitle(_unreadTotal);
    }
}, { deep: true });

onMounted(() => {
    props.conversations.forEach(c => { prevConvTimestamps.value[c.id] = c.last_message_at; });
    document.addEventListener('click', unlockAudio, { once: true });
    // Al recuperar el foco solo silenciamos las alertas globales; los chats no
    // leídos siguen marcados hasta que el agente los abra uno por uno.
    window.addEventListener('focus', clearAlerts);
});

onUnmounted(() => {
    window.removeEventListener('focus', clearAlerts);
    clearNotifications();
});
// ─────────────────────────────────────────────────────────────────────────────

// ── Audio player ─────────────────────────────────────────────────────────────
const audioStates = ref({});

function audioState(id) {
    if (!audioStates.value[id]) {
        audioStates.value[id] = { playing: false, currentTime: 0, duration: 0, error: false };
    }
    return audioStates.value[id];
}

function toggleAudio(id) {
    const el = document.getElementById('audio-' + id);
    if (!el) return;
    if (audioState(id).playing) {
        el.pause();
    } else {
        // pause any other playing audio
        Object.keys(audioStates.value).forEach(otherId => {
            if (otherId !== String(id) && audioStates.value[otherId].playing) {
                document.getElementById('audio-' + otherId)?.pause();
                audioStates.value[otherId].playing = false;
            }
        });
        el.playbackRate = playbackRate.value;
        el.play().catch(() => { audioState(id).error = true; });
    }
}

function onAudioPlay(id)        { audioState(id).playing = true; audioState(id).error = false; }
function onAudioPause(id)       { audioState(id).playing = false; }
function onAudioEnded(id)       { audioState(id).playing = false; audioState(id).currentTime = 0; }
function onAudioError(id)       {
    const el = document.getElementById('audio-' + id);
    // Solo marcar error si realmente no se puede reproducir
    // (ignorar errores de precarga de metadatos cuando la fuente aún no cargó)
    if (el && el.networkState === HTMLMediaElement.NETWORK_NO_SOURCE) {
        audioState(id).error = true;
    } else if (el && el.error) {
        audioState(id).error = true;
        console.warn(`Audio ${id} error:`, el.error.code, el.error.message);
    }
}
function onAudioTimeUpdate(id)  { const el = document.getElementById('audio-' + id); if (el) audioState(id).currentTime = el.currentTime; }
function onAudioMetadata(id)    { const el = document.getElementById('audio-' + id); if (el) { audioState(id).duration = el.duration; audioState(id).error = false; } }

function audioProgress(id) {
    const s = audioState(id);
    return s.duration ? (s.currentTime / s.duration) * 100 : 0;
}

function fmtAudioTime(sec) {
    if (!sec || isNaN(sec)) return '0:00';
    const m = Math.floor(sec / 60);
    const s = Math.floor(sec % 60);
    return `${m}:${s.toString().padStart(2, '0')}`;
}

// ── Velocidad de reproducción (x1 / x1.5 / x2) + adelantar (seek) ─────────────
const playbackRate = ref(1);
const RATE_STEPS = [1, 1.5, 2];

function cyclePlaybackRate() {
    const idx = RATE_STEPS.indexOf(playbackRate.value);
    playbackRate.value = RATE_STEPS[(idx + 1) % RATE_STEPS.length];
    // Aplicar de inmediato a cualquier audio que esté sonando.
    Object.keys(audioStates.value).forEach((id) => {
        const el = document.getElementById('audio-' + id);
        if (el) el.playbackRate = playbackRate.value;
    });
}

function seekAudio(id, event) {
    const el = document.getElementById('audio-' + id);
    if (!el || !el.duration || isNaN(el.duration)) return;
    const rect = event.currentTarget.getBoundingClientRect();
    const ratio = Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width));
    el.currentTime = ratio * el.duration;
    audioState(id).currentTime = el.currentTime;
}

// ── Image error tracking ──────────────────────────────────────────────────────
const imgErrors = ref({});
function onImgError(id) { imgErrors.value[id] = true; }
// ─────────────────────────────────────────────────────────────────────────────

// ── Visor de media (modal para imagen / video / documento) ──────────────────
const mediaViewer = ref({ open: false, type: null, url: null, downloadUrl: null, filename: null, mime: null, caption: null, items: [], index: 0 });

// Imágenes visibles en la conversación activa, para navegación anterior/siguiente en el visor.
const galleryImages = computed(() => props.activeChat.filter(m => m.type === 'image' && m.media_url));

function openMediaViewer(msg, type) {
    if (!msg.media_url) return;
    const base = {
        open: true,
        type,
        url: msg.media_url,
        downloadUrl: msg.media_download_url || msg.media_url,
        filename: msg.media_filename || null,
        mime: msg.media_mime || null,
        caption: msg.caption || null,
        items: [],
        index: 0,
    };
    if (type === 'image') {
        const items = galleryImages.value;
        base.items = items;
        base.index = items.findIndex(m => m.id === msg.id);
    }
    mediaViewer.value = base;
}

function onGalleryNavigate(delta) {
    const items = mediaViewer.value.items;
    const nextIndex = mediaViewer.value.index + delta;
    if (nextIndex < 0 || nextIndex >= items.length) return;
    const next = items[nextIndex];
    mediaViewer.value = {
        ...mediaViewer.value,
        url: next.media_url,
        downloadUrl: next.media_download_url || next.media_url,
        filename: next.media_filename || null,
        mime: next.media_mime || null,
        caption: next.caption || null,
        index: nextIndex,
    };
}
// ─────────────────────────────────────────────────────────────────────────────

// ── Filtros de lista de conversaciones ───────────────────────────────────────
// Los agentes solo ven sus propios chips; el backend ya restringe los datos.
const ALL_FILTER_CHIPS = [
    { value: 'all',        label: 'Todas' },
    { value: 'unread',     label: 'No leídos' },
    { value: 'open',       label: 'Abiertas' },
    { value: 'mine',       label: 'Mías' },
    { value: 'unassigned', label: 'Sin asignar' },
    { value: 'closed',     label: 'Cerradas' },
];
const filterChips = computed(() =>
    isAgent.value
        ? ALL_FILTER_CHIPS.filter(c => ['mine', 'unread', 'closed'].includes(c.value))
        : ALL_FILTER_CHIPS
);

// El chip se pinta al instante y el que ya se está trayendo se ignora: cambiar a
// "Cerradas" en el tenant grande trae cientos de filas, y volver a hacer clic
// cancelaba la petición en curso y reiniciaba la espera. Mismo problema que el
// cambio de chat (CON-73). Solo se piden las props de la lista: el hilo abierto
// no cambia por cambiar de filtro.
const pendingFilter = ref(null);
const activeFilterChip = computed(() => pendingFilter.value ?? props.filter);

function setFilter(value) {
    if (pendingFilter.value === value) return;
    if (pendingFilter.value === null && props.filter === value) return;

    pendingFilter.value = value;

    router.get(route('chat.index', listQuery({
        filter: value !== 'all' ? value : undefined,
        list_limit: undefined,
    })), {}, {
        only: ['conversations', 'filter', 'filterCounts', 'search', 'listLimit', 'hasMoreConversations'],
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onFinish: () => { pendingFilter.value = null; },
    });
}

// ── Asignación de agente ─────────────────────────────────────────────────────
const showAssignMenu = ref(false);
const assignMenuRef = ref(null);

// Cerrar el dropdown al hacer clic fuera de él.
// Se usa document mousedown en lugar de un overlay teleportado a body, porque
// el overlay (z-[55] en root) quedaba por encima del dropdown (z-[56] dentro del
// stacking context z-10 del header), interceptando todos los clicks.
function handleAssignOutsideClick(e) {
    if (showAssignMenu.value && assignMenuRef.value && !assignMenuRef.value.contains(e.target)) {
        showAssignMenu.value = false;
    }
}

// ── Etiquetas del contacto (acceso rápido desde el header) ───────────────────
// La asignación de etiquetas ya existía dentro del panel "Ficha" (ISPWatch),
// pero ahí queda escondida (mezclada con datos de facturación, cerrada por
// defecto en mobile). Este popover reutiliza el mismo estado/lógica
// (assignedLabelIds, addLabel, removeLabel, persistLabels — definidos arriba)
// para dar acceso directo desde el header, igual en mobile y desktop.
const showLabelsPopover = ref(false);
const labelsMenuRef = ref(null);

function handleLabelsOutsideClick(e) {
    if (showLabelsPopover.value && labelsMenuRef.value && !labelsMenuRef.value.contains(e.target)) {
        showLabelsPopover.value = false;
        showLabelPicker.value = false;
    }
}

function assignTo(staffMemberId) {
    router.patch(route('chat.conversations.assign', props.activeConversationId), {
        staff_member_id: staffMemberId,
    }, {
        preserveScroll: true,
        onSuccess: () => { showAssignMenu.value = false; },
    });
}

function unassign() {
    assignTo(null);
}

// ── Reabrir conversación ─────────────────────────────────────────────────────
function reopenConversation() {
    if (!confirm('¿Reabrir esta conversación? Vas a poder enviar mensajes de nuevo.')) return;
    router.post(route('chat.conversations.reopen', props.activeConversationId), {}, {
        preserveScroll: true,
    });
}

// ── Cerrar conversación (closing note) ───────────────────────────────────────
const showCloseModal = ref(false);
const closingForm = useForm({
    conversation_id: null,
    note: '',
    close_conversation: true,
});

const closingTemplates = [
    'Cliente atendido, solicitud resuelta.',
    'Sin respuesta del cliente. Cerrado por inactividad.',
    'Problema técnico escalado al equipo correspondiente.',
    'Información proporcionada exitosamente.',
    'Cliente confirmó pago de factura pendiente.',
];

function openCloseModal() {
    closingForm.reset();
    closingForm.conversation_id = props.activeConversationId;
    closingForm.close_conversation = true;
    showCloseModal.value = true;
}

function applyClosingTemplate(text) {
    closingForm.note = closingForm.note ? (closingForm.note + ' ' + text).trim() : text;
}

function submitClosing() {
    closingForm.post(route('closing-notes.store'), {
        preserveScroll: true,
        onSuccess: () => {
            showCloseModal.value = false;
            closingForm.reset();
            // Refrescar conversaciones + status para que el badge cambie a "Cerrada"
            router.reload({ only: ['conversations', 'activeStatus'], preserveScroll: true });
        },
    });
}

// ── ISPWatch sidebar helpers ─────────────────────────────────────────────────
// En desktop (lg+) el panel se muestra al lado del chat por defecto.
// En mobile/tablet (< lg) se abre como drawer overlay desde la derecha,
// cerrado por defecto para no robar espacio al chat.
const showCustomerPanel = ref(typeof window !== 'undefined' ? window.innerWidth >= 1024 : true);

function formatMoney(amount, currency = 'COP') {
    if (amount == null) return '—';
    const n = Number(amount);
    if (!Number.isFinite(n)) return amount;
    try {
        return new Intl.NumberFormat('es-CO', { style: 'currency', currency, maximumFractionDigits: 0 }).format(n);
    } catch (e) {
        return n.toLocaleString('es-CO') + ' ' + currency;
    }
}

function formatDueDate(iso) {
    if (!iso) return '—';
    const d = new Date(iso);
    return new Intl.DateTimeFormat('es-CO', { day: '2-digit', month: 'short', year: 'numeric' }).format(d);
}

function isOverdue(iso) {
    if (!iso) return false;
    return new Date(iso).getTime() < Date.now();
}

function serviceStatusClass(status) {
    const s = (status || '').toLowerCase();
    if (['activo', 'active', 'enabled'].includes(s)) return 'bg-green-100 text-green-700';
    if (['suspendido', 'suspended', 'inactivo'].includes(s)) return 'bg-red-100 text-red-700';
    if (['pendiente', 'pending'].includes(s)) return 'bg-yellow-100 text-yellow-700';
    return 'bg-gray-100 text-gray-700';
}
// ─────────────────────────────────────────────────────────────────────────────

// ── Location helpers ─────────────────────────────────────────────────────────
const COORDS_REGEX = /(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)/;

function locationCoords(body) {
    const m = body?.match(COORDS_REGEX);
    return m ? `${m[1]}, ${m[2]}` : null;
}

function googleMapsUrl(body) {
    const m = body?.match(COORDS_REGEX);
    return m ? `https://www.google.com/maps?q=${m[1]},${m[2]}` : null;
}
// ─────────────────────────────────────────────────────────────────────────────

// ── Dirección del mensaje ─────────────────────────────────────────────────────
// En WhatsApp solo los mensajes ENTRANTES del contacto quedan con status
// 'received'. Todo lo demás (sent/delivered/read/failed) es saliente nuestro.
// Derivar la dirección de un status puntual como 'sent' era el bug: cuando Meta
// confirmaba la entrega ('delivered'/'read'), el mensaje propio dejaba de cumplir
// `status === 'sent'` y "saltaba" al lado del cliente como si lo hubiera escrito él.
const isOutgoing = (msg) => msg?.status !== 'received';
// ─────────────────────────────────────────────────────────────────────────────

// ── Polling ───────────────────────────────────────────────────────────────────
// Pausa el polling mientras hay CUALQUIER visita de Inertia en vuelo (clic en un
// chat, cambio de filtro, asignación, envío…). Sin esto, el router.reload del
// poll podía dispararse justo durante tu navegación, cancelarla y "devolverte"
// al chat anterior — el clásico "se cambia de chat solo". Contador (no booleano)
// para tolerar visitas solapadas.
const navInFlight = ref(0);
let stopNavStart = null;
let stopNavFinish = null;

let pollingInterval = null;

function pollNow() {
    // No recargar mientras hay un envío o una navegación en curso: un
    // router.reload cancelaría el request en vuelo (por eso una imagen podía
    // "quedarse" sin enviarse, y el chat se cambiaba solo al hacer clic).
    if (sending.value || navInFlight.value > 0 || pendingConversationId.value !== null) return;
    // Con la pestaña en segundo plano nadie está mirando: seguir pidiendo la
    // lista cada 5 s solo cargaba el droplet —y con varios asesores con la
    // pestaña abierta, esa carga es la que hace lento al que SÍ está usando el
    // chat—. Al volver a la pestaña se refresca de una (ver visibilitychange).
    if (typeof document !== 'undefined' && document.hidden) return;

    // Anclamos SIEMPRE la conversación activa (y el filtro, la búsqueda y el
    // tamaño de la lista) en la recarga. Si la URL no llevara ?conversation=,
    // el backend elegiría "la más reciente" y el panel de mensajes saltaría solo
    // a otra conversación al entrar un mensaje. replace:true evita ensuciar el
    // historial cada 5 s.
    const reloadData = {};
    if (props.activeConversationId) reloadData.conversation = props.activeConversationId;
    if (props.filter && props.filter !== 'all') reloadData.filter = props.filter;
    if (props.search) reloadData.q = props.search;
    if (props.listLimit !== DEFAULT_LIST_LIMIT) reloadData.list_limit = props.listLimit;
    // 'presence' + 'staffMembers' también registran el heartbeat de presencia
    // en el backend (el partial reload ejecuta ChatController::index completo).
    router.reload({
        // serviceWindowExpiresAt va en la lista porque cuando el cliente
        // responde la ventana de 24h se REABRE: sin refrescarlo, el aviso de
        // "fuera de la ventana" quedaría pegado hasta recargar la página.
        // No cuesta nada: el controlador ya calcula ese valor en cada poll,
        // el `only` solo decide si se serializa.
        only: ['conversations', 'activeChat', 'staffMembers', 'presence', 'serviceWindowExpiresAt', 'hasMoreConversations'],
        data: reloadData,
        replace: true,
        preserveScroll: true,
        preserveState: true,
        // Marca la petición como poll: es lo único que distingue un refresco de
        // fondo de una navegación del asesor, y el backend afloja el alcance del
        // agente reasignado SOLO para el poll (ver ChatController::index).
        headers: { 'Cache-Control': 'no-cache', 'X-Converza-Poll': '1' },
    });
}

function onVisibilityChange() {
    if (!document.hidden) pollNow();
}

onMounted(() => {
    stopNavStart = router.on('start', () => { navInFlight.value++; });
    stopNavFinish = router.on('finish', () => { navInFlight.value = Math.max(0, navInFlight.value - 1); });

    pollingInterval = setInterval(pollNow, 5000);
    document.addEventListener('visibilitychange', onVisibilityChange);
    // El service worker avisa al recibir un push (public/sw.js): se refresca ya,
    // sin esperar hasta 5 s a la próxima consulta.
    window.addEventListener('converza:push', pollNow);
});
onUnmounted(() => {
    window.removeEventListener('converza:push', pollNow);
    if (pollingInterval) clearInterval(pollingInterval);
    if (stopNavStart) stopNavStart();
    if (stopNavFinish) stopNavFinish();
    if (searchTimer) clearTimeout(searchTimer);
    document.removeEventListener('visibilitychange', onVisibilityChange);
});

// Cerrar el drawer del cliente al pasar de mobile a desktop para evitar
// que el backdrop quede atrapado en una capa que ya no debería verse.
function handleResize() {
    if (typeof window === 'undefined') return;
    if (window.innerWidth >= 1024) {
        // En desktop, abrir por defecto si hay conversación activa
        showCustomerPanel.value = true;
    } else {
        // En mobile/tablet, cerrar para no robar espacio al chat
        showCustomerPanel.value = false;
    }
}
onMounted(() => window.addEventListener('resize', handleResize));
onUnmounted(() => window.removeEventListener('resize', handleResize));

onMounted(() => document.addEventListener('mousedown', handleAssignOutsideClick));
onUnmounted(() => document.removeEventListener('mousedown', handleAssignOutsideClick));

onMounted(() => document.addEventListener('mousedown', handleLabelsOutsideClick));
onUnmounted(() => document.removeEventListener('mousedown', handleLabelsOutsideClick));
</script>

<template>
    <Head title="Chat" />
    <AppLayout>
        <div class="flex h-full overflow-hidden">
            <!-- Conversation List Sidebar -->
            <div class="w-full md:w-80 lg:w-96 border-r border-gray-200 flex flex-col bg-white shrink-0" :class="{ 'hidden md:flex': mobileShowChat }">
                <!-- Search Header -->
                <div class="p-3 border-b border-gray-100 shrink-0 space-y-2">
                    <div class="flex items-center space-x-2">
                        <div class="relative flex-1">
                            <input v-model="search" type="text" placeholder="Buscar conversación..." class="w-full pl-9 pr-4 py-2 bg-gray-50 border-none rounded-xl text-sm focus:ring-2 focus:ring-accent/30">
                            <svg class="w-4 h-4 text-gray-400 absolute left-3 top-2.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                        </div>
                        <button @click="showNewChatModal = true" class="p-2 bg-accent text-white rounded-xl hover:bg-accent-hover transition" title="Nuevo chat">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" /></svg>
                        </button>
                    </div>

                    <!-- Filter chips -->
                    <div class="flex gap-1 overflow-x-auto pb-1 -mx-0.5 px-0.5">
                        <button v-for="opt in filterChips" :key="opt.value" @click="setFilter(opt.value)"
                                class="shrink-0 inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-medium transition whitespace-nowrap"
                                :class="[
                                    activeFilterChip === opt.value ? 'bg-accent text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200',
                                    pendingFilter === opt.value ? 'opacity-70' : '',
                                ]">
                            {{ opt.label }}
                            <span v-if="filterCounts[opt.value] !== undefined"
                                  class="px-1.5 py-0 rounded-full text-[9px] font-semibold tabular-nums"
                                  :class="activeFilterChip === opt.value ? 'bg-white/25' : 'bg-white text-gray-500'">
                                {{ filterCounts[opt.value] }}
                            </span>
                        </button>
                    </div>
                </div>

                <!-- Conversation List -->
                <div class="flex-1 overflow-y-auto">
                    <template v-if="visibleConversations.length">
                        <div
                            v-for="conv in visibleConversations"
                            :key="conv.id"
                            class="relative group border-b border-gray-50"
                        >
                            <!-- <a> real (rueda o Ctrl+clic abren pestaña nueva) con el clic
                                 normal interceptado por openConversation: marca la fila al
                                 instante, pide solo las props del hilo e ignora el clic
                                 repetido en vez de cancelar la petición en vuelo. -->
                            <a
                                :href="route('chat.index', { conversation: conv.id })"
                                @click="onConversationClick($event, conv)"
                                class="flex items-center p-3 hover:bg-gray-50 cursor-pointer transition pr-9"
                                :class="{ 'bg-accent/5 border-l-3 border-l-accent': selectedConversationId === conv.id }"
                            >
                                <div class="relative shrink-0">
                                    <div class="w-11 h-11 rounded-full bg-gradient-to-br from-accent to-accent-light flex items-center justify-center text-white font-bold text-sm">
                                        {{ (conv.name || '?')[0].toUpperCase() }}
                                    </div>
                                    <!-- Mini avatar del agente asignado -->
                                    <div v-if="conv.assigned_to"
                                         class="absolute -bottom-0.5 -right-0.5 w-4 h-4 rounded-full bg-emerald-500 ring-2 ring-white flex items-center justify-center text-[8px] font-bold text-white"
                                         :title="`Asignado a ${conv.assigned_to.name}`">
                                        {{ conv.assigned_to.initial?.toUpperCase() }}
                                    </div>
                                    <!-- Sin asignar dot -->
                                    <div v-else-if="conv.status === 'open'"
                                         class="absolute -bottom-0.5 -right-0.5 w-3 h-3 rounded-full bg-amber-400 ring-2 ring-white"
                                         title="Sin asignar"></div>
                                </div>
                                <div class="ml-3 flex-1 min-w-0">
                                    <div class="flex justify-between items-baseline mb-0.5">
                                        <h3 class="text-sm font-medium text-gray-900 truncate flex items-center gap-1.5">
                                            {{ conv.name }}
                                            <span v-if="conv.status === 'closed'" class="px-1.5 py-0.5 rounded text-[9px] uppercase font-semibold tracking-wide bg-gray-100 text-gray-500">
                                                Cerrada
                                            </span>
                                        </h3>
                                        <div class="flex items-center gap-1.5 ml-2 shrink-0">
                                            <span class="text-[10px]" :class="isConvUnread(conv) ? 'text-emerald-600 font-semibold' : 'text-gray-400'">{{ formatDate(conv.last_message_at) }}</span>
                                            <span v-if="isConvUnread(conv)"
                                                  class="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full bg-emerald-500 text-white text-[10px] font-bold tabular-nums"
                                                  :title="`${conv.unread_count} mensaje${conv.unread_count === 1 ? '' : 's'} sin leer`">
                                                {{ conv.unread_count > 9 ? '9+' : conv.unread_count }}
                                            </span>
                                        </div>
                                    </div>
                                    <p class="text-xs truncate" :class="isConvUnread(conv) ? 'text-gray-900 font-semibold' : 'text-gray-500'">
                                        <span v-if="conv.last_message_status !== 'received'" class="mr-1">
                                            <!-- Rojo si el último mensaje del hilo no se entregó: así la
                                                 bandeja delata el problema sin tener que abrir el chat. -->
                                            <svg v-if="conv.last_message_status === 'failed'" class="h-3 w-3 inline text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" title="No se entregó"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" /></svg>
                                            <svg v-else class="h-3 w-3 inline" :class="conv.last_message_status === 'read' ? 'text-blue-500' : 'text-gray-400'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                                        </span>
                                        {{ conv.last_message || 'Sin mensajes' }}
                                    </p>
                                </div>
                                <!-- El chat pedido y todavía en camino: sin esta señal el
                                     asesor creía que el clic no había entrado. -->
                                <svg v-if="pendingConversationId === conv.id"
                                     class="w-4 h-4 ml-2 shrink-0 animate-spin text-accent" viewBox="0 0 24 24" fill="none">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"/>
                                    <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z"/>
                                </svg>
                            </a>
                            <button
                                v-if="isAdmin"
                                @click.prevent.stop="confirmDelete(conv)"
                                class="absolute top-1/2 -translate-y-1/2 right-2 p-1.5 rounded-full text-gray-400 hover:text-red-500 hover:bg-red-50 opacity-0 group-hover:opacity-100 transition-opacity"
                                title="Eliminar conversación"
                            >
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                </svg>
                            </button>
                        </div>
                        <!-- La lista llega paginada: sin esto los chats más viejos
                             quedarían fuera de alcance. -->
                        <div v-if="hasMoreConversations" class="p-3">
                            <button type="button" @click="loadMoreConversations" :disabled="loadingMore"
                                    class="w-full py-2 rounded-xl text-xs font-medium text-gray-600 bg-gray-50 hover:bg-gray-100 transition disabled:opacity-50">
                                {{ loadingMore ? 'Cargando…' : 'Cargar más conversaciones' }}
                            </button>
                        </div>
                    </template>
                    <div v-else-if="search" class="p-8 text-center text-gray-400">
                        <p class="text-sm">{{ searching ? 'Buscando…' : `Ninguna conversación coincide con "${search}"` }}</p>
                    </div>
                    <div v-else class="p-8 text-center text-gray-400">
                        <svg class="w-12 h-12 mx-auto mb-2 text-gray-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20.25 8.511c.884.284 1.5 1.128 1.5 2.097v4.286c0 1.136-.847 2.1-1.98 2.193-.34.027-.68.052-1.02.072v3.091l-3-3c-1.354 0-2.694-.055-4.02-.163a2.115 2.115 0 01-.825-.242m9.345-8.334a2.126 2.126 0 00-.476-.095 48.64 48.64 0 00-8.048 0c-1.131.094-1.976 1.057-1.976 2.192v4.286c0 .837.46 1.58 1.155 1.951m9.345-8.334V6.637c0-1.621-1.152-3.026-2.76-3.235A48.455 48.455 0 0011.25 3c-2.115 0-4.198.137-6.24.402-1.608.209-2.76 1.614-2.76 3.235v6.226c0 1.621 1.152 3.026 2.76 3.235.577.075 1.157.14 1.74.194V21l4.155-4.155" /></svg>
                        <p class="text-sm">No hay conversaciones</p>
                    </div>
                </div>
            </div>

            <!-- Chat Area -->
            <!-- Arrastrar y soltar un archivo en cualquier parte del panel lo adjunta. -->
            <div class="flex-1 min-w-0 flex flex-col bg-[#efeae2] relative" :class="{ 'hidden md:flex': !mobileShowChat && conversations.length }"
                 @dragenter="canWrite && activeConversationId ? onDragEnter($event) : null"
                 @dragover="canWrite && activeConversationId ? onDragOver($event) : null"
                 @dragleave="onDragLeave"
                 @drop.prevent="canWrite && activeConversationId ? onDrop($event) : null">

                <!-- Overlay de arrastre -->
                <div v-if="isDraggingFile && canWrite && activeConversationId"
                     class="absolute inset-2 z-30 rounded-2xl border-2 border-dashed border-accent bg-accent/10 backdrop-blur-[1px] flex flex-col items-center justify-center gap-2 pointer-events-none">
                    <svg class="w-10 h-10 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16.5V9.75m0 0l3 3m-3-3l-3 3M6.75 19.5a4.5 4.5 0 01-1.41-8.775 5.25 5.25 0 0110.233-2.33 3 3 0 013.758 3.848A3.752 3.752 0 0118 19.5H6.75z"/></svg>
                    <p class="text-sm font-medium text-accent">Soltá el archivo para adjuntarlo</p>
                </div>

                <!-- Chat Pattern BG -->
                <div class="absolute inset-0 opacity-5 pointer-events-none" style="background-image: url('data:image/svg+xml,%3Csvg width=&quot;60&quot; height=&quot;60&quot; viewBox=&quot;0 0 60 60&quot; xmlns=&quot;http://www.w3.org/2000/svg&quot;%3E%3Cg fill=&quot;none&quot; fill-rule=&quot;evenodd&quot;%3E%3Cg fill=&quot;%239C92AC&quot; fill-opacity=&quot;0.4&quot;%3E%3Cpath d=&quot;M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z&quot;/%3E%3C/g%3E%3C/g%3E%3C/svg%3E')"></div>

                <template v-if="activeConversationId">
                    <!-- Chat Header -->
                    <div class="bg-white p-3 border-b border-gray-200 flex items-center shadow-sm z-10 shrink-0 gap-2">
                        <button @click="mobileShowChat = false" class="md:hidden p-1 text-gray-500">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" /></svg>
                        </button>
                        <div class="w-10 h-10 rounded-full bg-gradient-to-br from-accent to-accent-light flex items-center justify-center text-white font-bold shrink-0">
                            {{ (activeName || '?')[0].toUpperCase() }}
                        </div>
                        <div class="flex-1 min-w-0">
                            <h2 class="text-sm font-semibold text-gray-900 truncate">{{ activeName }}</h2>
                            <p class="text-[11px] flex items-center gap-1 truncate">
                                <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="activeStatus === 'closed' ? 'bg-gray-400' : 'bg-accent'"></span>
                                <span :class="activeStatus === 'closed' ? 'text-gray-500' : 'text-accent'">
                                    {{ activeStatus === 'closed' ? 'Conversación cerrada' : 'En línea' }}
                                </span>
                                <!-- El titular del servicio manda en el nombre; si quien escribe
                                     tiene otro nombre en su perfil de WhatsApp, se aclara aquí. -->
                                <span v-if="activeWhatsappName" class="text-gray-400 truncate" :title="`Nombre en WhatsApp: ${activeWhatsappName}`">
                                    · WhatsApp: {{ activeWhatsappName }}
                                </span>
                            </p>
                        </div>

                        <!-- ── Asignación (dropdown) ── -->
                        <div v-if="canWrite" class="relative" ref="assignMenuRef">
                            <button @click="showAssignMenu = !showAssignMenu"
                                    class="inline-flex items-center gap-1.5 px-2.5 py-1.5 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 hover:bg-gray-50 hover:border-gray-300 transition">
                                <span v-if="activeAssignedTo"
                                      class="w-5 h-5 rounded-full bg-emerald-500 flex items-center justify-center text-[9px] font-bold text-white">
                                    {{ activeAssignedTo.initial?.toUpperCase() }}
                                </span>
                                <svg v-else class="w-3.5 h-3.5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"/></svg>
                                <span class="hidden sm:inline truncate max-w-[90px]">{{ activeAssignedTo ? activeAssignedTo.name : 'Sin asignar' }}</span>
                                <svg class="w-3 h-3 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5"/></svg>
                            </button>

                            <div v-if="showAssignMenu"
                                 class="absolute right-0 mt-1 w-60 bg-white rounded-xl shadow-xl border border-gray-200 py-1 z-50 animate-scale-in">
                                <p class="px-3 py-1.5 text-[10px] font-semibold text-gray-500 uppercase tracking-wider">Asignar a</p>

                                <button v-if="myStaffMemberId !== activeAssignedTo?.id" @click="assignTo(myStaffMemberId)"
                                        class="w-full flex items-center gap-2 px-3 py-2 text-sm text-gray-700 hover:bg-accent/10 transition">
                                    <span class="w-6 h-6 rounded-full bg-accent flex items-center justify-center text-[10px] font-bold text-white">YO</span>
                                    <span class="flex-1 text-left">Asignarme</span>
                                </button>

                                <button v-for="staff in staffMembers.filter(s => !s.is_me)" :key="staff.id"
                                        @click="assignTo(staff.id)"
                                        class="w-full flex items-center gap-2 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50 transition"
                                        :class="{ 'bg-emerald-50': activeAssignedTo?.id === staff.id }">
                                    <span class="relative shrink-0">
                                        <span class="w-6 h-6 rounded-full bg-emerald-500 flex items-center justify-center text-[10px] font-bold text-white">
                                            {{ staff.initial?.toUpperCase() }}
                                        </span>
                                        <span v-if="staff.is_online" class="absolute -bottom-0.5 -right-0.5 w-2.5 h-2.5 rounded-full bg-green-400 ring-2 ring-white" title="En línea"></span>
                                    </span>
                                    <span class="flex-1 text-left">
                                        {{ staff.name }}
                                        <span v-if="staff.is_online" class="block text-[9px] text-green-600 font-medium leading-tight">en línea</span>
                                    </span>
                                    <svg v-if="activeAssignedTo?.id === staff.id" class="w-4 h-4 text-emerald-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/></svg>
                                </button>

                                <button v-if="activeAssignedTo" @click="unassign"
                                        class="w-full flex items-center gap-2 px-3 py-2 text-sm text-gray-500 hover:bg-red-50 hover:text-red-700 transition border-t border-gray-100 mt-1">
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                    <span>Quitar asignación</span>
                                </button>
                            </div>
                        </div>

                        <button v-if="canClose" @click="openCloseModal"
                                class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 hover:bg-gray-50 hover:border-gray-300 transition">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            Cerrar
                        </button>

                        <!-- ── Etiquetas (popover, acceso directo desde el header) ── -->
                        <div v-if="activeContactId" class="relative" ref="labelsMenuRef">
                            <button @click="showLabelsPopover = !showLabelsPopover"
                                    class="inline-flex items-center gap-1.5 px-2.5 sm:px-3 py-1.5 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 hover:bg-gray-50 hover:border-gray-300 transition"
                                    :class="{ 'bg-accent/10 border-accent/30 text-accent': showLabelsPopover }"
                                    title="Etiquetas del contacto">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9.568 3H5.25A2.25 2.25 0 003 5.25v4.318c0 .597.237 1.17.659 1.591l9.581 9.581c.699.699 1.78.872 2.607.33a18.095 18.095 0 005.223-5.223c.542-.827.369-1.908-.33-2.607L11.16 3.66A2.25 2.25 0 009.568 3z" /><path stroke-linecap="round" stroke-linejoin="round" d="M6 6h.008v.008H6V6z" /></svg>
                                <span class="hidden sm:inline">Etiquetas</span>
                                <span v-if="assignedLabels.length" class="inline-flex items-center justify-center min-w-[16px] h-4 px-1 rounded-full bg-accent text-white text-[9px] font-bold">{{ assignedLabels.length }}</span>
                            </button>

                            <div v-if="showLabelsPopover"
                                 class="absolute right-0 mt-1 w-72 max-w-[calc(100vw-2rem)] bg-white rounded-xl shadow-xl border border-gray-200 p-3 z-50 animate-scale-in">
                                <div class="flex items-center justify-between mb-2">
                                    <h4 class="text-[10px] font-bold text-gray-500 uppercase tracking-wider">Etiquetas del contacto</h4>
                                    <div v-if="canWrite" class="relative">
                                        <button @click="showLabelPicker = !showLabelPicker"
                                                class="inline-flex items-center gap-1 text-[10px] font-semibold text-accent hover:text-accent-hover">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                                            Agregar
                                        </button>
                                        <div v-if="showLabelPicker" class="absolute right-0 top-6 z-30 w-56 max-h-64 overflow-y-auto bg-white rounded-xl shadow-lg border border-gray-100 py-1">
                                            <button v-for="label in availableLabels" :key="label.id" @click="addLabel(label)"
                                                    type="button"
                                                    class="w-full flex items-center gap-2 px-3 py-1.5 text-xs text-gray-700 hover:bg-gray-50 text-left">
                                                <span class="w-2.5 h-2.5 rounded-full shrink-0" :style="{ backgroundColor: label.color }"></span>
                                                <span class="truncate">{{ label.name }}</span>
                                            </button>
                                            <p v-if="!availableLabels.length" class="px-3 py-2 text-[11px] text-gray-400">
                                                <template v-if="labels.length">Todas asignadas.</template>
                                                <template v-else>No hay etiquetas. Creá algunas en <Link :href="route('labels.index')" class="text-accent underline">Etiquetas</Link>.</template>
                                            </p>
                                        </div>
                                    </div>
                                </div>
                                <div class="flex flex-wrap gap-1.5">
                                    <span v-for="label in assignedLabels" :key="label.id"
                                          class="inline-flex items-center gap-1 pl-2 pr-1 py-0.5 rounded-full text-[10px] font-medium text-white shadow-sm"
                                          :style="{ backgroundColor: label.color }">
                                        {{ label.name }}
                                        <button v-if="canWrite" @click="removeLabel(label)" type="button" class="hover:bg-black/20 rounded-full p-0.5 transition" title="Quitar etiqueta">
                                            <svg class="w-2.5 h-2.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                        </button>
                                    </span>
                                    <span v-if="!assignedLabels.length" class="text-[11px] text-gray-400">Sin etiquetas</span>
                                </div>
                            </div>
                        </div>

                        <!-- Ficha toggle (visible en todos los tamaños) -->
                        <button @click="showCustomerPanel = !showCustomerPanel"
                                class="inline-flex items-center gap-1.5 px-2.5 sm:px-3 py-1.5 border border-gray-200 rounded-lg text-xs font-medium text-gray-700 hover:bg-gray-50 hover:border-gray-300 transition"
                                :class="{ 'bg-accent/10 border-accent/30 text-accent': showCustomerPanel }"
                                :title="showCustomerPanel ? 'Ocultar ficha' : 'Mostrar ficha'">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17.982 18.725A7.488 7.488 0 0012 15.75a7.488 7.488 0 00-5.982 2.975m11.963 0a9 9 0 10-11.963 0m11.963 0A8.966 8.966 0 0112 21a8.966 8.966 0 01-5.982-2.275M15 9.75a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                            <span class="hidden sm:inline">Ficha</span>
                        </button>
                    </div>

                    <!-- Banner de colisión: otros agentes viendo este chat ahora -->
                    <div v-if="presence.viewers.length" class="bg-amber-50 border-b border-amber-200 px-4 py-1.5 flex items-center gap-2 text-[11px] text-amber-800 shrink-0 z-10">
                        <svg class="w-3.5 h-3.5 text-amber-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                        <span><strong class="font-semibold">{{ viewerNames }}</strong> {{ presence.viewers.length > 1 ? 'también están' : 'también está' }} viendo este chat ahora.</span>
                    </div>

                    <!-- Messages -->
                    <div ref="messagesContainer" class="flex-1 overflow-y-auto p-3 sm:p-4 space-y-2 z-0 relative" @scroll="onMessagesScroll">

                        <!-- Mientras llega el hilo pedido siguen a la vista los mensajes
                             del anterior: sin este velo el asesor no distingue "todavía
                             cargando" de "el clic no entró", que es lo que lo llevaba a
                             insistir hasta cancelar su propia petición. -->
                        <div v-if="pendingConversationId !== null"
                             class="sticky top-0 z-30 flex justify-center pointer-events-none">
                            <span class="inline-flex items-center gap-2 bg-white/95 text-gray-600 text-[11px] font-medium px-3 py-1.5 rounded-full shadow-sm backdrop-blur-sm">
                                <svg class="w-3.5 h-3.5 animate-spin text-accent" viewBox="0 0 24 24" fill="none">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"/>
                                    <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z"/>
                                </svg>
                                Abriendo conversación…
                            </span>
                        </div>

                        <!-- Indicador flotante de fecha: aparece al scrollear, muestra la
                             fecha del bloque visible y se desvanece solo tras un momento quieto.
                             h-0 + overflow visible: no reserva espacio en el flujo (el pill
                             "flota" sobre los mensajes en vez de empujarlos hacia abajo). -->
                        <div class="sticky top-1 z-20 h-0 flex items-start justify-center pointer-events-none">
                            <span class="bg-gray-700/85 text-white text-[11px] font-medium px-3 py-1 rounded-full shadow-sm backdrop-blur-sm whitespace-nowrap transition-all duration-300 ease-out"
                                  :class="showFloatingDate && floatingDateLabel ? 'opacity-100 translate-y-0' : 'opacity-0 -translate-y-1'">
                                {{ floatingDateLabel }}
                            </span>
                        </div>

                        <template v-for="(msg, index) in activeChat" :key="msg.id">
                            <!-- Separador de día: "Hoy" / "Ayer" / fecha completa -->
                            <div v-if="isFirstOfDay(msg, index)" class="flex justify-center my-3" :data-date-sep="formatDateSeparator(msg.created_at)">
                                <span class="bg-white/90 text-gray-500 text-[11px] font-medium px-3 py-1 rounded-full shadow-sm border border-gray-100">
                                    {{ formatDateSeparator(msg.created_at) }}
                                </span>
                            </div>

                            <div class="flex animate-fade-in"
                             :class="{ 'justify-end': isOutgoing(msg) && msg.type !== 'system' && msg.type !== 'note', 'justify-center': msg.type === 'system' || msg.type === 'note' }">

                            <!-- ─── Sistema (transferencias / eventos) ──────────────── -->
                            <div v-if="msg.type === 'system'" class="max-w-[85%] my-1">
                                <div class="inline-block rounded-lg bg-black/5 px-3 py-1 text-[11px] text-gray-500 text-center">
                                    {{ msg.body }}
                                </div>
                            </div>

                            <!-- ─── Nota interna (solo el equipo, NO se envía al cliente) ─── -->
                            <div v-else-if="msg.type === 'note'" class="max-w-[85%] my-1">
                                <div class="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 shadow-sm">
                                    <div class="flex items-center gap-1.5 mb-0.5">
                                        <svg class="w-3.5 h-3.5 text-amber-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z" /></svg>
                                        <span class="text-[10px] font-semibold text-amber-700 uppercase tracking-wide">Nota interna</span>
                                        <span v-if="msg.sender_name" class="text-[10px] text-amber-600">· {{ msg.sender_name }}</span>
                                        <span class="text-[9px] text-amber-500/80 italic ml-auto">solo el equipo</span>
                                    </div>
                                    <p class="text-sm text-amber-900 whitespace-pre-wrap break-words"><LinkedText :text="msg.body" link-class="text-amber-700 underline decoration-amber-300 hover:text-amber-900 break-all" /></p>
                                    <div class="flex items-center justify-end mt-0.5">
                                        <span class="text-[10px] text-amber-500">{{ formatTime(msg.created_at) }}</span>
                                    </div>
                                </div>
                            </div>

                            <!-- ─── Sticker (badge mínimo, no se descarga) ──────────── -->
                            <div v-else-if="msg.type === 'sticker'" class="max-w-[88%] sm:max-w-[75%] flex flex-col" :class="isOutgoing(msg) ? 'items-end' : 'items-start'">
                                <div class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 shadow-sm text-xs text-gray-500 italic"
                                     :class="isOutgoing(msg) ? 'bg-[#d9fdd3]' : 'bg-white'">
                                    <span>🎭</span><span>Sticker</span>
                                </div>
                                <div class="mt-1 flex items-center gap-1 px-1">
                                    <span class="text-[10px] text-gray-400">{{ formatTime(msg.created_at) }}</span>
                                    <MessageStatus v-if="isOutgoing(msg)" :status="msg.status" :reason="msg.status_reason" size="sm" />
                                </div>
                            </div>

                            <!-- ─── Reacción a un mensaje (badge mínimo, no burbuja) ─── -->
                            <div v-else-if="msg.type === 'reaction'" class="max-w-[88%] sm:max-w-[75%] flex flex-col" :class="isOutgoing(msg) ? 'items-end' : 'items-start'">
                                <div class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 shadow-sm text-xs text-gray-500 italic"
                                     :class="isOutgoing(msg) ? 'bg-[#d9fdd3]' : 'bg-white'">
                                    <span>{{ msg.body || 'Reaccionó a un mensaje' }}</span>
                                </div>
                                <div class="mt-1 flex items-center gap-1 px-1">
                                    <span class="text-[10px] text-gray-400">{{ formatTime(msg.created_at) }}</span>
                                    <MessageStatus v-if="isOutgoing(msg)" :status="msg.status" :reason="msg.status_reason" size="sm" />
                                </div>
                            </div>

                            <!-- ─── Imagen ─────────────────────────────────────────── -->
                            <div
                                v-else-if="msg.type === 'image'"
                                class="max-w-[88%] sm:max-w-[75%] rounded-2xl shadow-sm overflow-hidden"
                                :class="isOutgoing(msg) ? 'bg-[#d9fdd3] rounded-tr-sm' : 'bg-white rounded-tl-sm'"
                            >
                                <p v-if="isOutgoing(msg) && msg.sender_name" class="px-3 pt-1.5 text-[11px] font-semibold text-emerald-600">
                                    {{ msg.sender_name }}
                                </p>
                                <!-- Imagen disponible y sin error de carga -->
                                <div v-if="msg.media_url && !imgErrors[msg.id]" class="relative p-1">
                                    <img
                                        :src="msg.media_url"
                                        alt="imagen"
                                        class="max-w-full max-h-80 rounded-xl object-cover block cursor-pointer"
                                        @error="onImgError(msg.id)"
                                        @click="openMediaViewer(msg, 'image')"
                                    />
                                    <div v-if="!msg.caption" class="absolute bottom-2 right-2 inline-flex items-center space-x-1 bg-black/55 backdrop-blur-sm rounded-full px-2 py-0.5">
                                        <span class="text-[10px] text-white/95">{{ formatTime(msg.created_at) }}</span>
                                        <MessageStatus v-if="isOutgoing(msg)" :status="msg.status" :reason="msg.status_reason" size="sm" on-dark />
                                    </div>
                                </div>
                                <!-- Imagen no disponible o error de carga -->
                                <div v-else class="flex items-center gap-2.5 px-3 py-3 min-w-[180px]">
                                    <div class="w-9 h-9 rounded-lg bg-gray-200 flex items-center justify-center shrink-0">
                                        <svg class="w-5 h-5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" /></svg>
                                    </div>
                                    <p class="text-sm text-gray-400 italic">Imagen no disponible</p>
                                </div>
                                <!-- Caption -->
                                <div v-if="msg.caption" class="px-3 pb-1.5 pt-0.5">
                                    <p class="text-sm text-gray-900 whitespace-pre-wrap break-words"><LinkedText :text="msg.caption" /></p>
                                    <div class="flex items-center justify-end space-x-1 mt-0.5">
                                        <span class="text-[10px] text-gray-500">{{ formatTime(msg.created_at) }}</span>
                                        <MessageStatus v-if="isOutgoing(msg)" :status="msg.status" :reason="msg.status_reason" />
                                    </div>
                                </div>
                                <!-- Hora sola cuando no hay caption y la imagen falló -->
                                <div v-else-if="!msg.media_url || imgErrors[msg.id]" class="flex items-center justify-end gap-1 px-3 pb-1.5">
                                    <span class="text-[10px] text-gray-500">{{ formatTime(msg.created_at) }}</span>
                                    <MessageStatus v-if="isOutgoing(msg)" :status="msg.status" :reason="msg.status_reason" />
                                </div>
                                <!-- Comprobante de pago: leerlo con IA, o en qué va -->
                                <div v-if="msg.receipt || canReadReceipt(msg)" class="px-3 pb-2">
                                    <component :is="isAdmin ? Link : 'span'" v-if="msg.receipt" :href="isAdmin ? route('payments.index') : undefined"
                                               class="inline-flex items-center gap-1 rounded-full bg-fuchsia-50 px-2 py-0.5 text-[11px] font-medium text-fuchsia-700">
                                        🧾 Comprobante #{{ msg.receipt.id }} · {{ RECEIPT_STATUS[msg.receipt.status] ?? msg.receipt.status }}
                                    </component>
                                    <button v-else type="button" :disabled="readingReceipt[msg.id]" @click="readReceipt(msg)"
                                            class="inline-flex items-center gap-1 rounded-full border border-fuchsia-200 px-2.5 py-0.5 text-[11px] font-medium text-fuchsia-700 hover:bg-fuchsia-50 disabled:opacity-50">
                                        🧾 {{ readingReceipt[msg.id] ? 'Enviando…' : 'Leer comprobante' }}
                                    </button>
                                </div>
                            </div>

                            <!-- ─── Video ──────────────────────────────────────────── -->
                            <div
                                v-else-if="msg.type === 'video'"
                                class="max-w-[88%] sm:max-w-[75%] rounded-2xl shadow-sm overflow-hidden"
                                :class="isOutgoing(msg) ? 'bg-[#d9fdd3] rounded-tr-sm' : 'bg-white rounded-tl-sm'"
                            >
                                <p v-if="isOutgoing(msg) && msg.sender_name" class="px-3 pt-1.5 text-[11px] font-semibold text-emerald-600">
                                    {{ msg.sender_name }}
                                </p>
                                <!-- Video disponible: reproductor nativo inline (soporta seek vía Range,
                                     ver MediaController@serve) en vez de solo un link de descarga. -->
                                <div v-if="msg.media_url" class="relative p-1">
                                    <video
                                        :src="msg.media_url"
                                        controls
                                        preload="metadata"
                                        class="max-w-full max-h-80 rounded-xl block bg-black w-full"
                                    >
                                        <a :href="msg.media_url" target="_blank" rel="noopener noreferrer">Descargar video</a>
                                    </video>
                                    <button
                                        type="button"
                                        @click="openMediaViewer(msg, 'video')"
                                        class="absolute top-3 right-3 p-1.5 rounded-full bg-black/50 hover:bg-black/70 text-white transition"
                                        title="Ver en grande"
                                    >
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15m11.25 5.25h-4.5m4.5 0v-4.5m0 4.5L15 15"/></svg>
                                    </button>
                                </div>
                                <!-- Video no descargado (p. ej. tenant con descarga de video desactivada
                                     por tamaño) o falló la descarga desde WhatsApp -->
                                <div v-else class="flex items-center gap-2.5 px-3 py-2.5 min-w-[200px]">
                                    <div class="w-10 h-10 rounded-full bg-gray-200 flex items-center justify-center shrink-0">
                                        <svg class="w-5 h-5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5l4.72-4.72a.75.75 0 011.28.53v11.38a.75.75 0 01-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 002.25-2.25v-9a2.25 2.25 0 00-2.25-2.25h-9A2.25 2.25 0 002.25 7.5v9a2.25 2.25 0 002.25 2.25z" /></svg>
                                    </div>
                                    <p class="text-sm text-gray-400 italic">Video no disponible</p>
                                </div>
                                <div v-if="msg.caption" class="px-3 pt-0.5 pb-1">
                                    <p class="text-sm text-gray-900 whitespace-pre-wrap break-words"><LinkedText :text="msg.caption" /></p>
                                </div>
                                <div class="flex items-center justify-end gap-1 px-3 pb-1.5">
                                    <span class="text-[10px] text-gray-500">{{ formatTime(msg.created_at) }}</span>
                                    <MessageStatus v-if="isOutgoing(msg)" :status="msg.status" :reason="msg.status_reason" />
                                </div>
                            </div>

                            <!-- ─── Audio / Documento / Texto ──────────────────────── -->
                            <div
                                v-else
                                class="max-w-[88%] sm:max-w-[75%] rounded-2xl shadow-sm overflow-hidden"
                                :class="isOutgoing(msg) ? 'bg-[#d9fdd3] rounded-tr-sm' : 'bg-white rounded-tl-sm'"
                            >
                                <!-- Nombre del asesor que envió (solo mensajes salientes) -->
                                <p v-if="isOutgoing(msg) && msg.sender_name" class="px-4 pt-1.5 text-[11px] font-semibold text-emerald-600">
                                    {{ msg.sender_name }}
                                </p>

                                <template v-if="msg.type === 'audio'">
                                    <!-- Hidden native audio element -->
                                    <audio
                                        v-if="msg.media_url"
                                        :id="'audio-' + msg.id"
                                        :src="msg.media_url"
                                        preload="metadata"
                                        class="hidden"
                                        @play="onAudioPlay(msg.id)"
                                        @pause="onAudioPause(msg.id)"
                                        @ended="onAudioEnded(msg.id)"
                                        @error="onAudioError(msg.id)"
                                        @timeupdate="onAudioTimeUpdate(msg.id)"
                                        @loadedmetadata="onAudioMetadata(msg.id)"
                                    >
                                        <source :src="msg.media_url" :type="normalizeAudioMime(msg.media_mime)" />
                                    </audio>
                                    <div class="flex items-center gap-2.5 px-3 py-2.5 min-w-[220px]">
                                        <!-- Play / Pause button -->
                                        <button
                                            v-if="msg.media_url && !audioState(msg.id).error"
                                            @click="toggleAudio(msg.id)"
                                            class="w-10 h-10 rounded-full flex items-center justify-center shrink-0 transition"
                                            :class="isOutgoing(msg) ? 'bg-green-500 hover:bg-green-600' : 'bg-accent hover:bg-accent-hover'"
                                        >
                                            <svg v-if="!audioState(msg.id).playing" class="w-5 h-5 text-white ml-0.5" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                                            <svg v-else class="w-4 h-4 text-white" fill="currentColor" viewBox="0 0 24 24"><path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z"/></svg>
                                        </button>
                                        <!-- Error: fallback download link -->
                                        <a v-else-if="msg.media_url" :href="msg.media_url" target="_blank" rel="noopener noreferrer"
                                           class="w-10 h-10 rounded-full flex items-center justify-center shrink-0 bg-gray-300 hover:bg-gray-400 transition"
                                           title="Descargar audio">
                                            <svg class="w-5 h-5 text-gray-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3"/></svg>
                                        </a>
                                        <!-- No media available -->
                                        <div v-else class="w-10 h-10 rounded-full flex items-center justify-center shrink-0 bg-gray-300">
                                            <svg class="w-5 h-5 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z"/></svg>
                                        </div>

                                        <!-- Progress + time -->
                                        <div class="flex-1 min-w-0">
                                            <!-- Barra clicable para adelantar/retroceder (seek) -->
                                            <div class="relative h-3 flex items-center cursor-pointer" @click="seekAudio(msg.id, $event)">
                                                <div class="relative w-full h-1.5 rounded-full overflow-hidden" :class="isOutgoing(msg) ? 'bg-green-200' : 'bg-gray-200'">
                                                    <div
                                                        class="absolute inset-y-0 left-0 rounded-full transition-all duration-100"
                                                        :class="isOutgoing(msg) ? 'bg-green-600' : 'bg-accent'"
                                                        :style="{ width: audioProgress(msg.id) + '%' }"
                                                    />
                                                </div>
                                            </div>
                                            <p class="text-[10px] mt-1" :class="isOutgoing(msg) ? 'text-green-700' : 'text-gray-500'">
                                                <span v-if="audioState(msg.id).error && msg.media_url">
                                                    <a :href="msg.media_url" target="_blank" class="underline hover:text-accent">Descargar audio</a>
                                                </span>
                                                <span v-else-if="audioState(msg.id).error">No disponible</span>
                                                <span v-else-if="audioState(msg.id).currentTime">{{ fmtAudioTime(audioState(msg.id).currentTime) }} / {{ fmtAudioTime(audioState(msg.id).duration) }}</span>
                                                <span v-else>{{ fmtAudioTime(audioState(msg.id).duration) || '...' }}</span>
                                            </p>
                                        </div>

                                        <!-- Velocidad de reproducción (x1 / x1.5 / x2) -->
                                        <button
                                            v-if="msg.media_url && !audioState(msg.id).error"
                                            type="button"
                                            @click="cyclePlaybackRate"
                                            class="shrink-0 text-[11px] font-semibold px-1.5 py-0.5 rounded-md tabular-nums transition"
                                            :class="isOutgoing(msg) ? 'text-green-700 hover:bg-green-200/70' : 'text-gray-500 hover:bg-gray-200'"
                                            title="Velocidad de reproducción"
                                        >{{ playbackRate }}×</button>

                                        <!-- Mic icon / Download icon when error -->
                                        <a v-if="audioState(msg.id).error && msg.media_url" :href="msg.media_url" target="_blank" rel="noopener noreferrer"
                                           class="shrink-0 p-1 rounded-full hover:bg-black/5 transition" title="Descargar">
                                            <svg class="w-4 h-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3"/></svg>
                                        </a>
                                        <svg v-else class="w-4 h-4 shrink-0" :class="isOutgoing(msg) ? 'text-green-600' : 'text-gray-400'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 18.75a6 6 0 006-6v-1.5m-6 7.5a6 6 0 01-6-6v-1.5m6 7.5v3.75m-3.75 0h7.5M12 15.75a3 3 0 01-3-3V4.5a3 3 0 116 0v8.25a3 3 0 01-3 3z"/></svg>
                                    </div>
                                </template>

                                <template v-else-if="msg.type === 'location' && googleMapsUrl(msg.body)">
                                    <a
                                        :href="googleMapsUrl(msg.body)"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="flex items-center gap-2.5 px-3 py-2.5 hover:bg-black/5 transition min-w-[220px]"
                                    >
                                        <div class="w-10 h-10 rounded-full flex items-center justify-center shrink-0"
                                             :class="isOutgoing(msg) ? 'bg-green-500' : 'bg-accent'">
                                            <svg class="w-5 h-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z"/></svg>
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <p class="text-sm font-medium text-gray-900">Ubicación compartida</p>
                                            <p class="text-[10px] text-gray-500 truncate">{{ locationCoords(msg.body) }} · Abrir en Maps</p>
                                        </div>
                                        <svg class="w-4 h-4 text-gray-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25"/></svg>
                                    </a>
                                </template>

                                <template v-else-if="msg.type === 'document'">
                                    <div
                                        v-if="msg.media_url"
                                        role="button"
                                        tabindex="0"
                                        @click="openMediaViewer(msg, 'document')"
                                        @keydown.enter="openMediaViewer(msg, 'document')"
                                        class="flex items-center w-full px-3 py-2.5 gap-2.5 hover:bg-black/5 transition text-left cursor-pointer"
                                    >
                                        <svg class="w-8 h-8 text-gray-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
                                        <div class="min-w-0 flex-1">
                                            <p class="text-sm font-medium text-gray-900 truncate">{{ msg.media_filename || 'Documento' }}</p>
                                            <p class="text-[10px] text-gray-500">Toca para ver</p>
                                        </div>
                                        <a
                                            :href="msg.media_download_url || msg.media_url"
                                            :download="msg.media_filename || true"
                                            @click.stop
                                            class="p-1.5 rounded-full hover:bg-black/10 shrink-0 transition"
                                            title="Descargar"
                                        >
                                            <svg class="w-4 h-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3" /></svg>
                                        </a>
                                    </div>
                                    <div v-else class="flex items-center gap-2.5 px-3 py-2.5">
                                        <svg class="w-8 h-8 text-gray-300 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
                                        <p class="text-sm text-gray-400 italic">Documento no disponible</p>
                                    </div>
                                    <p v-if="msg.caption" class="px-3 pb-1 text-sm text-gray-900 whitespace-pre-wrap break-words"><LinkedText :text="msg.caption" /></p>
                                    <div v-if="msg.receipt || canReadReceipt(msg)" class="px-3 pb-1.5">
                                        <span v-if="msg.receipt" class="inline-flex items-center gap-1 rounded-full bg-fuchsia-50 px-2 py-0.5 text-[11px] font-medium text-fuchsia-700">
                                            🧾 Comprobante #{{ msg.receipt.id }} · {{ RECEIPT_STATUS[msg.receipt.status] ?? msg.receipt.status }}
                                        </span>
                                        <button v-else type="button" :disabled="readingReceipt[msg.id]" @click="readReceipt(msg)"
                                                class="inline-flex items-center gap-1 rounded-full border border-fuchsia-200 px-2.5 py-0.5 text-[11px] font-medium text-fuchsia-700 hover:bg-fuchsia-50 disabled:opacity-50">
                                            🧾 {{ readingReceipt[msg.id] ? 'Enviando…' : 'Mandar a pagos reportados' }}
                                        </button>
                                    </div>
                                </template>

                                <template v-else>
                                    <p class="whitespace-pre-wrap break-words px-4 pt-2"
                                       :class="msg.type === 'unsupported' ? 'text-gray-400 italic text-sm' : 'text-gray-900'">
                                        <LinkedText :text="msg.body" />
                                    </p>
                                </template>

                                <!-- Fallo de entrega: el icono solo no basta. Sin este cartel el
                                     asesor cree que respondió y el cliente cree que lo ignoraron. -->
                                <div v-if="msg.status === 'failed'" class="mx-3 mb-1.5 flex items-start gap-1.5 rounded-lg bg-red-50 border border-red-200 px-2 py-1.5">
                                    <svg class="w-3.5 h-3.5 text-red-500 shrink-0 mt-px" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" />
                                    </svg>
                                    <p class="text-[11px] leading-snug text-red-900">
                                        <strong>No se entregó.</strong>
                                        {{ msg.status_reason || 'El cliente no recibió este mensaje.' }}
                                    </p>
                                </div>

                                <div class="flex items-center justify-end space-x-1 px-3 pb-1.5">
                                    <span class="text-[10px] text-gray-500">{{ formatTime(msg.created_at) }}</span>
                                    <MessageStatus v-if="isOutgoing(msg)" :status="msg.status" :reason="msg.status_reason" />
                                </div>
                            </div>
                        </div>
                        </template>
                    </div>

                    <!-- Banner conversación cerrada (con botón Reabrir) -->
                    <div v-if="activeStatus === 'closed'" class="bg-gray-100 border-t border-gray-200 px-4 py-3 z-10 shrink-0 flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2 text-sm text-gray-700 min-w-0">
                            <svg class="w-4 h-4 text-gray-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/></svg>
                            <span class="truncate">Esta conversación está cerrada. No puedes enviar mensajes hasta reabrirla.</span>
                        </div>
                        <button v-if="canWrite" @click="reopenConversation"
                                class="shrink-0 px-3 py-1.5 bg-accent text-white rounded-lg text-xs font-medium hover:bg-accent-hover transition">
                            Reabrir
                        </button>
                    </div>

                    <!-- Input Area (solo agent/admin pueden escribir) -->
                    <div v-else-if="canWrite" ref="composerRef" class="bg-[#f0f2f5] p-3 z-10 shrink-0">

                        <!-- Vista previa del archivo seleccionado -->
                        <div v-if="selectedFile" class="mb-2 bg-white rounded-xl border border-gray-200 shadow-sm p-3 flex items-center gap-3">
                            <!-- Preview imagen -->
                            <img v-if="filePreviewUrl" :src="filePreviewUrl" class="w-14 h-14 rounded-lg object-cover shrink-0" />
                            <!-- Ícono según tipo (audio / video / documento) -->
                            <div v-else class="w-14 h-14 rounded-lg bg-accent/10 flex items-center justify-center shrink-0">
                                <svg v-if="fileKind(selectedFile) === 'audio'" class="w-7 h-7 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 18.75a6 6 0 006-6v-1.5m-6 7.5a6 6 0 01-6-6v-1.5m6 7.5v3.75m-3.75 0h7.5M12 15.75a3 3 0 01-3-3V4.5a3 3 0 116 0v8.25a3 3 0 01-3 3z"/></svg>
                                <svg v-else-if="fileKind(selectedFile) === 'video'" class="w-7 h-7 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5l4.72-4.72a.75.75 0 011.28.53v11.38a.75.75 0 01-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 002.25-2.25v-9a2.25 2.25 0 00-2.25-2.25h-9A2.25 2.25 0 002.25 7.5v9a2.25 2.25 0 002.25 2.25z"/></svg>
                                <svg v-else class="w-7 h-7 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
                            </div>
                            <div class="flex-1 min-w-0">
                                <p class="text-sm font-medium text-gray-900 truncate">{{ selectedFile.name }}</p>
                                <p class="text-xs text-gray-500">{{ fileKindLabel(selectedFile) }} · {{ selectedFile.size >= 1048576 ? (selectedFile.size / 1048576).toFixed(1) + ' MB' : (selectedFile.size / 1024).toFixed(0) + ' KB' }}</p>
                                <!-- WhatsApp no admite descripción en audios -->
                                <input v-if="!isAudioFile(selectedFile)" v-model="mediaForm.caption" type="text" placeholder="Añadir descripción (opcional)" class="mt-1 w-full text-xs border-0 border-b border-gray-200 bg-transparent focus:ring-0 focus:border-accent px-0 py-0.5" />
                                <p v-if="mediaForm.errors.file" class="mt-1 text-xs text-red-500">{{ mediaForm.errors.file }}</p>
                            </div>
                            <div class="flex items-center gap-1 shrink-0">
                                <button type="button" @click="clearSelectedFile" class="p-1.5 text-gray-400 hover:text-red-500 hover:bg-red-50 rounded-lg transition">
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                </button>
                                <button type="button" @click="submitMedia" :disabled="mediaForm.processing || fileTooBig" class="p-2 bg-accent text-white rounded-lg hover:bg-accent-hover disabled:opacity-50 transition">
                                    <svg v-if="!mediaForm.processing" class="w-4 h-4 rotate-90" fill="currentColor" viewBox="0 0 20 20"><path d="M10.894 2.553a1 1 0 00-1.788 0l-7 14a1 1 0 001.169 1.409l5-1.429A1 1 0 009 15.571V11a1 1 0 112 0v4.571a1 1 0 00.725.962l5 1.428a1 1 0 001.17-1.408l-7-14z"/></svg>
                                    <svg v-else class="animate-spin w-4 h-4" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                                </button>
                            </div>
                        </div>

                        <!-- Error de grabación de micrófono -->
                        <p v-if="recordError" class="mb-2 text-xs text-red-500">{{ recordError }}</p>

                        <!-- ── El servidor no dejó salir el mensaje ────────────────
                             Antes los errores de chat.send no se pintaban en ningún
                             lado: el asesor daba enviar y no pasaba nada. Con el
                             corte de CON-77 eso ya no es aceptable — lo que este
                             ticket vino a arreglar es justamente el envío que falla
                             sin que nadie se entere, y no íbamos a cambiarlo por un
                             fallo silencioso nuestro. -->
                        <div v-if="form.errors.message"
                             class="mb-2 flex flex-col sm:flex-row sm:items-center gap-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2.5">
                            <div class="flex items-start gap-2 flex-1 min-w-0">
                                <svg class="w-4 h-4 text-red-500 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" />
                                </svg>
                                <p class="text-xs text-red-800 leading-snug">{{ form.errors.message }}</p>
                            </div>
                            <button v-if="form.errors.out_of_window" type="button" @click="openTemplatePicker"
                                    class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg bg-amber-600 text-white hover:bg-amber-700 transition">
                                Enviar plantilla
                            </button>
                        </div>

                        <!-- ── Ventana de 24 h ─────────────────────────────────────
                             Cerrada: lo que escriba a mano NO va a llegar. Se lo
                             decimos antes de que lo escriba y le damos la salida. -->
                        <div v-if="!windowOpen && !noteMode"
                             class="mb-2 flex flex-col sm:flex-row sm:items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5">
                            <div class="flex items-start gap-2 flex-1 min-w-0">
                                <svg class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <p class="text-xs text-amber-900 leading-snug">
                                    <strong>Fuera de la ventana de 24 h.</strong>
                                    WhatsApp no entregará un mensaje escrito a mano: llegará como fallido.
                                    Envía una plantilla para reabrir la conversación.
                                </p>
                            </div>
                            <button type="button" @click="openTemplatePicker"
                                    class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg bg-amber-600 text-white hover:bg-amber-700 transition">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" />
                                </svg>
                                Enviar plantilla
                            </button>
                        </div>

                        <!-- Por cerrarse: aviso preventivo -->
                        <div v-else-if="windowClosingSoon && !noteMode"
                             class="mb-2 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2">
                            <svg class="w-4 h-4 text-amber-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            <p class="text-xs text-amber-900">
                                La ventana de 24 h se cierra en <strong>{{ windowLeftLabel }}</strong>.
                                Después solo podrás escribirle con una plantilla.
                            </p>
                        </div>

                        <form @submit.prevent="submit" class="flex items-end space-x-2">
                            <!-- Hidden file input -->
                            <input ref="fileInputRef" type="file" class="hidden" @change="onFileSelected" />

                            <!-- Controles normales (ocultos mientras se graba) -->
                            <template v-if="!recording">
                                <!-- ── Composer angosto: acciones colapsadas en un menú ──────
                                     Con 6 botones sueltos el campo de texto y el botón de
                                     enviar quedaban aplastados contra el borde. -->
                                <div v-if="compactComposer" class="relative shrink-0">
                                    <button type="button" @click="toggleComposerMenu"
                                            class="p-2.5 rounded-lg transition"
                                            :class="noteMode
                                                ? 'text-amber-600 bg-amber-100'
                                                : (showComposerMenu ? 'text-accent bg-white shadow-sm' : 'text-gray-500 hover:text-accent hover:bg-white')"
                                            title="Acciones">
                                        <svg class="w-5 h-5 transition-transform duration-150" :class="showComposerMenu ? 'rotate-45' : ''"
                                             fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                        </svg>
                                    </button>

                                    <!-- Backdrop hermano (no teleportado): mismo motivo que en
                                         el dropdown de respuestas rápidas — el composer crea su
                                         propio stacking context con z-10. -->
                                    <div v-if="showComposerMenu" class="fixed inset-0 z-[19]" @click="closeComposerMenu"></div>

                                    <div v-if="showComposerMenu"
                                         class="absolute bottom-12 left-0 w-64 max-w-[calc(100vw-2rem)] bg-white rounded-xl shadow-xl border border-gray-200 z-20 overflow-hidden animate-scale-in">
                                        <!-- Acciones -->
                                        <div v-if="composerMenuView === 'root'" class="p-1.5">
                                            <button type="button" @click="runFromComposerMenu(() => openFileInput('image/jpeg,image/jpg,image/png,image/webp'))"
                                                    class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-gray-50 transition text-left">
                                                <svg class="w-5 h-5 text-blue-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                                                <span class="text-sm text-gray-700">Imagen</span>
                                            </button>
                                            <button type="button" @click="runFromComposerMenu(() => openFileInput(DOC_ACCEPT))"
                                                    class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-gray-50 transition text-left">
                                                <svg class="w-5 h-5 text-accent shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
                                                <span class="text-sm text-gray-700">Documento</span>
                                            </button>
                                            <button type="button" @click="runFromComposerMenu(() => openFileInput('audio/ogg,audio/mpeg,audio/mp4,audio/aac,audio/amr,audio/*'))"
                                                    class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-gray-50 transition text-left">
                                                <svg class="w-5 h-5 text-green-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 7.5L12 3m0 0L7.5 7.5M12 3v13.5"/></svg>
                                                <span class="text-sm text-gray-700">Subir audio</span>
                                            </button>
                                            <button type="button" @click="runFromComposerMenu(startRecording)"
                                                    class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-gray-50 transition text-left">
                                                <svg class="w-5 h-5 text-red-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 18.75a6 6 0 006-6v-1.5m-6 7.5a6 6 0 01-6-6v-1.5m6 7.5v3.75m-3.75 0h7.5M12 15.75a3 3 0 01-3-3V4.5a3 3 0 116 0v8.25a3 3 0 01-3 3z"/></svg>
                                                <span class="text-sm text-gray-700">Grabar audio</span>
                                            </button>
                                            <button v-if="quickReplies.length" type="button" @click="composerMenuView = 'quick'"
                                                    class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-gray-50 transition text-left">
                                                <svg class="w-5 h-5 text-accent shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z"/></svg>
                                                <span class="text-sm text-gray-700 flex-1">Respuestas rápidas</span>
                                                <svg class="w-4 h-4 text-gray-300 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5"/></svg>
                                            </button>
                                            <button type="button" @click="runFromComposerMenu(() => noteMode = !noteMode)"
                                                    class="w-full flex items-center gap-3 px-3 py-2.5 rounded-lg transition text-left"
                                                    :class="noteMode ? 'bg-amber-50 hover:bg-amber-100' : 'hover:bg-gray-50'">
                                                <svg class="w-5 h-5 text-amber-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z"/></svg>
                                                <span class="text-sm" :class="noteMode ? 'text-amber-700 font-medium' : 'text-gray-700'">
                                                    {{ noteMode ? 'Volver al chat' : 'Nota interna' }}
                                                </span>
                                            </button>
                                        </div>

                                        <!-- Respuestas rápidas (segundo nivel del mismo menú) -->
                                        <div v-else class="max-h-64 overflow-y-auto">
                                            <div class="sticky top-0 bg-white flex items-center gap-2 px-2 py-2 border-b border-gray-100">
                                                <button type="button" @click="composerMenuView = 'root'" class="p-1 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition">
                                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5"/></svg>
                                                </button>
                                                <span class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Respuestas rápidas</span>
                                            </div>
                                            <div class="p-1.5">
                                                <button v-for="qr in quickReplies" :key="qr.id" type="button" @click="useQuickReply(qr)"
                                                        class="w-full text-left p-3 rounded-lg hover:bg-gray-50 transition">
                                                    <p class="text-sm font-medium text-gray-900">{{ qr.title }}</p>
                                                    <p class="text-xs text-gray-500 truncate">{{ qr.body }}</p>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Botón Imagen (directo, sin dropdown) -->
                                <button v-if="!compactComposer" type="button" @click="openFileInput('image/jpeg,image/jpg,image/png,image/webp')"
                                        class="p-2.5 text-gray-500 hover:text-blue-500 transition rounded-lg hover:bg-blue-50 group relative"
                                        title="Enviar imagen">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/></svg>
                                    <span class="absolute -top-8 left-1/2 -translate-x-1/2 bg-gray-800 text-white text-[10px] px-2 py-0.5 rounded-md whitespace-nowrap opacity-0 group-hover:opacity-100 transition pointer-events-none">Imagen</span>
                                </button>

                                <!-- Botón Documento (PDF, Word, Excel, PowerPoint, TXT, CSV) -->
                                <button v-if="!compactComposer" type="button" @click="openFileInput(DOC_ACCEPT)"
                                        class="p-2.5 text-gray-500 hover:text-accent transition rounded-lg hover:bg-white group relative"
                                        title="Enviar documento">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
                                    <span class="absolute -top-8 left-1/2 -translate-x-1/2 bg-gray-800 text-white text-[10px] px-2 py-0.5 rounded-md whitespace-nowrap opacity-0 group-hover:opacity-100 transition pointer-events-none">Documento</span>
                                </button>

                                <!-- Botón Audio (subir archivo) -->
                                <button v-if="!compactComposer" type="button" @click="openFileInput('audio/ogg,audio/mpeg,audio/mp4,audio/aac,audio/amr,audio/*')"
                                        class="p-2.5 text-gray-500 hover:text-green-500 transition rounded-lg hover:bg-green-50 group relative"
                                        title="Subir audio">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 7.5L12 3m0 0L7.5 7.5M12 3v13.5"/></svg>
                                    <span class="absolute -top-8 left-1/2 -translate-x-1/2 bg-gray-800 text-white text-[10px] px-2 py-0.5 rounded-md whitespace-nowrap opacity-0 group-hover:opacity-100 transition pointer-events-none">Subir audio</span>
                                </button>

                                <!-- Botón Grabar audio -->
                                <button v-if="!compactComposer" type="button" @click="startRecording"
                                        class="p-2.5 text-gray-500 hover:text-red-500 transition rounded-lg hover:bg-red-50 group relative"
                                        title="Grabar audio">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 18.75a6 6 0 006-6v-1.5m-6 7.5a6 6 0 01-6-6v-1.5m6 7.5v3.75m-3.75 0h7.5M12 15.75a3 3 0 01-3-3V4.5a3 3 0 116 0v8.25a3 3 0 01-3 3z"/></svg>
                                    <span class="absolute -top-8 left-1/2 -translate-x-1/2 bg-gray-800 text-white text-[10px] px-2 py-0.5 rounded-md whitespace-nowrap opacity-0 group-hover:opacity-100 transition pointer-events-none">Grabar audio</span>
                                </button>

                                <!-- Quick replies button -->
                                <div v-if="!compactComposer" class="relative">
                                    <button type="button" @click="showQuickReplies = !showQuickReplies" class="p-2.5 text-gray-500 hover:text-accent transition rounded-lg hover:bg-white group relative">
                                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z" /></svg>
                                        <span class="absolute -top-8 left-1/2 -translate-x-1/2 bg-gray-800 text-white text-[10px] px-2 py-0.5 rounded-md whitespace-nowrap opacity-0 group-hover:opacity-100 transition pointer-events-none">Respuestas rápidas</span>
                                    </button>
                                    <!-- Backdrop para cerrar al hacer click fuera.
                                         NO teleportar a body: el composer tiene z-10 y crea su
                                         propio stacking context (es flex item con shrink-0), así que
                                         un backdrop teleportado a la raíz (z-19) quedaría POR ENCIMA
                                         del dropdown (z-20 atrapado dentro del z-10), interceptando el
                                         click → el menú se cerraba sin enviar la respuesta rápida.
                                         Como hermano del dropdown, z-20 > z-19 y el click llega al botón. -->
                                    <div v-if="showQuickReplies && quickReplies.length" class="fixed inset-0 z-[19]" @click="showQuickReplies = false"></div>
                                    <!-- Quick replies dropdown -->
                                    <div v-if="showQuickReplies && quickReplies.length" class="absolute bottom-12 left-0 w-[calc(100vw-2rem)] sm:w-72 max-w-xs bg-white rounded-xl shadow-xl border border-gray-200 max-h-60 overflow-y-auto z-20 animate-scale-in">
                                        <div class="p-2">
                                            <button v-for="qr in quickReplies" :key="qr.id" type="button" @click="useQuickReply(qr)" class="w-full text-left p-3 rounded-lg hover:bg-gray-50 transition">
                                                <p class="text-sm font-medium text-gray-900">{{ qr.title }}</p>
                                                <p class="text-xs text-gray-500 truncate">{{ qr.body }}</p>
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <!-- Toggle: nota interna -->
                                <button v-if="!compactComposer" type="button" @click="noteMode = !noteMode"
                                        class="p-2.5 rounded-lg transition group relative shrink-0"
                                        :class="noteMode ? 'text-amber-600 bg-amber-100' : 'text-gray-500 hover:text-amber-500 hover:bg-amber-50'"
                                        :title="noteMode ? 'Modo nota interna activo (clic para volver a chat)' : 'Escribir nota interna'">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z" /></svg>
                                    <span class="absolute -top-8 left-1/2 -translate-x-1/2 bg-gray-800 text-white text-[10px] px-2 py-0.5 rounded-md whitespace-nowrap opacity-0 group-hover:opacity-100 transition pointer-events-none">Nota interna</span>
                                </button>

                                <div class="flex-1 min-w-0 rounded-xl flex items-center shadow-sm border focus-within:ring-2 transition"
                                     :class="noteMode ? 'bg-amber-50 border-amber-200 focus-within:ring-amber-300/40' : 'bg-white border-gray-100 focus-within:ring-accent/30'">
                                    <textarea v-model="form.message" rows="1"
                                              :placeholder="noteMode ? 'Nota interna (solo el equipo la verá)…' : 'Escribe un mensaje'"
                                              class="w-full border-none focus:ring-0 rounded-xl resize-none py-3 px-4 text-sm max-h-32 bg-transparent"
                                              @paste="onPaste"
                                              @keydown.enter.exact.prevent="submit"></textarea>
                                </div>
                                <button type="submit" :disabled="(noteMode ? noteSending : form.processing) || !form.message"
                                        class="p-3 text-white rounded-xl disabled:opacity-50 transition shadow-sm flex items-center justify-center h-11 w-11"
                                        :class="noteMode ? 'bg-amber-500 hover:bg-amber-600' : 'bg-accent hover:bg-accent-hover'"
                                        :title="noteMode ? 'Guardar nota interna' : 'Enviar mensaje'">
                                    <svg v-if="noteMode ? noteSending : form.processing" class="animate-spin w-5 h-5" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                                    <svg v-else-if="noteMode" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z" /></svg>
                                    <svg v-else class="w-5 h-5 rotate-90" fill="currentColor" viewBox="0 0 20 20"><path d="M10.894 2.553a1 1 0 00-1.788 0l-7 14a1 1 0 001.169 1.409l5-1.429A1 1 0 009 15.571V11a1 1 0 112 0v4.571a1 1 0 00.725.962l5 1.428a1 1 0 001.17-1.408l-7-14z" /></svg>
                                </button>
                            </template>

                            <!-- Barra de grabación de audio -->
                            <div v-else class="flex-1 flex items-center gap-3 bg-white rounded-xl shadow-sm border border-red-200 px-4 py-2.5">
                                <span class="relative flex h-3 w-3 shrink-0">
                                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                                    <span class="relative inline-flex rounded-full h-3 w-3 bg-red-500"></span>
                                </span>
                                <span class="text-sm font-medium text-gray-700 tabular-nums">{{ fmtRecordTime(recordingTime) }}</span>
                                <span class="text-xs text-gray-400 hidden sm:inline">Grabando…</span>
                                <!-- Medidor de nivel de micrófono en vivo: si la barra no se
                                     mueve al hablar, el mic no capta y la nota saldría muda. -->
                                <div class="flex-1 flex items-center min-w-0">
                                    <div class="flex-1 h-2 bg-gray-100 rounded-full overflow-hidden">
                                        <div class="h-full rounded-full transition-[width] duration-75"
                                             :class="micLevel < 6 ? 'bg-gray-300' : (micLevel < 55 ? 'bg-green-400' : 'bg-green-500')"
                                             :style="{ width: Math.max(2, micLevel) + '%' }"></div>
                                    </div>
                                </div>
                                <button type="button" @click="cancelRecording" class="p-2 text-gray-400 hover:text-red-500 hover:bg-red-50 rounded-lg transition" title="Cancelar grabación">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                </button>
                                <button type="button" @click="stopRecording" class="p-2.5 bg-accent text-white rounded-lg hover:bg-accent-hover transition shadow-sm" title="Detener y revisar">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/></svg>
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- Solo lectura: los viewers no pueden enviar mensajes -->
                    <div v-else class="bg-[#f0f2f5] px-4 py-3.5 z-10 shrink-0 flex items-center justify-center gap-2 text-xs text-gray-500 border-t border-gray-200">
                        <svg class="w-4 h-4 text-gray-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/></svg>
                        <span>Tienes acceso de <strong class="font-semibold">solo lectura</strong>. No puedes enviar mensajes ni notas.</span>
                    </div>
                </template>

                <div v-else class="flex-1 flex flex-col items-center justify-center text-center p-8 bg-white/50">
                    <div class="w-24 h-24 mb-6 rounded-full bg-accent/10 flex items-center justify-center">
                        <svg class="w-12 h-12 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1"><path stroke-linecap="round" stroke-linejoin="round" d="M20.25 8.511c.884.284 1.5 1.128 1.5 2.097v4.286c0 1.136-.847 2.1-1.98 2.193-.34.027-.68.052-1.02.072v3.091l-3-3c-1.354 0-2.694-.055-4.02-.163a2.115 2.115 0 01-.825-.242m9.345-8.334a2.126 2.126 0 00-.476-.095 48.64 48.64 0 00-8.048 0c-1.131.094-1.976 1.057-1.976 2.192v4.286c0 .837.46 1.58 1.155 1.951m9.345-8.334V6.637c0-1.621-1.152-3.026-2.76-3.235A48.455 48.455 0 0011.25 3c-2.115 0-4.198.137-6.24.402-1.608.209-2.76 1.614-2.76 3.235v6.226c0 1.621 1.152 3.026 2.76 3.235.577.075 1.157.14 1.74.194V21l4.155-4.155" /></svg>
                    </div>
                    <h2 class="text-2xl font-light text-gray-600 mb-2">Converza Chat</h2>
                    <p class="text-gray-400 max-w-md text-sm">Selecciona una conversación o inicia un nuevo chat</p>
                </div>
            </div>

            <!-- ─── Backdrop drawer (solo mobile/tablet) ─────────────────────── -->
            <div
                v-if="activeConversationId && showCustomerPanel"
                class="fixed inset-0 z-40 bg-black/50 lg:hidden"
                @click="showCustomerPanel = false"
            ></div>

            <!-- ─── Customer Sidebar (ISPWatch) ───────────────────────────────── -->
            <!-- En lg+: panel estático al lado del chat.
                 En < lg: drawer overlay desde la derecha. -->
            <aside
                v-if="activeConversationId && showCustomerPanel"
                class="fixed lg:relative inset-y-0 right-0 z-50 lg:z-auto w-[88vw] max-w-sm lg:w-80 xl:w-96 border-l border-gray-200 bg-white flex flex-col shrink-0 shadow-2xl lg:shadow-none animate-slide-in-right lg:animate-none"
            >
                <!-- Header -->
                <div class="p-4 border-b border-gray-100 shrink-0">
                    <div class="flex items-start gap-3">
                        <div class="w-12 h-12 rounded-full bg-gradient-to-br from-accent to-accent-light flex items-center justify-center text-white font-bold shrink-0">
                            {{ (ispwatchCustomer?.name || activeName || '?')[0].toUpperCase() }}
                        </div>
                        <div class="flex-1 min-w-0">
                            <h3 class="text-sm font-semibold text-gray-900 truncate">
                                {{ ispwatchCustomer?.name || activeName }}
                            </h3>
                            <p v-if="!activeSinTelefono" class="text-xs text-gray-500 truncate">{{ formatPhone(activePhone) }}</p>
                            <p v-else class="text-xs text-gray-500 truncate">
                                {{ activeUsername ? '@' + activeUsername : 'Sin número visible' }}
                            </p>
                            <!-- Sin teléfono no se puede cruzar con ispwatch, así que
                                 "No registrado" sería una conclusión falsa: el cliente
                                 puede estar perfectamente registrado. -->
                            <div v-if="activeSinTelefono"
                                 class="mt-2 inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[10px] font-medium bg-sky-100 text-sky-700">
                                <span class="w-1.5 h-1.5 rounded-full bg-sky-500"></span>
                                Ocultó su número en WhatsApp
                            </div>
                            <div v-else class="mt-2 inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[10px] font-medium"
                                 :class="ispwatchCustomer ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'">
                                <span class="w-1.5 h-1.5 rounded-full" :class="ispwatchCustomer ? 'bg-emerald-500' : 'bg-amber-500'"></span>
                                {{ ispwatchCustomer ? 'Cliente ISPWatch' : 'No registrado en ISPWatch' }}
                            </div>
                        </div>
                        <button @click="showCustomerPanel = false" class="p-1 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition" title="Ocultar panel">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>
                </div>

                <!-- Body -->
                <div class="flex-1 overflow-y-auto p-4 space-y-4">
                    <!-- Etiquetas del contacto (asignar/quitar desde el chat) -->
                    <section>
                        <div class="flex items-center justify-between mb-2">
                            <h4 class="text-[10px] font-bold text-gray-500 uppercase tracking-wider">Etiquetas</h4>
                            <div v-if="canWrite && activeContactId" class="relative">
                                <button @click="showLabelPicker = !showLabelPicker"
                                        class="inline-flex items-center gap-1 text-[10px] font-semibold text-accent hover:text-accent-hover">
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                                    Agregar
                                </button>
                                <!-- Dropdown de etiquetas disponibles -->
                                <div v-if="showLabelPicker" class="absolute right-0 top-7 z-30 w-56 max-h-64 overflow-y-auto bg-white rounded-xl shadow-lg border border-gray-100 py-1">
                                    <button v-for="label in availableLabels" :key="label.id" @click="addLabel(label)"
                                            type="button"
                                            class="w-full flex items-center gap-2 px-3 py-1.5 text-xs text-gray-700 hover:bg-gray-50 text-left">
                                        <span class="w-2.5 h-2.5 rounded-full shrink-0" :style="{ backgroundColor: label.color }"></span>
                                        <span class="truncate">{{ label.name }}</span>
                                    </button>
                                    <p v-if="!availableLabels.length" class="px-3 py-2 text-[11px] text-gray-400">
                                        <template v-if="labels.length">Todas asignadas.</template>
                                        <template v-else>No hay etiquetas. Creá algunas en <Link :href="route('labels.index')" class="text-accent underline">Etiquetas</Link>.</template>
                                    </p>
                                </div>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <span v-for="label in assignedLabels" :key="label.id"
                                  class="inline-flex items-center gap-1 pl-2 pr-1 py-0.5 rounded-full text-[10px] font-medium text-white shadow-sm"
                                  :style="{ backgroundColor: label.color }">
                                {{ label.name }}
                                <button v-if="canWrite" @click="removeLabel(label)" type="button" class="hover:bg-black/20 rounded-full p-0.5 transition" title="Quitar etiqueta">
                                    <svg class="w-2.5 h-2.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                                </button>
                            </span>
                            <span v-if="!assignedLabels.length" class="text-[11px] text-gray-400">Sin etiquetas</span>
                        </div>
                    </section>

                    <!-- Caso: cliente encontrado en ispwatch -->
                    <template v-if="ispwatchCustomer">
                        <!-- Servicio -->
                        <section class="bg-gray-50 rounded-xl p-3">
                            <h4 class="text-[10px] font-bold text-gray-500 uppercase tracking-wider mb-2">Servicio</h4>
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-xs text-gray-600">Estado</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold capitalize" :class="serviceStatusClass(ispwatchCustomer.service_status)">
                                    {{ ispwatchCustomer.service_status || 'desconocido' }}
                                </span>
                            </div>
                            <div v-if="ispwatchCustomer.pppoe_username" class="flex items-center justify-between mb-1.5">
                                <span class="text-xs text-gray-600">PPPoE</span>
                                <span class="text-xs font-mono text-gray-900">{{ ispwatchCustomer.pppoe_username }}</span>
                            </div>
                            <div v-if="ispwatchCustomer.ip_user" class="flex items-center justify-between">
                                <span class="text-xs text-gray-600">IP</span>
                                <span class="text-xs font-mono text-gray-900">{{ ispwatchCustomer.ip_user }}</span>
                            </div>
                        </section>

                        <!-- Cuenta -->
                        <section class="bg-gray-50 rounded-xl p-3">
                            <h4 class="text-[10px] font-bold text-gray-500 uppercase tracking-wider mb-2">Cuenta</h4>
                            <div class="flex items-center justify-between">
                                <span class="text-xs text-gray-600">Saldo a favor</span>
                                <span class="text-sm font-semibold" :class="Number(ispwatchCustomer.credit_balance) > 0 ? 'text-emerald-600' : 'text-gray-900'">
                                    {{ formatMoney(ispwatchCustomer.credit_balance) }}
                                </span>
                            </div>
                        </section>

                        <!-- Facturas pendientes -->
                        <section>
                            <div class="flex items-center justify-between mb-2 px-1">
                                <h4 class="text-[10px] font-bold text-gray-500 uppercase tracking-wider">Facturas pendientes</h4>
                                <span v-if="ispwatchInvoices.length" class="text-[10px] font-semibold text-gray-400">{{ ispwatchInvoices.length }}</span>
                            </div>
                            <div v-if="ispwatchInvoices.length" class="space-y-2">
                                <div v-for="inv in ispwatchInvoices" :key="inv.id"
                                     class="bg-white border border-gray-100 rounded-xl p-3 shadow-sm">
                                    <div class="flex items-start justify-between mb-1">
                                        <div class="min-w-0">
                                            <p class="text-xs font-semibold text-gray-900">#{{ inv.number }}</p>
                                            <p class="text-[10px]" :class="isOverdue(inv.due_date) ? 'text-red-600 font-medium' : 'text-gray-500'">
                                                {{ isOverdue(inv.due_date) ? 'Vencida · ' : 'Vence ' }}{{ formatDueDate(inv.due_date) }}
                                            </p>
                                        </div>
                                        <span class="px-1.5 py-0.5 rounded text-[9px] uppercase font-semibold tracking-wide bg-gray-100 text-gray-600">
                                            {{ inv.status }}
                                        </span>
                                    </div>
                                    <div class="flex items-end justify-between pt-1.5 border-t border-gray-50">
                                        <span class="text-[10px] text-gray-400">Saldo</span>
                                        <span class="text-sm font-bold text-red-600">{{ formatMoney(inv.balance_due, inv.currency) }}</span>
                                    </div>
                                </div>
                            </div>
                            <div v-else class="bg-emerald-50 border border-emerald-100 rounded-xl p-3 flex items-center gap-2">
                                <svg class="w-4 h-4 text-emerald-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <p class="text-xs text-emerald-700">Sin facturas pendientes</p>
                            </div>
                        </section>

                        <!-- Contacto -->
                        <section class="bg-gray-50 rounded-xl p-3">
                            <h4 class="text-[10px] font-bold text-gray-500 uppercase tracking-wider mb-2">Contacto</h4>
                            <div v-if="ispwatchCustomer.cedula" class="flex items-center justify-between mb-1.5">
                                <span class="text-xs text-gray-600">Cédula</span>
                                <span class="text-xs text-gray-900">{{ ispwatchCustomer.cedula }}</span>
                            </div>
                            <div v-if="ispwatchCustomer.email" class="flex items-center justify-between mb-1.5">
                                <span class="text-xs text-gray-600">Email</span>
                                <span class="text-xs text-gray-900 truncate ml-2">{{ ispwatchCustomer.email }}</span>
                            </div>
                            <div v-if="ispwatchCustomer.address" class="flex items-start justify-between">
                                <span class="text-xs text-gray-600 shrink-0">Dirección</span>
                                <span class="text-xs text-gray-900 text-right ml-2">{{ ispwatchCustomer.address }}</span>
                            </div>
                        </section>
                    </template>

                    <!-- Caso: prospecto (no en ispwatch) -->
                    <template v-else>
                        <div class="bg-amber-50 border border-amber-100 rounded-xl p-4">
                            <div class="flex items-start gap-2.5">
                                <svg class="w-5 h-5 text-amber-500 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/></svg>
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold text-amber-900">Prospecto</p>
                                    <p class="text-xs text-amber-700 mt-0.5">
                                        Este número no está registrado como cliente en ISPWatch. Mostramos el nombre que el contacto tiene configurado en WhatsApp.
                                    </p>
                                </div>
                            </div>
                        </div>
                        <div class="text-center py-6 text-gray-400">
                            <svg class="w-10 h-10 mx-auto mb-2 text-gray-300" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z"/></svg>
                            <p class="text-xs">Sin servicio activo, facturas ni datos de cuenta.</p>
                        </div>
                    </template>
                </div>
            </aside>

        </div>

        <!-- ═══════════════ Modal: Cerrar conversación ═══════════════ -->
        <!-- ── Selector de plantilla ───────────────────────────────────────── -->
        <Teleport to="body">
            <div v-if="showTemplatePicker" class="fixed inset-0 z-[60] flex items-center justify-center p-4">
                <div class="fixed inset-0 bg-black/50" @click="showTemplatePicker = false"></div>
                <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-2xl animate-scale-in flex flex-col max-h-[85vh]">
                    <div class="p-5 border-b border-gray-100">
                        <h3 class="text-lg font-bold text-gray-900">Enviar plantilla</h3>
                        <p class="text-xs text-gray-500 mt-0.5">
                            Para {{ activeName }}. Las variables se rellenan solas con los datos del cliente.
                        </p>
                        <input
                            v-model="templateSearch"
                            type="search"
                            placeholder="Buscar plantilla…"
                            class="mt-3 w-full text-sm border border-gray-200 rounded-lg px-3 py-2 focus:ring-1 focus:ring-accent focus:border-accent"
                        />
                    </div>

                    <div class="flex-1 overflow-y-auto p-3 space-y-2">
                        <p v-if="!templates.length" class="text-sm text-gray-500 px-2 py-6 text-center">
                            No tienes plantillas aprobadas.
                            <Link :href="route('templates.index')" class="text-accent underline">Sincronízalas desde Meta</Link>.
                        </p>
                        <p v-else-if="!filteredTemplates.length" class="text-sm text-gray-500 px-2 py-6 text-center">
                            Ninguna plantilla coincide con "{{ templateSearch }}".
                        </p>
                        <button
                            v-for="t in filteredTemplates"
                            :key="t.id"
                            type="button"
                            :disabled="!t.sendable"
                            @click="selectedTemplateId = t.id"
                            class="w-full text-left rounded-xl border p-3 transition"
                            :class="!t.sendable
                                ? 'border-gray-200 bg-gray-50 opacity-60 cursor-not-allowed'
                                : (selectedTemplateId === t.id
                                    ? 'border-accent bg-accent/5 ring-1 ring-accent/30'
                                    : 'border-gray-200 hover:border-gray-300 hover:bg-gray-50')"
                        >
                            <div class="flex items-center justify-between gap-2 mb-1">
                                <span class="text-sm font-semibold text-gray-900 truncate">{{ t.name }}</span>
                                <span class="text-[10px] uppercase tracking-wide text-gray-400 shrink-0">{{ t.language }}</span>
                            </div>
                            <p class="text-xs text-gray-600 whitespace-pre-wrap line-clamp-4">{{ t.body }}</p>
                            <p v-if="t.sendable && t.variables.length" class="mt-1.5 text-[11px] text-gray-400">
                                Se rellenan solas: {{ t.variables.join(', ') }}
                            </p>
                            <!-- Enviarla dejaría los huecos vacíos en el mensaje del cliente. -->
                            <p v-if="!t.sendable" class="mt-1.5 text-[11px] text-amber-700">
                                No disponible aquí. {{ t.reason }}
                            </p>
                        </button>
                    </div>

                    <div class="p-4 border-t border-gray-100 flex items-center justify-end gap-2">
                        <p v-if="templateError" class="text-xs text-red-500 mr-auto">
                            {{ templateError }}
                        </p>
                        <button type="button" @click="showTemplatePicker = false"
                                class="px-4 py-2 text-sm text-gray-600 hover:bg-gray-100 rounded-lg transition">
                            Cancelar
                        </button>
                        <button type="button" @click="sendTemplate"
                                :disabled="!selectedTemplate || templateForm.processing"
                                class="px-4 py-2 text-sm font-semibold text-white bg-accent hover:bg-accent-hover rounded-lg disabled:opacity-50 transition">
                            {{ templateForm.processing ? 'Enviando…' : 'Enviar' }}
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ── Fuera de la ventana de 24 h: confirmar antes de enviar ────────── -->
        <!-- El aviso al lado del campo de texto no alcanzaba: 783 mensajes
             perdidos en 30 días hacia 564 clientes. Esto se cruza en el camino y
             hay que leerlo para pasar. No bloquea —la ventana es inferida de
             nuestros registros y Meta es la autoridad— pero deja de ser algo que
             se pueda hacer sin enterarse. CON-75. -->
        <Teleport to="body">
            <div v-if="showOutOfWindowModal" class="fixed inset-0 z-[70] flex items-center justify-center p-4">
                <div class="fixed inset-0 bg-black/50" @click="showOutOfWindowModal = false"></div>
                <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-md animate-scale-in">
                    <div class="p-6">
                        <div class="flex items-start gap-3 mb-4">
                            <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center shrink-0">
                                <svg class="w-5 h-5 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.008v.008H12v-.008z"/>
                                </svg>
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-lg font-bold text-gray-900">Este mensaje no le va a llegar</h3>
                                <p class="text-xs text-gray-500 truncate">{{ activeName }}</p>
                            </div>
                        </div>

                        <p class="text-sm text-gray-600 mb-3">
                            Pasaron más de <strong>24 horas</strong> desde el último mensaje de este cliente.
                            WhatsApp no entrega texto escrito a mano fuera de esa ventana: el mensaje va a
                            quedar marcado como <strong>fallido</strong> y el cliente <strong>no lo va a recibir</strong>.
                        </p>
                        <p class="text-sm text-gray-600 mb-4">
                            La forma de retomar la conversación es <strong>enviar una plantilla</strong>.
                            Cuando el cliente responda, la ventana se reabre y ya puedes escribirle normal.
                        </p>

                        <div class="p-3 bg-gray-50 border border-gray-200 rounded-lg text-xs text-gray-500">
                            Si crees que el cliente sí te escribió hace poco, puedes enviarlo igual: la ventana
                            la calculamos con los mensajes que tenemos guardados y podría faltarnos alguno.
                        </div>
                    </div>

                    <div class="px-6 pb-6 flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-2">
                        <button type="button" @click="showOutOfWindowModal = false"
                                class="px-4 py-2 text-sm text-gray-600 hover:bg-gray-100 rounded-lg transition">
                            Cancelar
                        </button>
                        <button type="button" @click="confirmOutOfWindowSend"
                                class="px-4 py-2 text-sm text-gray-600 hover:bg-gray-100 rounded-lg transition">
                            Enviar de todas formas
                        </button>
                        <button type="button" @click="templateFromOutOfWindow"
                                class="px-4 py-2.5 text-sm font-semibold text-white bg-accent hover:bg-accent-hover rounded-lg transition">
                            Enviar plantilla
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ── Fuera de la ventana de 24 h: confirmar antes de enviar ────────── -->
        <!-- El aviso al lado del composer no alcanzó: 783 mensajes perdidos en 30
             días (CON-75). Esto obliga a leer antes de gastar el envío. No es un
             bloqueo: "Enviar de todas formas" sigue ahí porque la ventana la
             inferimos de nuestros registros y Meta es la autoridad. -->
        <Teleport to="body">
            <div v-if="showOutOfWindowModal" class="fixed inset-0 z-[70] flex items-center justify-center p-4">
                <div class="fixed inset-0 bg-black/50" @click="showOutOfWindowModal = false"></div>
                <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-md animate-scale-in">
                    <div class="p-6">
                        <div class="flex items-start gap-3 mb-4">
                            <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center shrink-0">
                                <svg class="w-5 h-5 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
                                </svg>
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-lg font-bold text-gray-900">Este mensaje no le va a llegar</h3>
                                <p class="text-xs text-gray-500 truncate">{{ activeName }}</p>
                            </div>
                        </div>

                        <p class="text-sm text-gray-600 mb-3">
                            Pasaron más de <strong>24 horas</strong> desde el último mensaje del cliente.
                            WhatsApp no entrega texto libre fuera de esa ventana: el mensaje va a aparecer
                            en el chat como <strong>fallido</strong> y el cliente <strong>no lo va a recibir</strong>.
                        </p>
                        <p class="text-sm text-gray-600 mb-4">
                            Para que le llegue de verdad hay que enviarle una <strong>plantilla</strong>.
                            Cuando el cliente responda, la ventana se reabre y ya podés escribirle normal.
                        </p>

                        <div class="p-3 bg-gray-50 border border-gray-200 rounded-lg text-xs text-gray-500">
                            ¿Estás seguro de que el cliente te escribió hace poco? Puede que no hayamos
                            registrado su mensaje. En ese caso usá "Enviar de todas formas".
                        </div>
                    </div>

                    <div class="px-6 pb-6 flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-2">
                        <button type="button" @click="showOutOfWindowModal = false"
                                class="px-4 py-2 text-sm text-gray-600 hover:bg-gray-100 rounded-lg transition">
                            Cancelar
                        </button>
                        <button type="button" @click="confirmOutOfWindowSend"
                                class="px-4 py-2 text-sm font-medium text-gray-700 border border-gray-300 hover:bg-gray-50 rounded-lg transition">
                            Enviar de todas formas
                        </button>
                        <button type="button" @click="templateFromOutOfWindow"
                                class="px-4 py-2 text-sm font-semibold text-white bg-accent hover:bg-accent-hover rounded-lg transition">
                            Enviar plantilla
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>

        <Teleport to="body">
            <div v-if="showCloseModal" class="fixed inset-0 z-[60] flex items-center justify-center p-4">
                <div class="fixed inset-0 bg-black/50" @click="showCloseModal = false"></div>
                <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-lg animate-scale-in">
                    <div class="p-6">
                        <div class="flex items-start gap-3 mb-4">
                            <div class="w-10 h-10 rounded-full bg-accent/10 flex items-center justify-center shrink-0">
                                <svg class="w-5 h-5 text-accent" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-lg font-bold text-gray-900">Cerrar conversación</h3>
                                <p class="text-xs text-gray-500 truncate">{{ activeName }}</p>
                            </div>
                        </div>

                        <form @submit.prevent="submitClosing" class="space-y-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Nota de cierre</label>
                                <textarea v-model="closingForm.note" rows="4" placeholder="¿Cómo se resolvió? ¿Qué quedó pendiente?"
                                          class="w-full px-4 py-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-accent/30 focus:border-accent resize-none"
                                          :class="{ 'border-red-400': closingForm.errors.note }"></textarea>
                                <p v-if="closingForm.errors.note" class="text-red-500 text-xs mt-1">{{ closingForm.errors.note }}</p>
                            </div>

                            <div>
                                <p class="text-[10px] text-gray-500 uppercase tracking-wider font-semibold mb-1.5">Plantillas rápidas</p>
                                <div class="flex flex-wrap gap-1.5">
                                    <button v-for="(tpl, i) in closingTemplates" :key="i" type="button" @click="applyClosingTemplate(tpl)"
                                            class="px-2.5 py-1 bg-gray-100 hover:bg-gray-200 rounded-lg text-[11px] text-gray-700 transition">
                                        {{ tpl.slice(0, 40) }}{{ tpl.length > 40 ? '…' : '' }}
                                    </button>
                                </div>
                            </div>

                            <label class="flex items-center cursor-pointer pt-1">
                                <input v-model="closingForm.close_conversation" type="checkbox" class="rounded border-gray-300 text-accent focus:ring-accent/30">
                                <span class="ml-2 text-sm text-gray-700">Cerrar la conversación al guardar</span>
                            </label>
                            <p v-if="!closingForm.close_conversation" class="text-[11px] text-amber-600 -mt-2 ml-6">Sin esto, queda solo como nota interna y la conversación sigue abierta.</p>

                            <div class="flex justify-end gap-3 pt-3 border-t border-gray-50">
                                <button type="button" @click="showCloseModal = false" class="px-4 py-2.5 text-sm text-gray-600 hover:bg-gray-100 rounded-xl transition">Cancelar</button>
                                <button type="submit" :disabled="closingForm.processing || !closingForm.note" class="px-5 py-2.5 bg-accent text-white rounded-xl text-sm font-medium hover:bg-accent-hover transition disabled:opacity-50">
                                    {{ closingForm.processing ? 'Guardando…' : 'Guardar' }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- Delete Confirmation Modal -->
        <Teleport to="body">
            <div v-if="deleteConfirm.show" class="fixed inset-0 z-[70] flex items-center justify-center p-4">
                <div class="fixed inset-0 bg-black/40" @click="deleteConfirm.show = false"></div>
                <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-sm">
                    <div class="p-6">
                        <div class="flex items-center gap-3 mb-3">
                            <div class="w-10 h-10 rounded-full bg-red-100 flex items-center justify-center shrink-0">
                                <svg class="w-5 h-5 text-red-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                </svg>
                            </div>
                            <h3 class="text-base font-semibold text-gray-900">Eliminar conversación</h3>
                        </div>
                        <p class="text-sm text-gray-600 mb-5">
                            ¿Estás seguro de que deseas eliminar la conversación con <strong>{{ deleteConfirm.name }}</strong>? Se eliminarán todos los mensajes y no se puede deshacer.
                        </p>
                        <div class="flex justify-end gap-2">
                            <button @click="deleteConfirm.show = false" class="px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 rounded-lg transition">
                                Cancelar
                            </button>
                            <button @click="executeDelete" class="px-4 py-2 text-sm text-white bg-red-500 hover:bg-red-600 rounded-lg transition">
                                Eliminar
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- New Chat Modal -->
        <Teleport to="body">
            <div v-if="showNewChatModal" class="fixed inset-0 z-[60] flex items-center justify-center p-4">
                <div class="fixed inset-0 bg-black/50" @click="showNewChatModal = false"></div>
                <div class="relative bg-white rounded-2xl shadow-2xl w-full max-w-md animate-scale-in">
                    <div class="p-6">
                        <h3 class="text-lg font-bold text-gray-900" :class="newChatName ? 'mb-1' : 'mb-4'">Nuevo Chat</h3>
                        <p v-if="newChatName" class="text-xs text-gray-500 mb-3">Iniciando conversación con <span class="font-medium text-gray-700">{{ newChatName }}</span> — este contacto aún no tiene mensajes.</p>
                        <form @submit.prevent="startNewChat" class="space-y-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Teléfono</label>
                                <input v-model="newChatForm.phone" type="text" placeholder="573001234567" class="w-full px-4 py-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-accent/30 focus:border-accent">
                                <p class="text-xs text-gray-400 mt-1">Incluye código de país (57 para Colombia)</p>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Mensaje</label>
                                <textarea v-model="newChatForm.message" rows="3" placeholder="Hola..." class="w-full px-4 py-2.5 border border-gray-200 rounded-xl text-sm focus:ring-2 focus:ring-accent/30 focus:border-accent resize-none"></textarea>
                            </div>
                            <!-- Este modal no mostraba NINGÚN error: si el envío se
                                 rechazaba, el asesor daba a Enviar y el modal se
                                 quedaba quieto. Ahora importa más, porque escribirle
                                 por primera vez a alguien que nunca nos escribió está
                                 siempre fuera de ventana y el servidor lo corta. -->
                            <div v-if="newChatForm.errors.message"
                                 class="rounded-xl border border-red-200 bg-red-50 px-3 py-2.5">
                                <p class="text-xs text-red-800 leading-snug">{{ newChatForm.errors.message }}</p>
                                <p v-if="newChatForm.errors.out_of_window" class="text-xs text-red-700/80 mt-1.5">
                                    El chat ya quedó creado en la lista: ábrelo y usa <strong>Enviar plantilla</strong>.
                                </p>
                            </div>

                            <div class="flex justify-end space-x-3 pt-2">
                                <button type="button" @click="showNewChatModal = false" class="px-4 py-2.5 text-sm text-gray-600 hover:bg-gray-100 rounded-xl transition">Cancelar</button>
                                <button type="submit" :disabled="newChatForm.processing" class="px-6 py-2.5 bg-accent text-white rounded-xl text-sm font-medium hover:bg-accent-hover transition disabled:opacity-50">Enviar</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- Resultado de «Leer comprobante» -->
        <Teleport to="body">
            <div v-if="receiptNotice" class="fixed bottom-4 left-1/2 -translate-x-1/2 z-50 max-w-sm w-[calc(100%-2rem)] rounded-xl px-4 py-3 text-sm shadow-lg"
                 :class="receiptNotice.ok ? 'bg-gray-900 text-white' : 'bg-red-600 text-white'">
                {{ receiptNotice.text }}
            </div>
        </Teleport>

        <MediaViewerModal
            :open="mediaViewer.open"
            :type="mediaViewer.type"
            :url="mediaViewer.url"
            :download-url="mediaViewer.downloadUrl"
            :filename="mediaViewer.filename"
            :mime="mediaViewer.mime"
            :caption="mediaViewer.caption"
            :items="mediaViewer.items"
            :index="mediaViewer.index"
            @close="mediaViewer.open = false"
            @navigate="onGalleryNavigate"
        />
    </AppLayout>
</template>
