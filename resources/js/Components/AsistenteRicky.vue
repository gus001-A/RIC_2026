<script>
import { ref as refGlobal, watch as watchGlobal } from 'vue';

/* Estado compartido entre páginas: el layout se vuelve a montar en cada visita,
   pero la conversación sigue igual (se guarda en la pestaña). */
const CLAVE = 'ricky-chat';
const leer = () => { try { return JSON.parse(sessionStorage.getItem(CLAVE) || 'null'); } catch { return null; } };
const guardado = leer();
const abierto = refGlobal(guardado?.abierto ?? false);
const mensajes = refGlobal((guardado?.mensajes ?? []).map((m) => (m.borrador?.estado === 'guardando' ? { ...m, borrador: { ...m.borrador, estado: 'editando' } } : m)));
const pensando = refGlobal(false);
watchGlobal([abierto, mensajes], () => {
    try { sessionStorage.setItem(CLAVE, JSON.stringify({ abierto: abierto.value, mensajes: mensajes.value.slice(-40) })); } catch { /* sin almacenamiento */ }
}, { deep: true });
</script>

<script setup>
/**
 * Ricky, el asistente del RIC.
 * Contesta con datos reales (reportes, saldos, vencimientos, pendientes) y
 * prepara borradores: revisar/autorizar/rechazar/cerrar, abonos y captura.
 * Nada se guarda hasta que el usuario confirma, y se usan las rutas normales.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import RickyIcono from '@/Components/RickyIcono.vue';

const texto = ref('');
const lista = ref(null);
const entrada = ref(null);

const bajar = () => nextTick(() => { if (lista.value) lista.value.scrollTop = lista.value.scrollHeight; });

async function enviar(t = texto.value) {
    const frase = (t ?? '').trim();
    if (!frase || pensando.value) return;
    mensajes.value.push({ de: 'yo', texto: frase });
    texto.value = '';
    await preguntar(frase);
}

/**
 * POST con un reintento: si la sesión renovó su token CSRF (419), se pide una
 * página ligera para recibir el token nuevo y se vuelve a intentar una vez.
 */
async function enviarPost(url, datos, config = {}) {
    try {
        return await axios.post(url, datos, config);
    } catch (e) {
        if (e.response?.status !== 419) throw e;
        await axios.get(route('asistente.resumen'), { headers: { Accept: 'application/json' } });
        return axios.post(url, datos, config);
    }
}

async function preguntar(frase) {
    pensando.value = true;
    bajar();
    try {
        const { data } = await enviarPost(route('asistente.mensaje'), { mensaje: frase });
        mensajes.value.push({ de: 'ricky', ...data, borrador: data.borrador ? prepararBorrador(data.borrador) : null });
    } catch (e) {
        mensajes.value.push({ de: 'ricky', texto: e.response?.status === 429 ? 'Son muchos mensajes seguidos; espera unos segundos y vuelve a preguntarme.' : 'No pude responder. Intenta de nuevo en un momento.', items: [], sugerencias: [] });
    } finally {
        pensando.value = false;
        bajar();
        nextTick(() => entrada.value?.focus());
    }
}

function prepararBorrador(b) {
    const base = { ...b, estado: 'editando', errores: {} };
    if (b.tipo === 'accion') base.valor = b.texto || '';
    if (b.tipo === 'captura') base.buscar = b.persona?.nombre ?? '';
    return base;
}

const fab = ref(null);

function abrir() {
    abierto.value = true;
    aviso.value = null;
    if (!mensajes.value.length) preguntar('hola');
    bajar();
    // El foco va al cuadro de texto cuando el panel ya terminó de crecer.
    setTimeout(() => entrada.value?.focus({ preventScroll: true }), 320);
}
function cerrar() {
    abierto.value = false;
    nextTick(() => fab.value?.focus({ preventScroll: true }));
}

/* Esc cierra el chat (si no se está escribiendo en una lista de opciones). */
function teclas(e) {
    if (e.key === 'Escape' && abierto.value) { e.preventDefault(); cerrar(); }
}
function limpiar() {
    mensajes.value = [];
    preguntar('hola');
}

const ultimaRicky = computed(() => [...mensajes.value].reverse().find((m) => m.de === 'ricky'));

/* Íconos (trazos SVG de 24×24) */
const ICONOS = {
    ingreso: 'M12 19V5m0 0-6 6m6-6 6 6',
    egreso: 'M12 5v14m0 0-6-6m6 6 6-6',
    traspaso: 'M7 7h11l-3-3m3 3-3 3M17 17H6l3 3m-3-3 3-3',
    cuenta: 'M3 7h15a3 3 0 0 1 3 3v7a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3V7Zm0 0 2-3h11M16 14h2',
    persona: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 8a7 7 0 0 1 14 0',
    alerta: 'M12 8v5m0 3h.01M10.3 3.9 2.6 17.2A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.8L13.7 3.9a2 2 0 0 0-3.4 0Z',
    revisar: 'M9 11l2 2 4-4M5 4h14v16H5z',
    autorizar: 'M12 3 5 6v5c0 4.5 3 8 7 10 4-2 7-5.5 7-10V6l-7-3Zm-3 9 2 2 4-4',
    abono: 'M12 3v18M16.5 7.5c0-1.7-2-3-4.5-3s-4.5 1.3-4.5 3S9.5 10.3 12 11s4.5 1.8 4.5 3.7-2 3.3-4.5 3.3-4.5-1.4-4.5-3',
    poliza: 'M7 3h7l5 5v13H7V3Zm7 0v5h5M10 13h6m-6 4h6',
};
const BORRADOR = {
    revisar: { icono: 'revisar', color: '#7c3aed', boton: 'Marcar como revisada', exito: (f) => `Listo. La póliza ${f} quedó revisada; ya puede autorizarla un auditor.` },
    autorizar: { icono: 'autorizar', color: '#0f766e', boton: 'Autorizar', exito: (f) => `Listo. La póliza ${f} quedó autorizada.` },
    rechazar: { icono: 'alerta', color: '#dc2626', boton: 'Rechazar', exito: (f) => `Listo. Rechacé la póliza ${f}; regresó a captura con tu motivo.` },
    cerrar: { icono: 'poliza', color: '#475569', boton: 'Cerrar póliza', exito: (f) => `Listo. La póliza ${f} quedó marcada como cerrada.` },
    abono: { icono: 'abono', color: '#2563eb', boton: 'Registrar abono' },
    captura: { icono: 'poliza', color: '#0A1628', boton: 'Abrir captura' },
};
const cfg = (b) => (b.tipo === 'accion' ? BORRADOR[b.accion] : BORRADOR[b.tipo]) ?? BORRADOR.captura;

/** Agrupa los accesos rápidos por su «grupo», en el orden en que llegan. */
function agrupar(items) {
    const grupos = [];
    for (const it of items) {
        let g = grupos.find((x) => x.nombre === (it.grupo ?? 'Accesos'));
        if (!g) grupos.push((g = { nombre: it.grupo ?? 'Accesos', items: [] }));
        g.items.push(it);
    }
    return grupos;
}

const etiquetaAccion = (a) => (/^(Abonar|Revisar|Autorizar)/.exec(a)?.[1] ?? 'Detalle');

function tocar(it) {
    if (it.accion) enviar(it.accion);
    else if (it.url) router.visit(it.url);
}

const dinero = (v) => '$' + Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const centavos = (v) => Math.round((Number(v) || 0) * 100);
const fechaLarga = (iso) => {
    if (!iso) return '';
    const [y, m, d] = String(iso).slice(0, 10).split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('es-MX', { day: 'numeric', month: 'long', year: 'numeric' });
};

// --- Acción sobre una póliza (revisar / autorizar / rechazar / cerrar) ---------
async function confirmarAccion(m) {
    const b = m.borrador;
    b.errores = {};
    const valor = (b.valor ?? '').trim();
    if (b.requerido && valor.length < b.minimo) { b.errores = { valor: `Escribe el motivo (mínimo ${b.minimo} caracteres).` }; return; }
    b.estado = 'guardando';
    try {
        const { data } = await enviarPost(b.url, { [b.campo]: valor || null }, { headers: { Accept: 'application/json' } });
        if (data?.success === false) throw { response: { data } };
        b.estado = 'guardado';
        decir(cfg(b).exito(b.poliza.folio), b.accion === 'revisar' ? ['Pólizas por revisar'] : b.accion === 'autorizar' ? ['Pólizas por autorizar'] : []);
    } catch (e) {
        b.estado = 'editando';
        const d = e.response?.data ?? {};
        b.errores = { general: d.errors ? Object.values(d.errors).flat()[0] : (d.message || 'No se pudo completar. Intenta de nuevo.') };
    }
}

// --- Abono: el IVA se reparte igual que en la pantalla de abono ---------------
function desgloseAbono(b) {
    let restante = centavos(b.monto);
    const ivas = (b.ivas ?? []).map((iva) => {
        const asignar = Math.min(restante, centavos(iva.disponible));
        restante -= asignar;
        const monto = asignar / 100;
        const impuesto = iva.porcentaje > 0 ? Math.round((monto - monto / (1 + iva.porcentaje / 100)) * 100) / 100 : 0;
        return { id: iva.id, monto, impuesto };
    });
    const total = ivas.length ? ivas.reduce((t, i) => t + centavos(i.monto), 0) / 100 : Math.round((Number(b.monto) || 0) * 100) / 100;
    const iva = ivas.reduce((t, i) => t + centavos(i.impuesto), 0) / 100;
    return { ivas, total, iva, base: Math.round((total - iva) * 100) / 100 };
}

function confirmarAbono(m) {
    const b = m.borrador;
    b.errores = {};
    const d = desgloseAbono(b);
    if (!(Number(b.monto) > 0)) { b.errores = { monto: 'Escribe el monto del abono.' }; return; }
    if (centavos(b.monto) > centavos(b.saldo)) { b.errores = { monto: `No puede pasar del saldo pendiente (${dinero(b.saldo)}).` }; return; }
    if (d.total + 0.001 < Number(b.monto)) { b.errores = { monto: `Por el desglose de IVA, lo máximo que se puede abonar ahora es ${dinero(d.total)}.` }; return; }
    if (!b.fondeadora) { b.errores = { general: 'La póliza no tiene cuenta fondeadora; regístralo desde la pantalla de abono.' }; return; }
    if (b.fondeadora.saldo !== null && b.poliza.tipo === 'EGRESO' && centavos(d.total) > centavos(b.fondeadora.saldo)) {
        b.errores = { monto: `Saldo insuficiente en ${b.fondeadora.nombre} (${dinero(b.fondeadora.saldo)}).` }; return;
    }
    b.estado = 'guardando';
    router.post(b.url, {
        id_poliza: b.id_poliza,
        monto_abonado: d.total,
        id_cuenta_fondeadora: b.fondeadora.id,
        referencia: '',
        nota: (b.nota ?? '').trim() || null,
        ivas: d.ivas.map(({ id, monto }) => ({ id, monto })),
        total_base: d.ivas.length ? d.base : d.total,
        total_iva: d.ivas.length ? d.iva : 0,
        total_con_iva: d.total,
    }, {
        preserveScroll: true,
        onSuccess: () => {
            b.estado = 'guardado';
            const resta = Math.max(0, Math.round((b.saldo - d.total) * 100) / 100);
            decir(`Listo. Registré el abono de ${dinero(d.total)} a la póliza ${b.poliza.folio}. `
                + (resta > 0.01 ? `Queda un saldo de ${dinero(resta)}.` : 'Con esto quedó liquidada.'), ['Pólizas por vencer']);
        },
        onError: (errores) => {
            b.estado = 'editando';
            b.errores = { general: errores.abono || errores.monto_abonado || Object.values(errores)[0] || 'No se pudo registrar el abono.' };
        },
    });
}

// --- Captura: se abre la pantalla de siempre con los datos ya puestos ---------
const personasBuscadas = reactive({});
let temporizador = null;
function buscarPersona(m) {
    const i = mensajes.value.indexOf(m);
    m.borrador.persona = null;
    clearTimeout(temporizador);
    const q = (m.borrador.buscar ?? '').trim();
    if (q.length < 2) { personasBuscadas[i] = []; return; }
    temporizador = setTimeout(async () => {
        try { personasBuscadas[i] = (await axios.get(route('asistente.personas'), { params: { q } })).data; } catch { personasBuscadas[i] = []; }
    }, 250);
}
function elegirPersona(m, p) {
    m.borrador.persona = { id: p.id, nombre: p.nombre };
    m.borrador.buscar = p.nombre;
    personasBuscadas[mensajes.value.indexOf(m)] = [];
}
const TIPOS = [
    { value: 'EGRESO', label: 'Egreso' }, { value: 'INGRESO', label: 'Ingreso' },
    { value: 'TRASPASO', label: 'Traspaso' }, { value: 'NOMINA', label: 'Nómina' },
];
function abrirCaptura(m) {
    const b = m.borrador;
    if (b.tipo_poliza === 'NOMINA') { b.estado = 'guardado'; abierto.value = false; router.visit(b.url_nomina); return; }
    const params = new URLSearchParams({ ricky: '1', tipo: b.tipo_poliza });
    if (Number(b.monto) > 0) params.set('monto', String(b.monto));
    if (b.fecha) params.set('fecha', b.fecha);
    if ((b.nota ?? '').trim()) params.set('nota', b.nota.trim());
    if (b.persona && ['INGRESO', 'EGRESO'].includes(b.tipo_poliza)) { params.set('persona_id', b.persona.id); params.set('persona_nombre', b.persona.nombre); }
    if (b.por_pagar && ['INGRESO', 'EGRESO'].includes(b.tipo_poliza)) {
        params.set('por_pagar', '1');
        if (b.vencimiento) params.set('vencimiento', b.vencimiento);
    }
    b.estado = 'guardado';
    decir('Te abrí la captura con esos datos. Elige la cuenta, revisa el desglose y guarda.', []);
    abierto.value = false; // que el chat no tape el formulario
    router.visit(`${b.url}?${params.toString()}`);
}

function confirmar(m) {
    if (m.borrador.tipo === 'accion') return confirmarAccion(m);
    if (m.borrador.tipo === 'abono') return confirmarAbono(m);
    return abrirCaptura(m);
}
function descartar(m) {
    m.borrador.estado = 'descartado';
    decir('De acuerdo, lo dejé sin cambios. ¿Te ayudo con algo más?', []);
}
function decir(t, sugerencias) {
    mensajes.value.push({ de: 'ricky', texto: t, items: [], sugerencias });
    try { sessionStorage.removeItem('ricky-resumen'); } catch { /* el conteo cambió */ }
    bajar();
}

/* Aviso proactivo en el botón: cuántos pendientes urgentes hay (máximo cada 10 minutos). */
const urgentes = ref(0);
const aviso = ref(null);
async function cargarResumen() {
    try {
        const cache = JSON.parse(sessionStorage.getItem('ricky-resumen') || 'null');
        if (cache && Date.now() - cache.t < 10 * 60 * 1000) { urgentes.value = cache.urgentes; return; }
    } catch { /* sin caché */ }
    try {
        const { data } = await axios.get(route('asistente.resumen'));
        urgentes.value = data.urgentes ?? 0;
        try { sessionStorage.setItem('ricky-resumen', JSON.stringify({ t: Date.now(), urgentes: urgentes.value })); } catch { /* */ }
        const c = data.conteos ?? {};
        const partes = [
            c.vencidas ? `${c.vencidas} ${c.vencidas === 1 ? 'póliza vencida' : 'pólizas vencidas'}` : null,
            c.por_revisar ? `${c.por_revisar} por revisar` : null,
            c.por_autorizar ? `${c.por_autorizar} por autorizar` : null,
        ].filter(Boolean);
        // Una vez por sesión, Ricky «habla» junto al botón.
        if (partes.length && !sessionStorage.getItem('ricky-aviso')) {
            aviso.value = `Tienes ${partes.join(', ')}. ¿Lo revisamos?`;
            try { sessionStorage.setItem('ricky-aviso', '1'); } catch { /* */ }
            setTimeout(() => (aviso.value = null), 9000);
        }
    } catch { /* sin resumen: no pasa nada */ }
}

onMounted(() => {
    document.addEventListener('keydown', teclas);
    if (!abierto.value) { cargarResumen(); return; }
    if (!mensajes.value.length && !pensando.value) preguntar('hola');
    bajar();
});
onBeforeUnmount(() => document.removeEventListener('keydown', teclas));
</script>

<template>
    <div class="ricky" :class="{ 'ricky--abierto': abierto }">
        <!-- Botón flotante: abre el chat; mientras está abierto se oculta (se cierra con la flecha del encabezado) -->
        <button ref="fab" type="button" class="ricky-fab" :aria-expanded="abierto" :tabindex="abierto ? -1 : 0" :aria-hidden="abierto"
            :aria-label="urgentes ? `Abrir a Ricky: ${urgentes} pendientes` : 'Abrir a Ricky, el asistente'" @click="abrir">
            <span class="ricky-fab__ic">
                <span class="ricky-fab__robot"><RickyIcono :size="42" /></span>
            </span>
            <span class="ricky-fab__txt">Pregúntale a Ricky</span>
            <Transition name="ricky-num"><span v-if="urgentes && !abierto" class="ricky-fab__num">{{ urgentes > 9 ? '9+' : urgentes }}</span></Transition>
        </button>

        <Transition name="ricky-pop">
            <button v-if="aviso && !abierto" type="button" class="ricky-aviso" @click="abrir"><b>Ricky</b>{{ aviso }}</button>
        </Transition>

        <Transition name="ricky-backdrop">
            <button v-if="abierto" type="button" class="ricky-backdrop" aria-label="Cerrar chat" tabindex="-1" @click="cerrar"></button>
        </Transition>

        <!-- Panel de conversación -->
        <Transition name="ricky-panel">
            <section v-if="abierto" class="ricky-panel" role="dialog" aria-label="Ricky, asistente del RIC">
                <header class="ricky-head">
                    <span class="ricky-av ricky-av--lg" aria-hidden="true"><RickyIcono :size="34" /></span>
                    <div class="ricky-head__txt">
                        <b>Ricky</b>
                        <small><i></i> Asistente del RIC</small>
                    </div>
                    <button type="button" class="ricky-head__btn" title="Nueva conversación" aria-label="Nueva conversación" @click="limpiar">
                        <svg viewBox="0 0 24 24"><path d="M4 12a8 8 0 0 1 13.7-5.6L20 8.7M20 4v4.7h-4.7M20 12a8 8 0 0 1-13.7 5.6L4 15.3M4 20v-4.7h4.7" /></svg>
                    </button>
                    <button type="button" class="ricky-head__btn" title="Minimizar (Esc)" aria-label="Minimizar" @click="cerrar">
                        <svg viewBox="0 0 24 24"><path d="M6 9l6 6 6-6" /></svg>
                    </button>
                </header>

                <div ref="lista" class="ricky-lista">
                    <template v-for="(m, i) in mensajes" :key="i">
                        <div v-if="m.de === 'yo'" class="ricky-fila ricky-fila--yo"><div class="ricky-burb ricky-burb--yo">{{ m.texto }}</div></div>

                        <div v-else class="ricky-fila">
                            <span class="ricky-av" aria-hidden="true"><RickyIcono :size="22" :globo="false" /></span>
                            <div class="ricky-cont">
                                <div class="ricky-burb">{{ m.texto }}</div>

                                <!-- Lo urgente (saludo) -->
                                <div v-if="m.alertas?.length" class="ricky-urg">
                                    <span class="ricky-urg__tit">Lo más urgente</span>
                                    <ul class="ricky-res">
                                        <li v-for="(it, j) in m.alertas" :key="j" class="link" :style="{ '--c': it.color || '#dc2626' }" @click="tocar(it)">
                                            <span class="ricky-res__ic"><svg viewBox="0 0 24 24"><path :d="ICONOS[it.icono] ?? ICONOS.poliza" /></svg></span>
                                            <span class="ricky-res__txt"><b>{{ it.titulo }}</b><small v-if="it.detalle">{{ it.detalle }}</small></span>
                                            <span class="ricky-res__der">
                                                <strong v-if="it.monto">{{ it.monto }}</strong>
                                                <em v-if="it.etiqueta" :class="{ suave: it.etiqueta !== 'Vencida' }">{{ it.etiqueta }}</em>
                                            </span>
                                        </li>
                                    </ul>
                                </div>

                                <!-- Accesos rápidos (bienvenida) -->
                                <div v-if="m.items?.length && m.items.every((x) => x.enviar)" class="ricky-acc">
                                    <section v-for="g in agrupar(m.items)" :key="g.nombre" class="ricky-acc__grupo">
                                        <h4>{{ g.nombre }}</h4>
                                        <div class="ricky-acc__mosaicos">
                                            <button v-for="(it, j) in g.items" :key="j" type="button" :title="it.detalle" :style="{ '--c': it.color }" @click="enviar(it.enviar)">
                                                <span class="ricky-acc__ic"><svg viewBox="0 0 24 24"><path :d="ICONOS[it.icono] ?? ICONOS.poliza" /></svg></span>
                                                <b>{{ it.titulo }}</b>
                                            </button>
                                        </div>
                                    </section>
                                </div>

                                <!-- Resultados -->
                                <ul v-else-if="m.items?.length" class="ricky-res">
                                    <li v-for="(it, j) in m.items" :key="j" :class="{ link: it.url || it.accion }" :style="{ '--c': it.color || '#2563eb' }" @click="tocar(it)">
                                        <span class="ricky-res__ic"><svg viewBox="0 0 24 24"><path :d="ICONOS[it.icono] ?? ICONOS.poliza" /></svg></span>
                                        <span class="ricky-res__txt"><b>{{ it.titulo }}</b><small v-if="it.detalle">{{ it.detalle }}</small></span>
                                        <span class="ricky-res__der">
                                            <strong v-if="it.monto">{{ it.monto }}</strong>
                                            <em v-if="it.etiqueta" :class="{ suave: it.etiqueta !== 'Vencida' }">{{ it.etiqueta }}</em>
                                            <span v-if="it.accion" class="ricky-res__acc">{{ etiquetaAccion(it.accion) }}</span>
                                        </span>
                                        <a v-if="it.url && it.accion" class="ricky-res__ver" :href="it.url" title="Ver póliza" aria-label="Ver póliza" @click.stop.prevent="router.visit(it.url)">
                                            <svg viewBox="0 0 24 24"><path d="M9 6l6 6-6 6" /></svg>
                                        </a>
                                        <svg v-else-if="it.url" class="ricky-res__ir" viewBox="0 0 24 24"><path d="M9 6l6 6-6 6" /></svg>
                                    </li>
                                </ul>

                                <button v-if="m.enlace" type="button" class="ricky-enlace" @click="router.visit(m.enlace.url)">
                                    {{ m.enlace.texto }}
                                    <svg viewBox="0 0 24 24"><path d="M5 12h14m-5-5 5 5-5 5" /></svg>
                                </button>

                                <!-- Borrador: nada se guarda hasta confirmar -->
                                <div v-if="m.borrador" class="ricky-borr" :class="m.borrador.estado" :style="{ '--c': cfg(m.borrador).color }">
                                    <div class="ricky-borr__head">
                                        <span class="ricky-borr__ic"><svg viewBox="0 0 24 24"><path :d="ICONOS[cfg(m.borrador).icono]" /></svg></span>
                                        <div class="ricky-borr__tit">
                                            <b>{{ m.borrador.titulo }}</b>
                                            <small>{{ m.borrador.estado === 'guardado' ? 'Hecho' : m.borrador.estado === 'descartado' ? 'Se descartó' : 'Revisa y confirma' }}</small>
                                        </div>
                                        <span v-if="m.borrador.estado === 'guardado'" class="ricky-borr__est">Hecho</span>
                                    </div>

                                    <!-- Ficha de la póliza -->
                                    <div v-if="m.borrador.poliza" class="ricky-ficha">
                                        <div class="ricky-ficha__fila">
                                            <span>Póliza <b>{{ m.borrador.poliza.folio }}</b> · {{ m.borrador.poliza.tipo === 'INGRESO' ? 'Ingreso' : m.borrador.poliza.tipo === 'EGRESO' ? 'Egreso' : 'Traspaso' }}</span>
                                            <strong>{{ m.borrador.poliza.monto }}</strong>
                                        </div>
                                        <small>{{ [m.borrador.poliza.persona, m.borrador.poliza.fecha, m.borrador.poliza.estatus].filter(Boolean).join(' · ') }}</small>
                                        <small v-if="m.borrador.poliza.nota" class="ricky-ficha__nota">{{ m.borrador.poliza.nota }}</small>
                                    </div>

                                    <fieldset class="ricky-campos" :disabled="m.borrador.estado !== 'editando'">
                                        <!-- Revisar / autorizar / rechazar / cerrar -->
                                        <template v-if="m.borrador.tipo === 'accion'">
                                            <label class="ricky-campo" :class="{ error: m.borrador.errores.valor }">
                                                <span class="ricky-campo__lbl">{{ m.borrador.campo === 'motivo' ? 'Motivo' : 'Comentario' }} <i v-if="m.borrador.requerido">*</i><em v-else>opcional</em></span>
                                                <textarea v-model="m.borrador.valor" rows="2" maxlength="500"
                                                    :placeholder="m.borrador.accion === 'rechazar' ? '¿Qué hay que corregir?' : m.borrador.accion === 'cerrar' ? '¿Por qué se cierra?' : 'Nota para el historial'"></textarea>
                                                <small v-if="m.borrador.errores.valor">{{ m.borrador.errores.valor }}</small>
                                            </label>
                                        </template>

                                        <!-- Abono -->
                                        <template v-else-if="m.borrador.tipo === 'abono'">
                                            <div class="ricky-saldo">
                                                <span>Saldo pendiente<b>{{ dinero(m.borrador.saldo) }}</b></span>
                                                <span>Después del abono<b>{{ dinero(Math.max(0, m.borrador.saldo - (Number(m.borrador.monto) || 0))) }}</b></span>
                                            </div>
                                            <div class="ricky-campos__dos">
                                                <label class="ricky-campo" :class="{ error: m.borrador.errores.monto }">
                                                    <span class="ricky-campo__lbl">Monto <i>*</i></span>
                                                    <span class="ricky-dinero"><i>$</i><input v-model.number="m.borrador.monto" type="number" min="0.01" step="0.01" :max="m.borrador.saldo" inputmode="decimal" /></span>
                                                </label>
                                                <div class="ricky-campo">
                                                    <span class="ricky-campo__lbl">Fecha</span>
                                                    <span class="ricky-fijo">{{ fechaLarga(m.borrador.fecha) }}</span>
                                                </div>
                                            </div>
                                            <small v-if="m.borrador.errores.monto" class="ricky-error">{{ m.borrador.errores.monto }}</small>
                                            <div class="ricky-rapidos">
                                                <button type="button" @click="m.borrador.monto = m.borrador.saldo">Liquidar todo</button>
                                                <button type="button" @click="m.borrador.monto = Math.round(m.borrador.saldo * 50) / 100">50 %</button>
                                                <button type="button" @click="m.borrador.monto = Math.round(m.borrador.saldo * 25) / 100">25 %</button>
                                            </div>
                                            <div v-if="m.borrador.fondeadora" class="ricky-campo">
                                                <span class="ricky-campo__lbl">Cuenta fondeadora</span>
                                                <span class="ricky-fijo">{{ m.borrador.fondeadora.nombre }}<em v-if="m.borrador.fondeadora.saldo !== null"> · saldo {{ dinero(m.borrador.fondeadora.saldo) }}</em></span>
                                            </div>
                                            <p v-if="m.borrador.ivas?.length && desgloseAbono(m.borrador).iva > 0" class="ricky-nota">
                                                Incluye {{ dinero(desgloseAbono(m.borrador).iva) }} de IVA sobre una base de {{ dinero(desgloseAbono(m.borrador).base) }}.
                                            </p>
                                            <label class="ricky-campo">
                                                <span class="ricky-campo__lbl">Nota <em>opcional</em></span>
                                                <input v-model="m.borrador.nota" type="text" maxlength="250" placeholder="Ej. Transferencia del día" />
                                            </label>
                                            <button type="button" class="ricky-link" @click="router.visit(m.borrador.pantalla)">Prefiero la pantalla de abono</button>
                                        </template>

                                        <!-- Captura -->
                                        <template v-else>
                                            <div class="ricky-campo">
                                                <span class="ricky-campo__lbl">Tipo de póliza</span>
                                                <div class="ricky-tipos">
                                                    <button v-for="t in TIPOS" :key="t.value" type="button" :class="{ on: m.borrador.tipo_poliza === t.value }" @click="m.borrador.tipo_poliza = t.value">{{ t.label }}</button>
                                                </div>
                                            </div>
                                            <template v-if="m.borrador.tipo_poliza !== 'NOMINA'">
                                                <div class="ricky-campos__dos">
                                                    <label class="ricky-campo">
                                                        <span class="ricky-campo__lbl">Monto</span>
                                                        <span class="ricky-dinero"><i>$</i><input v-model.number="m.borrador.monto" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" /></span>
                                                    </label>
                                                    <label class="ricky-campo">
                                                        <span class="ricky-campo__lbl">Fecha</span>
                                                        <input v-model="m.borrador.fecha" type="date" />
                                                    </label>
                                                </div>
                                                <div v-if="['INGRESO', 'EGRESO'].includes(m.borrador.tipo_poliza)" class="ricky-campo ricky-campo--buscar">
                                                    <span class="ricky-campo__lbl">Persona</span>
                                                    <input v-model="m.borrador.buscar" type="text" placeholder="Busca por nombre o RFC" autocomplete="off" @input="buscarPersona(m)" />
                                                    <ul v-if="personasBuscadas[i]?.length" class="ricky-opciones">
                                                        <li v-for="p in personasBuscadas[i]" :key="p.id" @click="elegirPersona(m, p)"><b>{{ p.nombre }}</b><small v-if="p.rfc">{{ p.rfc }}</small></li>
                                                    </ul>
                                                    <small v-if="m.borrador.persona" class="ricky-ok">Seleccionada: {{ m.borrador.persona.nombre }}</small>
                                                </div>
                                                <label v-if="['INGRESO', 'EGRESO'].includes(m.borrador.tipo_poliza)" class="ricky-check">
                                                    <input v-model="m.borrador.por_pagar" type="checkbox" />
                                                    {{ m.borrador.tipo_poliza === 'INGRESO' ? 'Es por cobrar (a crédito)' : 'Es por pagar (a crédito)' }}
                                                </label>
                                                <label v-if="m.borrador.por_pagar && ['INGRESO', 'EGRESO'].includes(m.borrador.tipo_poliza)" class="ricky-campo">
                                                    <span class="ricky-campo__lbl">Vence el</span>
                                                    <input v-model="m.borrador.vencimiento" type="date" />
                                                </label>
                                                <label class="ricky-campo">
                                                    <span class="ricky-campo__lbl">Nota <em>opcional</em></span>
                                                    <input v-model="m.borrador.nota" type="text" maxlength="250" placeholder="Concepto de la póliza" />
                                                </label>
                                            </template>
                                            <p v-else class="ricky-nota">La nómina se genera en su propia pantalla, con los empleados y la quincena.</p>
                                        </template>
                                    </fieldset>
                                    <p v-if="m.borrador.errores.general" class="ricky-borr__aviso">{{ m.borrador.errores.general }}</p>

                                    <div v-if="m.borrador.estado === 'editando' || m.borrador.estado === 'guardando'" class="ricky-borr__acc">
                                        <button type="button" class="ricky-btn ricky-btn--ghost" :disabled="m.borrador.estado === 'guardando'" @click="descartar(m)">Descartar</button>
                                        <button type="button" class="ricky-btn" :disabled="m.borrador.estado === 'guardando'" @click="confirmar(m)">
                                            <span v-if="m.borrador.estado === 'guardando'" class="ricky-giro"></span>
                                            {{ m.borrador.tipo === 'captura' && m.borrador.tipo_poliza === 'NOMINA' ? 'Abrir nómina' : cfg(m.borrador).boton }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>

                    <div v-if="pensando" class="ricky-fila">
                        <span class="ricky-av" aria-hidden="true"><RickyIcono :size="22" :globo="false" /></span>
                        <div class="ricky-burb ricky-escribe" aria-label="Ricky está escribiendo"><i></i><i></i><i></i></div>
                    </div>
                </div>

                <div v-if="ultimaRicky?.sugerencias?.length && !pensando" class="ricky-sug">
                    <button v-for="s in ultimaRicky.sugerencias" :key="s" type="button" @click="enviar(s)">{{ s }}</button>
                </div>

                <form class="ricky-entrada" @submit.prevent="enviar()">
                    <input ref="entrada" v-model="texto" type="text" maxlength="500" placeholder="Ej. gastos de Juan Pérez en octubre" aria-label="Mensaje para Ricky" />
                    <button type="submit" :disabled="!texto.trim() || pensando" aria-label="Enviar">
                        <svg viewBox="0 0 24 24"><path d="M5 12h13m-6-6 6 6-6 6" /></svg>
                    </button>
                </form>
            </section>
        </Transition>
    </div>
</template>

<style scoped>
.ricky { --navy: #0A1628; --azul: #2563eb; --azul-o: #1d4ed8; --borde: #e2e8f0; --tenue: #64748b; position: fixed; right: 24px; bottom: 24px; z-index: 60; font-family: inherit; }
.ricky svg:not(.ricky-icono) { width: 1em; height: 1em; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }

/* Botón flotante */
.ricky-fab { position: relative; display: flex; align-items: center; height: 56px; padding: 0; border: none; border-radius: 28px; cursor: pointer;
    color: #fff; background: var(--navy); box-shadow: 0 14px 30px -12px rgba(10, 22, 40, .7); font: inherit; transition: box-shadow .2s, transform .2s; }
.ricky-fab__ic { position: relative; display: grid; place-items: center; width: 56px; height: 56px; flex: none; border-radius: 50%; background: #fff;
    box-shadow: inset 0 0 0 2px #dbe5f5; transition: background .35s ease, box-shadow .35s ease; }
.ricky-fab__robot { display: grid; place-items: center; }
.ricky-fab:hover .ricky-fab__robot :deep(svg) { animation: ricky-saluda .6s ease-in-out; }
/* Abierto: el botón se encoge y desaparece; el chat ocupa su lugar */
.ricky-fab { transition: box-shadow .2s, transform .3s cubic-bezier(.16, 1, .3, 1), opacity .2s ease; }
.ricky--abierto .ricky-fab { opacity: 0; pointer-events: none; transform: scale(.5); }
.ricky--abierto .ricky-fab__txt { max-width: 0 !important; padding: 0 !important; }
.ricky-fab:focus-visible { outline: 3px solid rgba(37, 99, 235, .45); outline-offset: 3px; }
@keyframes ricky-saluda { 0%, 100% { transform: rotate(0); } 30% { transform: rotate(-8deg); } 60% { transform: rotate(6deg); } }
.ricky-fab__txt { max-width: 0; overflow: hidden; white-space: nowrap; font-size: 14px; font-weight: 600; transition: max-width .3s cubic-bezier(.16, 1, .3, 1), padding .3s; }
.ricky-fab:hover { transform: translateY(-2px); box-shadow: 0 18px 34px -12px rgba(10, 22, 40, .8); }
.ricky-fab:hover .ricky-fab__txt, .ricky-fab:focus-visible .ricky-fab__txt { max-width: 190px; padding: 0 18px 0 12px; }
.ricky-fab__num { position: absolute; top: -4px; left: 38px; min-width: 20px; height: 20px; padding: 0 5px; border-radius: 999px; display: grid; place-items: center;
    font-size: 11px; font-weight: 800; color: #fff; background: #e5484d; box-shadow: 0 0 0 2px #fff; animation: ricky-late 2s ease-in-out infinite; }
@keyframes ricky-late { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.12); } }
.ricky-aviso { position: absolute; right: 0; bottom: 68px; width: 250px; padding: 11px 14px; border-radius: 14px 14px 4px 14px; border: 1px solid var(--borde);
    background: #fff; color: #1e293b; font: inherit; font-size: 13px; line-height: 1.45; text-align: left; cursor: pointer; box-shadow: 0 16px 34px -18px rgba(10, 22, 40, .55); }
.ricky-aviso b { display: block; font-size: 12px; color: var(--azul); margin-bottom: 2px; }

/* Panel */
.ricky-panel { position: absolute; right: 0; bottom: 0; z-index: 1; display: flex; flex-direction: column; width: min(410px, calc(100vw - 48px)); height: min(660px, calc(100vh - 48px)); overflow: hidden;
    background: #fff; border: 1px solid var(--borde); border-radius: 18px; box-shadow: 0 24px 60px -20px rgba(10, 22, 40, .5); }
.ricky-head { display: flex; align-items: center; gap: 12px; padding: 14px 12px 14px 16px; border-bottom: 1px solid var(--borde);
    background: linear-gradient(135deg, #0A1628 0%, #1e3a8a 100%); color: #fff; }
.ricky-av { display: grid; place-items: center; width: 28px; height: 28px; flex: none; border-radius: 50%; background: #eaf1fd; border: 1px solid #d3e0f7; }
.ricky-av--lg { width: 42px; height: 42px; border-radius: 12px; background: #fff; border: none; }
.ricky-head__txt { flex: 1; display: flex; flex-direction: column; line-height: 1.25; }
.ricky-head__txt b { font-size: 15px; }
.ricky-head__txt small { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: #c7d5f0; }
.ricky-head__txt small i { width: 7px; height: 7px; border-radius: 50%; background: #4ade80; }
.ricky-head__btn { display: grid; place-items: center; width: 34px; height: 34px; border: none; border-radius: 9px; background: transparent; color: #c7d5f0; font-size: 17px; cursor: pointer; transition: background .15s, color .15s; }
.ricky-head__btn:hover { background: rgba(255, 255, 255, .12); color: #fff; }

.ricky-lista { flex: 1; overflow-y: auto; overflow-x: hidden; padding: 16px 14px; display: flex; flex-direction: column; gap: 14px; background: #f8fafc; }
.ricky-fila { display: flex; gap: 8px; align-items: flex-start; animation: ricky-msg .3s cubic-bezier(.16, 1, .3, 1); }
.ricky-fila--yo { justify-content: flex-end; }
@keyframes ricky-msg { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
.ricky-cont { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 8px; }
.ricky-burb { align-self: flex-start; max-width: 100%; padding: 9px 13px; border-radius: 4px 14px 14px 14px; font-size: 13.5px; line-height: 1.5; color: #1e293b; background: #fff; border: 1px solid var(--borde); white-space: pre-line; }
.ricky-burb--yo { max-width: 85%; color: #fff; background: var(--navy); border-color: var(--navy); border-radius: 14px 4px 14px 14px; }

/* Accesos rápidos */
.ricky-acc { display: grid; gap: 12px; padding: 12px; border-radius: 14px; background: #fff; border: 1px solid var(--borde); }
.ricky-acc__grupo h4 { margin: 0 0 7px; font-size: 10.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #94a3b8; }
.ricky-acc__mosaicos { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; }
.ricky-acc__mosaicos button { display: flex; flex-direction: column; align-items: center; gap: 6px; min-height: 74px; padding: 10px 6px 8px; border-radius: 11px;
    border: 1px solid transparent; background: #f8fafc; cursor: pointer; font: inherit; text-align: center; transition: background .15s, border-color .15s, transform .15s; }
.ricky-acc__mosaicos button:hover { background: #fff; border-color: color-mix(in srgb, var(--c) 45%, #fff); transform: translateY(-1px); }
.ricky-acc__mosaicos button:focus-visible { outline: 2px solid var(--c); outline-offset: 1px; }
.ricky-acc__ic { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; font-size: 16px; color: var(--c); background: color-mix(in srgb, var(--c) 13%, #fff); transition: transform .2s; }
.ricky-acc__mosaicos button:hover .ricky-acc__ic { transform: scale(1.08); }
.ricky-acc__mosaicos b { font-size: 11.5px; font-weight: 600; line-height: 1.25; color: var(--navy); }

/* Resultados */
.ricky-urg { display: grid; gap: 6px; }
.ricky-urg__tit { font-size: 10.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #b42318; }
.ricky-res { list-style: none; margin: 0; padding: 4px; display: grid; grid-template-columns: minmax(0, 1fr); border-radius: 12px; background: #fff; border: 1px solid var(--borde); }
.ricky-res li { min-width: 0; display: flex; align-items: center; gap: 10px; padding: 9px 8px; border-radius: 9px; }
.ricky-res li + li { border-top: 1px solid #f1f5f9; }
.ricky-res li.link { cursor: pointer; transition: background .15s; }
.ricky-res li.link:hover { background: #f8fafc; }
.ricky-res__ic { display: grid; place-items: center; width: 30px; height: 30px; flex: none; border-radius: 8px; font-size: 15px; color: var(--c); background: color-mix(in srgb, var(--c) 12%, #fff); }
.ricky-res__txt { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.ricky-res__txt b { font-size: 12.5px; font-weight: 700; color: var(--navy); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ricky-res__txt small { font-size: 11.5px; color: var(--tenue); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ricky-res__der { flex: none; display: flex; flex-direction: column; align-items: flex-end; gap: 3px; }
.ricky-res__der strong { font-size: 12.5px; font-weight: 700; color: #0f172a; font-variant-numeric: tabular-nums; white-space: nowrap; }
.ricky-res em { font-style: normal; font-size: 10.5px; font-weight: 700; padding: 1px 8px; border-radius: 999px; color: #b42318; background: #fee4e2; }
.ricky-res em.suave { color: #a15c07; background: #fff4e0; }
.ricky-res__acc { font-size: 10.5px; font-weight: 700; color: var(--azul); }
.ricky-res__ir { flex: none; color: #cbd5e1; font-size: 13px; transition: color .15s, transform .15s; }
.ricky-res li.link:hover .ricky-res__ir { color: var(--navy); transform: translateX(2px); }
.ricky-res__ver { display: grid; place-items: center; width: 24px; height: 24px; flex: none; border-radius: 7px; color: #94a3b8; font-size: 13px; }
.ricky-res__ver:hover { background: #eef2f7; color: var(--navy); }

.ricky-enlace { align-self: flex-start; display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 12px; border-radius: 9px; border: 1px solid #d3e0f7;
    background: #eff5ff; color: var(--azul-o); font: inherit; font-size: 12.5px; font-weight: 600; cursor: pointer; transition: background .15s; }
.ricky-enlace:hover { background: #e1ecff; }

/* Borrador */
.ricky-borr { min-width: 0; overflow: hidden; border-radius: 14px; background: #fff; border: 1px solid var(--borde); box-shadow: 0 6px 18px -14px rgba(10, 22, 40, .5); }
.ricky-borr.descartado { opacity: .55; }
.ricky-borr.guardado { border-color: #bfe0d3; }
.ricky-borr__head { display: flex; align-items: center; gap: 10px; padding: 11px 14px; border-bottom: 1px solid #eef2f6; border-top: 3px solid var(--c); }
.ricky-borr__ic { display: grid; place-items: center; width: 30px; height: 30px; flex: none; border-radius: 9px; color: var(--c); background: color-mix(in srgb, var(--c) 13%, #fff); font-size: 16px; }
.ricky-borr__tit { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.25; }
.ricky-borr__tit b { font-size: 13.5px; color: var(--navy); }
.ricky-borr__tit small { font-size: 11.5px; color: var(--tenue); }
.ricky-borr__est { flex: none; font-size: 11px; font-weight: 700; padding: 3px 9px; border-radius: 999px; color: #047857; background: #e3f6ee; }
.ricky-ficha { display: grid; gap: 2px; margin: 12px 14px 0; padding: 10px 12px; border-radius: 10px; background: #f8fafc; border: 1px solid #eef2f6; }
.ricky-ficha__fila { display: flex; justify-content: space-between; gap: 8px; font-size: 12.5px; color: #334155; }
.ricky-ficha__fila strong { color: var(--navy); font-variant-numeric: tabular-nums; }
.ricky-ficha small { font-size: 11.5px; color: var(--tenue); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ricky-ficha__nota { font-style: italic; }

.ricky-campos { border: none; margin: 0; padding: 12px 14px 4px; display: grid; gap: 11px; min-width: 0; }
.ricky-campos__dos { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 10px; }
.ricky-campo { position: relative; display: flex; flex-direction: column; gap: 5px; min-width: 0; }
.ricky-campo__lbl { font-size: 11.5px; font-weight: 600; color: #475569; }
.ricky-campo__lbl i { font-style: normal; color: #dc2626; }
.ricky-campo__lbl em { font-style: normal; font-weight: 500; color: #94a3b8; margin-left: 4px; }
.ricky-campo > small, .ricky-error { font-size: 11.5px; color: #dc2626; }
.ricky-campo input[type="text"], .ricky-campo input[type="date"], .ricky-campo textarea, .ricky-dinero {
    width: 100%; min-width: 0; min-height: 36px; padding: 7px 11px; border-radius: 9px; border: 1px solid #dbe3ec; background: #fbfcfe;
    font: inherit; font-size: 13px; color: #0f172a; box-shadow: none; outline: none; transition: border-color .15s, box-shadow .15s, background .15s; }
.ricky-campo textarea { resize: vertical; line-height: 1.45; }
.ricky-campo input:focus, .ricky-campo textarea:focus, .ricky-dinero:focus-within { background: #fff; border-color: var(--azul); box-shadow: 0 0 0 3px rgba(37, 99, 235, .14); }
.ricky-campo.error input, .ricky-campo.error textarea, .ricky-campo.error .ricky-dinero { border-color: #f0a3a3; background: #fffafa; }
.ricky-dinero { display: flex; align-items: center; gap: 4px; padding: 0 11px; }
.ricky-dinero i { font-style: normal; color: #94a3b8; font-weight: 600; }
.ricky-dinero input { flex: 1; min-width: 0; height: 34px; padding: 0; border: none !important; background: transparent; box-shadow: none !important; outline: none; font: inherit; font-size: 13px; font-variant-numeric: tabular-nums; }
.ricky-fijo { min-height: 36px; display: flex; align-items: center; padding: 0 11px; border-radius: 9px; background: #f1f5f9; font-size: 12.5px; color: #334155; }
.ricky-fijo em { font-style: normal; color: var(--tenue); margin-left: 4px; }
.ricky-saldo { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.ricky-saldo span { display: flex; flex-direction: column; padding: 8px 10px; border-radius: 10px; background: #eff5ff; font-size: 11px; color: #475569; }
.ricky-saldo span + span { background: #ecfdf5; }
.ricky-saldo b { font-size: 15px; color: var(--navy); font-variant-numeric: tabular-nums; }
.ricky-rapidos, .ricky-tipos { display: flex; flex-wrap: wrap; gap: 6px; }
.ricky-rapidos button, .ricky-tipos button { height: 30px; padding: 0 12px; border-radius: 999px; border: 1px solid #dbe3ec; background: #fbfcfe; color: #334155;
    font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; transition: background .15s, border-color .15s, color .15s; }
.ricky-rapidos button:hover, .ricky-tipos button:hover { border-color: var(--azul); color: var(--azul-o); }
.ricky-tipos button.on { color: #fff; background: var(--navy); border-color: var(--navy); }
.ricky-nota { margin: 0; font-size: 11.5px; color: #475569; background: #f8fafc; border: 1px solid #eef2f6; border-radius: 8px; padding: 7px 10px; }
.ricky-link { justify-self: start; padding: 0; border: none; background: none; color: var(--azul); font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; }
.ricky-link:hover { text-decoration: underline; }
.ricky-check { display: flex; align-items: center; gap: 8px; font-size: 12.5px; color: #334155; cursor: pointer; }
.ricky-check input { width: 16px; height: 16px; accent-color: var(--azul); }
.ricky-ok { color: #047857 !important; }
.ricky-opciones { position: absolute; top: 100%; left: 0; right: 0; z-index: 5; margin: 4px 0 0; padding: 4px; list-style: none; max-height: 190px; overflow-y: auto;
    background: #fff; border: 1px solid var(--borde); border-radius: 10px; box-shadow: 0 14px 30px -16px rgba(10, 22, 40, .5); }
.ricky-opciones li { display: flex; flex-direction: column; padding: 7px 9px; border-radius: 7px; cursor: pointer; }
.ricky-opciones li:hover { background: #f1f5f9; }
.ricky-opciones b { font-size: 12.5px; color: var(--navy); }
.ricky-opciones small { font-size: 11px; color: var(--tenue); }

.ricky-borr__aviso { margin: 4px 14px 0; padding: 8px 10px; border-radius: 9px; font-size: 12px; color: #b42318; background: #fef3f2; border: 1px solid #fecdca; }
.ricky-borr__acc { display: flex; justify-content: flex-end; gap: 8px; padding: 10px 14px 14px; }
.ricky-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; height: 36px; padding: 0 16px; border-radius: 9px; border: 1px solid var(--azul);
    cursor: pointer; font: inherit; font-size: 13px; font-weight: 600; color: #fff; background: var(--azul); transition: background .15s, border-color .15s; }
.ricky-btn:hover:not(:disabled) { background: var(--azul-o); border-color: var(--azul-o); }
.ricky-btn:disabled { opacity: .6; cursor: default; }
.ricky-btn--ghost { color: #475569; background: #fff; border-color: var(--borde); }
.ricky-btn--ghost:hover:not(:disabled) { background: #f8fafc; border-color: #cbd5e1; }
.ricky-giro { width: 13px; height: 13px; border-radius: 50%; border: 2px solid rgba(255, 255, 255, .45); border-top-color: #fff; animation: ricky-gira .7s linear infinite; }
@keyframes ricky-gira { to { transform: rotate(360deg); } }

.ricky-escribe { display: flex; gap: 4px; padding: 13px 14px; }
.ricky-escribe i { width: 6px; height: 6px; border-radius: 50%; background: #94a3b8; animation: ricky-punto 1.2s infinite; }
.ricky-escribe i:nth-child(2) { animation-delay: .15s; } .ricky-escribe i:nth-child(3) { animation-delay: .3s; }
@keyframes ricky-punto { 0%, 60%, 100% { opacity: .35; transform: none; } 30% { opacity: 1; transform: translateY(-3px); } }

.ricky-sug { display: flex; flex-wrap: wrap; gap: 6px; padding: 10px 14px 0; background: #fff; border-top: 1px solid var(--borde); }
.ricky-sug button { height: 28px; padding: 0 11px; border-radius: 8px; border: 1px solid var(--borde); background: #fff; color: var(--navy); font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; transition: background .15s, border-color .15s; }
.ricky-sug button:hover { background: #f1f5f9; border-color: #cbd5e1; }

.ricky-entrada { display: flex; align-items: center; gap: 6px; margin: 10px 14px 14px; padding: 4px 4px 4px 14px; border-radius: 12px; border: 1px solid var(--borde); background: #fff; transition: border-color .15s, box-shadow .15s; }
.ricky-entrada:focus-within { border-color: var(--azul); box-shadow: 0 0 0 3px rgba(37, 99, 235, .14); }
.ricky-entrada input { flex: 1; min-width: 0; height: 38px; padding: 0; border: none !important; box-shadow: none !important; outline: none; font: inherit; font-size: 13.5px; background: transparent; }
.ricky-entrada button { display: grid; place-items: center; width: 36px; height: 36px; flex: none; border-radius: 9px; border: none; color: #fff; background: var(--navy); font-size: 17px; cursor: pointer; transition: background .15s, opacity .15s; }
.ricky-entrada button:disabled { opacity: .35; cursor: default; }
.ricky-entrada button:not(:disabled):hover { background: #1e3a8a; }

.ricky-pop-enter-active { transition: opacity .18s ease-out, transform .32s cubic-bezier(.2, .8, .2, 1); }
.ricky-pop-leave-active { transition: opacity .14s ease-in, transform .24s cubic-bezier(.4, 0, 1, 1); }
.ricky-pop-enter-active, .ricky-pop-leave-active { transform-origin: bottom right; }
.ricky-pop-enter-from { opacity: 0; transform: scale(.65) translate(12px, 14px); }
.ricky-pop-leave-to { opacity: 0; transform: scale(.72) translate(8px, 10px); }
/* Panel: crece desde el botón (círculo que se expande) y al cerrar se recoge hacia él */
.ricky-panel { transform-origin: calc(100% - 28px) calc(100% - 28px); }
.ricky-panel-enter-active { transition: clip-path .5s cubic-bezier(.16, 1, .3, 1), transform .5s cubic-bezier(.16, 1, .3, 1), opacity .2s ease-out; will-change: clip-path, transform; }
.ricky-panel-leave-active { transition: clip-path .3s cubic-bezier(.55, 0, .75, .3), transform .3s cubic-bezier(.55, 0, .75, .3), opacity .3s ease-in .05s; will-change: clip-path, transform; }
.ricky-panel-enter-from, .ricky-panel-leave-to { opacity: 0; transform: translateY(14px) scale(.96); clip-path: circle(28px at calc(100% - 28px) calc(100% - 28px)); }
.ricky-panel-enter-to, .ricky-panel-leave-from { clip-path: circle(150% at calc(100% - 28px) calc(100% - 28px)); }
/* El contenido aparece en cascada mientras el panel termina de abrirse */
.ricky-panel-enter-active .ricky-head { animation: ricky-entra .42s cubic-bezier(.16, 1, .3, 1) .08s both; }
.ricky-panel-enter-active .ricky-lista { animation: ricky-entra .42s cubic-bezier(.16, 1, .3, 1) .15s both; }
.ricky-panel-enter-active .ricky-sug, .ricky-panel-enter-active .ricky-entrada { animation: ricky-entra .42s cubic-bezier(.16, 1, .3, 1) .22s both; }
@keyframes ricky-entra { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: none; } }
.ricky-num-enter-active, .ricky-num-leave-active { transition: opacity .2s, transform .3s cubic-bezier(.34, 1.4, .5, 1); }
.ricky-num-enter-from, .ricky-num-leave-to { opacity: 0; transform: scale(.3); }
.ricky-backdrop { display: none; }
.ricky-backdrop-enter-active { transition: opacity .26s ease; }
.ricky-backdrop-leave-active { transition: opacity .24s ease; }
.ricky-backdrop-enter-from, .ricky-backdrop-leave-to { opacity: 0; }

@media (max-width: 600px) {
    .ricky { right: 14px; bottom: 14px; }
    /* En el celular el chat sube como hoja desde abajo y el botón se oculta (se cierra con la flecha o tocando fuera) */
    .ricky-panel { position: fixed; inset: 8px; width: auto; height: auto; }
    .ricky-panel-enter-active { transition: transform .42s cubic-bezier(.16, 1, .3, 1), opacity .2s ease-out; }
    .ricky-panel-leave-active { transition: transform .28s cubic-bezier(.55, 0, .75, .3), opacity .28s ease-in; }
    .ricky-panel-enter-from, .ricky-panel-leave-to { opacity: 0; transform: translateY(60px); clip-path: none; }
    .ricky-panel-enter-to, .ricky-panel-leave-from { clip-path: none; }
    .ricky-backdrop { display: block; position: fixed; inset: 0; z-index: 0; border: 0; background: rgba(10, 22, 40, .24); backdrop-filter: blur(8px); cursor: pointer; }
    .ricky-acc__mosaicos b { font-size: 11px; }
}
@media (prefers-reduced-motion: reduce) { .ricky * { animation: none !important; transition: none !important; } }
</style>
