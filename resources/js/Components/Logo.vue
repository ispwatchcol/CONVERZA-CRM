<script setup>
import { computed, useId } from 'vue';

// Símbolo de Converza: dos burbujas en diálogo. La de atrás (azul, el color de
// ispwatch) es el ISP; la de adelante (cian → verde) es su cliente.
// Originales en public/brand/; favicon e íconos de la PWA en public/ y public/icons/.
const props = defineProps({
    size: { type: String, default: 'md' }, // sm | md | lg
});

// Alto en px; el ancho sale de la proporción del dibujo (992 × 713.3).
const HEIGHTS = { sm: 32, md: 36, lg: 40 };
const height = computed(() => HEIGHTS[props.size] ?? HEIGHTS.md);
const width = computed(() => Math.round((height.value * 992) / 713.3));

// Ids propios por instancia: el login monta dos logos y uno de los dos queda
// dentro de un contenedor con display:none según el ancho de pantalla. Si
// compartieran ids, el navegador resolvería el degradado contra el oculto y el
// visible se pintaría vacío.
const id = useId();

const BACK = 'M196 0H488A196 180 0 0 1 684 180V290A196 180 0 0 1 488 470H185L79 537.8A30 30 0 0 1 34.8 501.7L64.9 423.8A196 180 0 0 1 0 290V180A196 180 0 0 1 196 0Z';
const FRONT = 'M476 153H796A196 180 0 0 1 992 333V439A196 180 0 0 1 916.7 580.8L945.7 667.2A35 35 0 0 1 893.4 707.6L758 619H476A196 180 0 0 1 280 439V333A196 180 0 0 1 476 153Z';
</script>

<template>
    <svg
        :width="width"
        :height="height"
        viewBox="0 0 992 713.3"
        class="shrink-0"
        aria-hidden="true"
    >
        <defs>
            <linearGradient :id="`${id}-b`" x1="0" y1="0" x2="337" y2="371" gradientUnits="userSpaceOnUse">
                <stop offset="0" stop-color="#0050FF" />
                <stop offset="1" stop-color="#00D6FB" />
            </linearGradient>
            <linearGradient :id="`${id}-f`" x1="351" y1="182" x2="1000" y2="448" gradientUnits="userSpaceOnUse">
                <stop offset="0" stop-color="#00DDF5" />
                <stop offset="1" stop-color="#00B98B" />
            </linearGradient>
            <linearGradient :id="`${id}-g0`" x1="54.3" y1="188.8" x2="218.2" y2="55.6" gradientUnits="userSpaceOnUse">
                <stop offset="0" stop-color="#fff" stop-opacity=".08" />
                <stop offset=".6" stop-color="#fff" stop-opacity=".42" />
                <stop offset="1" stop-color="#fff" stop-opacity=".28" />
            </linearGradient>
            <linearGradient :id="`${id}-g1`" x1="334.3" y1="341.8" x2="498.2" y2="208.6" gradientUnits="userSpaceOnUse">
                <stop offset="0" stop-color="#fff" stop-opacity=".08" />
                <stop offset=".6" stop-color="#fff" stop-opacity=".42" />
                <stop offset="1" stop-color="#fff" stop-opacity=".28" />
            </linearGradient>
            <!-- Separación entre burbujas: se recorta de la de atrás, así se ve el fondo. -->
            <mask :id="`${id}-gap`" maskUnits="userSpaceOnUse" x="-60" y="-60" width="1112" height="833.3">
                <rect x="-60" y="-60" width="1112" height="833.3" fill="#fff" />
                <path :d="FRONT" fill="#000" stroke="#000" stroke-width="56" stroke-linejoin="round" />
            </mask>
        </defs>
        <path :d="BACK" :fill="`url(#${id}-b)`" :mask="`url(#${id}-gap)`" />
        <path :d="FRONT" :fill="`url(#${id}-f)`" />
        <path d="M54.3 188.8A142 126 0 0 1 218.2 55.6" fill="none" :stroke="`url(#${id}-g0)`" stroke-width="40" stroke-linecap="round" />
        <path d="M334.3 341.8A142 126 0 0 1 498.2 208.6" fill="none" :stroke="`url(#${id}-g1)`" stroke-width="40" stroke-linecap="round" />
        <circle cx="481" cy="386" r="51" fill="#fff" />
        <circle cx="636" cy="386" r="51" fill="#fff" />
        <circle cx="791" cy="386" r="51" fill="#fff" />
    </svg>
</template>
