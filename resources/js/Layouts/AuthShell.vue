<template>
    <main class="auth-page min-h-screen flex items-center justify-center p-4 sm:p-8">
        <div class="auth-card w-full max-w-5xl overflow-hidden flex flex-col md:flex-row">
            <section class="auth-brand md:w-5/12 p-8 sm:p-12 flex flex-col justify-between text-white">
                <div class="text-center my-auto">
                    <div class="brand-logo mx-auto mb-8 flex h-32 w-full max-w-[320px] items-center justify-center rounded-2xl px-5 py-4">
                        <img
                            v-if="logoExists"
                            :src="logoImage"
                            alt="RIC"
                            class="max-h-full w-full object-contain"
                            @error="logoExists = false"
                        />
                        <span v-else class="text-3xl font-semibold tracking-widest">RIC</span>
                    </div>
                    <h1 class="brand-title text-3xl font-semibold uppercase tracking-tight sm:text-4xl">RED INFORMATICA CONTABLE</h1>
                    <div class="brand-accent mx-auto mt-6 h-px w-12 bg-blue-300/60"></div>
                </div>
                <p class="mt-10 text-center text-xs tracking-wide text-blue-100/70">
                    &copy; RIC {{ currentYear }} <span class="px-1.5 text-blue-200/50">·</span> GAVE
                </p>
            </section>

            <section class="auth-form-panel md:w-7/12 p-8 sm:p-12 lg:p-16 flex items-center">
                <div class="mx-auto w-full max-w-sm">
                    <div class="mb-8">
                        <p class="mb-2 text-xs font-semibold uppercase tracking-[0.2em] text-blue-700">Acceso seguro</p>
                        <h2 class="text-3xl font-semibold tracking-tight text-slate-900">{{ title }}</h2>
                        <p class="mt-2 text-sm leading-relaxed text-slate-500">{{ subtitle }}</p>
                    </div>
                    <slot />
                </div>
            </section>
        </div>
    </main>

    <Toast position="top-center" />
</template>

<script setup>
import { ref } from 'vue';
import Toast from 'primevue/toast';
import logoImage from '@/images/logo.png';

defineProps({
    title: { type: String, default: 'Bienvenido' },
    subtitle: { type: String, default: '' },
});

const logoExists = ref(true);
const currentYear = new Date().getFullYear();
</script>

<style scoped>
@keyframes brand-enter {
    from {
        opacity: 0;
        transform: translateY(12px) scale(0.97);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

@keyframes brand-float {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-4px); }
}

@keyframes wordmark-reveal {
    from {
        opacity: 0;
        clip-path: inset(0 100% 0 0);
        filter: blur(8px);
        transform: translateY(12px);
    }
    to {
        opacity: 1;
        clip-path: inset(0);
        filter: blur(0);
        transform: translateY(0);
    }
}

@keyframes wordmark-shine {
    0%, 100% { background-position: 100% 50%; }
    50% { background-position: 0 50%; }
}

.auth-page {
    background:
        radial-gradient(ellipse at 12% 8%, rgba(219, 234, 254, 0.72), transparent 38%),
        #f4f6f9;
}

.auth-card {
    min-height: 580px;
    border: 1px solid rgba(226, 232, 240, 0.9);
    border-radius: 1.5rem;
    background: #fff;
    box-shadow: 0 28px 80px -36px rgba(15, 35, 60, 0.32), 0 3px 12px rgba(15, 35, 60, 0.04);
}

.auth-brand {
    background: linear-gradient(155deg, #173b5b 0%, #102b45 100%);
}

.brand-logo {
    border: 1px solid rgba(255, 255, 255, 0.9);
    background: #fff;
    box-shadow: 0 0 0 8px rgba(255, 255, 255, 0.06), 0 18px 40px -18px rgba(0, 0, 0, 0.55);
    animation: brand-enter 700ms cubic-bezier(0.2, 0.7, 0.2, 1) both, brand-float 6s ease-in-out 700ms infinite;
}

.brand-title {
    color: transparent;
    background: linear-gradient(100deg, #fff 20%, #a8e3ff 42%, #fff 58%, #b9eaff 72%, #fff 86%);
    background-size: 250% auto;
    background-clip: text;
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    animation:
        wordmark-reveal 900ms cubic-bezier(0.16, 1, 0.3, 1) 160ms both,
        wordmark-shine 3.5s ease-in-out 1.2s infinite;
}

.brand-accent {
    animation: brand-enter 600ms ease-out 320ms both;
}

.auth-form-panel {
    background: #fff;
}

@media (prefers-reduced-motion: reduce) {
    .brand-logo,
    .brand-title,
    .brand-accent {
        animation: none;
    }

    .brand-title {
        color: #fff;
        background: none;
        -webkit-text-fill-color: #fff;
    }
}

@media (max-width: 767px) {
    .auth-card {
        min-height: auto;
    }

    .auth-brand {
        min-height: 250px;
    }

    .brand-logo {
        height: 6rem;
        max-width: 280px;
        margin-bottom: 1.25rem;
    }
}
</style>
