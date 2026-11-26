<template>
    <Head title="Iniciar Sesión" />

    <AuthShell title="Bienvenido" subtitle="Accede con tu usuario y contraseña">
        <form @submit.prevent="submit" class="space-y-5">
            <!-- Usuario -->
            <div class="space-y-1.5">
                <label for="username" class="text-sm font-semibold text-slate-700">Nombre de Usuario</label>
                <IconField>
                    <InputIcon class="pi pi-user" />
                    <InputText
                        id="username"
                        v-model="form.username"
                        placeholder="Ingresa tu usuario"
                        class="w-full auth-input"
                        autocomplete="username"
                    />
                </IconField>
                <Message v-if="form.errors.username" severity="error" size="small" variant="simple">
                    {{ form.errors.username }}
                </Message>
            </div>

            <!-- Contraseña -->
            <div class="space-y-1.5">
                <label for="password" class="text-sm font-semibold text-slate-700">Contraseña</label>
                <Password
                    input-id="password"
                    v-model="form.password"
                    placeholder="Ingresa tu contraseña"
                    :feedback="false"
                    toggle-mask
                    fluid
                    input-class="auth-input"
                    class="w-full"
                />
                <Message v-if="form.errors.password" severity="error" size="small" variant="simple">
                    {{ form.errors.password }}
                </Message>
            </div>

            <!-- Recordarme y olvidé contraseña -->
            <div class="flex items-center justify-between py-1">
                <label class="flex items-center gap-2 text-sm text-gray-600 cursor-pointer">
                    <Checkbox v-model="form.remember" binary />
                    Recordarme
                </label>
                <Link
                    :href="route('password.request')"
                    class="flex items-center gap-1 text-sm font-medium text-blue-800 transition-colors duration-200 hover:text-blue-950"
                >
                    <i class="pi pi-question-circle text-xs"></i>
                    ¿Olvidaste tu contraseña?
                </Link>
            </div>

            <!-- Botón Iniciar Sesión -->
            <Button
                type="submit"
                :loading="form.processing"
                :label="form.processing ? 'Ingresando...' : 'Iniciar Sesión'"
                :icon="form.processing ? 'pi pi-spin pi-spinner' : 'pi pi-sign-in'"
                class="w-full auth-submit-btn"
            />

            <div class="text-center pt-3">
                <div class="inline-flex items-center gap-2.5 rounded-full border border-slate-200 bg-slate-50 px-5 py-2.5">
                    <i class="pi pi-shield text-slate-500"></i>
                    <span class="text-xs text-slate-600">Sistema de acceso restringido</span>
                </div>
            </div>
        </form>
    </AuthShell>
</template>

<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { urlApp } from '@/utils/urlApp';
import { onMounted } from 'vue';
import { useToast } from 'primevue/usetoast';
import AuthShell from '@/Layouts/AuthShell.vue';
import IconField from 'primevue/iconfield';
import InputIcon from 'primevue/inputicon';
import InputText from 'primevue/inputtext';
import Password from 'primevue/password';
import Checkbox from 'primevue/checkbox';
import Button from 'primevue/button';
import Message from 'primevue/message';

const props = defineProps({
    status: { type: String, default: null },
    canResetPassword: { type: Boolean, default: true },
});

const toast = useToast();

const form = useForm({
    username: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post(urlApp('/login'), {
        onError: (errors) => {
            if (errors.username || errors.password || errors.email) {
                toast.add({
                    severity: 'error',
                    summary: 'Acceso denegado',
                    detail: 'Usuario o contraseña incorrectos. Verifica tus credenciales.',
                    life: 5000,
                });
            } else {
                const firstError = Object.values(errors)[0];
                if (firstError) {
                    toast.add({ severity: 'warn', summary: 'Advertencia', detail: firstError, life: 4000 });
                }
            }
        },
        onFinish: () => form.reset('password'),
    });
};

onMounted(() => {
    if (props.status) {
        setTimeout(() => {
            toast.add({ severity: 'success', summary: 'Sesión cerrada', detail: props.status, life: 3500 });
        }, 400);
    }
});
</script>

<style scoped>
:deep(.auth-input::selection) {
    background-color: #1a3a5c;
    color: #fff;
}

:deep(.auth-input) {
    border: 1px solid #cbd5e1;
    border-radius: 0.75rem;
    background: #fff;
    color: #0f172a;
    padding: 0.8rem 1rem;
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
    width: 100%;
}

:deep(.auth-input:hover) {
    border-color: #94a3b8;
}

:deep(.auth-input:focus) {
    border-color: #1a3a5c;
    background: #fff;
    box-shadow: 0 0 0 3px rgba(26, 58, 92, 0.14);
}

.auth-submit-btn {
    height: 3rem;
    font-weight: 600;
    border-radius: 0.75rem;
    border: 0;
    background: #173b5b;
    box-shadow: 0 8px 18px -8px rgba(23, 59, 91, 0.65);
    transition: background-color 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease;
}

.auth-submit-btn:hover {
    background: #102b45;
    box-shadow: 0 10px 22px -8px rgba(16, 43, 69, 0.7);
    transform: translateY(-1px);
}
</style>
