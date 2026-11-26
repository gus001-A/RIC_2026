<script setup>
/** Ícono de Ricky: robot con visor y una moneda en la antena (o solo la cabeza, para avatares pequeños). */
defineProps({
    size: { type: [Number, String], default: 40 },
    globo: { type: Boolean, default: true },
});
</script>

<template>
    <svg :width="size" :height="size" :viewBox="globo ? '0 0 64 64' : '4 6 42 44'" fill="none" aria-hidden="true" class="ricky-icono">
        <g stroke="#0A1628" stroke-width="2.2" stroke-linejoin="round" stroke-linecap="round">
            <!-- Globo de diálogo -->
            <template v-if="globo">
                <path d="M39 6.5h18.5a3.5 3.5 0 0 1 3.5 3.5v10.5a3.5 3.5 0 0 1-3.5 3.5H45l-5 5v-5h-1a3.5 3.5 0 0 1-3.5-3.5V10a3.5 3.5 0 0 1 3.5-3.5z" fill="#fbbf24" />
                <circle cx="42.5" cy="15.2" r="1.7" fill="#0A1628" stroke="none" />
                <circle cx="48.2" cy="15.2" r="1.7" fill="#0A1628" stroke="none" />
                <circle cx="53.9" cy="15.2" r="1.7" fill="#0A1628" stroke="none" />
            </template>
            <!-- Antena con moneda -->
            <path d="M25 18v-5" />
            <circle cx="25" cy="10" r="3.4" fill="#fbbf24" />
            <path d="M25 8.4v3.2" stroke-width="1.4" />
            <!-- Orejas -->
            <rect x="5.5" y="29" width="5" height="12" rx="2.5" fill="#3b82f6" />
            <rect x="39.5" y="29" width="5" height="12" rx="2.5" fill="#3b82f6" />
            <!-- Cabeza -->
            <rect x="9.5" y="18" width="31" height="30" rx="9" fill="#1e3a8a" />
            <!-- Visor -->
            <rect x="13.5" y="23.5" width="23" height="14" rx="6" fill="#dbeafe" />
            <path d="M18 30.5c0-1.6 1.1-2.6 2.4-2.6s2.4 1 2.4 2.6" stroke="#0A1628" stroke-width="2" />
            <path d="M27.2 30.5c0-1.6 1.1-2.6 2.4-2.6s2.4 1 2.4 2.6" stroke="#0A1628" stroke-width="2" />
            <!-- Sonrisa -->
            <path d="M20.5 42c2.6 1.8 6.4 1.8 9 0" stroke="#93c5fd" />
        </g>
    </svg>
</template>

<style scoped>
.ricky-icono { display: block; flex: none; }
</style>
