<?php

namespace App\Support;

use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\MovimientoPoliza;
use App\Models\Persona;
use App\Models\Poliza;
use App\Models\TipoIva;
use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Ricky: asistente del sistema RIC.
 *
 * Funciona con reglas (sin IA) y, si hay clave de Gemini en el .env, usa la IA
 * solo para entender frases que las reglas no reconocen y para el saludo.
 * Nunca guarda nada por sí mismo: arma «borradores» que el usuario confirma y
 * que se envían a las mismas rutas que usa el sistema (con sus permisos).
 * Todo se limita a la empresa activa y, para el capturista, a sus pólizas.
 */
class Ricky
{
    private const MESES = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
        'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];

    private const NOMBRE_MES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    private const ESTATUS = ['CAPTURADO' => 'Capturado', 'PENDIENTE' => 'Pendiente', 'REVISADO' => 'Revisado', 'AUTORIZADO' => 'Autorizado',
        'ABONADO' => 'Abonado', 'LIQUIDADO' => 'Liquidado', 'CERRADO' => 'Cerrado'];

    /** Palabras que no son nombre de persona (para detectar «gastos de Juan Pérez»). */
    private const VOCABULARIO = ['gasto', 'gastos', 'egreso', 'egresos', 'ingreso', 'ingresos', 'pago', 'pagos', 'cobro', 'cobros', 'venta', 'ventas',
        'reporte', 'reportes', 'resumen', 'balance', 'total', 'totales', 'movimiento', 'movimientos', 'poliza', 'polizas', 'cuanto', 'cuantos', 'cuanta',
        'hemos', 'hecho', 'pagado', 'pagamos', 'cobrado', 'cobramos', 'gastado', 'gastamos', 'recibido', 'recibimos', 'le', 'les', 'lo', 'nos', 'me', 'dame',
        'muestrame', 'mostrar', 'ver', 'quiero', 'saber', 'generar', 'genera', 'hazme', 'haz', 'un', 'una', 'de', 'del', 'la', 'el', 'los', 'las', 'a', 'al',
        'en', 'con', 'para', 'por', 'que', 'y', 'o', 'se', 'su', 'sus', 'mi', 'mis', 'persona', 'personas', 'proveedor', 'proveedores', 'cliente', 'clientes',
        'empleado', 'empleados', 'fiscal', 'fiscales', 'no', 'nomina', 'traspaso', 'traspasos', 'fecha', 'fechas', 'periodo', 'dia', 'dias', 'mes', 'semana',
        'ano', 'hoy', 'ayer', 'este', 'esta', 'pasado', 'pasada', 'ultimo', 'ultimos', 'ultima', 'ultimas', 'actual', 'entre', 'desde', 'hasta', 'todo',
        'todos', 'todas', 'empresa', 'cuenta', 'cuentas', 'registrado', 'registrados', 'hubo', 'hay', 'tenemos', 'tengo', 'fue', 'fueron', 'detalle',
        'detallado', 'general', 'monto', 'montos', 'dinero', 'favor', 'porfa', 'plis', 'porfavor', 'ricky', 'oye', 'hola', 'mas', 'menos', 'grandes',
        'mayores', 'principales', 'top', 'quien', 'quienes', 'cual', 'cuales', 'como', 'va', 'van', 'vamos', 'datos', 'informacion', 'busca', 'buscar',
        'encuentra', 'consulta', 'consultar', 'sobre', 'acerca', 'contra', 'egresado', 'ingresado', 'diferidas', 'diferida', 'pagar', 'cobrar',
        'abonos', 'abono', 'saldo', 'saldos', 'vencidas', 'vencida', 'vencer', 'pendientes', 'pendiente', 'personal', 'sueldos', 'salarios',
        'capturar', 'captura', 'capturame', 'registrar', 'registra', 'registrame', 'crear', 'crea', 'creame', 'nuevo', 'nueva', 'agrega', 'agregar',
        'alta', 'da', 'dar', 'levanta', 'levantar', 'hacer', 'abona', 'abonar', 'liquida', 'liquidar', 'revisa', 'revisar', 'autoriza', 'autorizar',
        'rechaza', 'rechazar', 'cierra', 'cerrar', 'credito', 'plazo', 'despues', 'vence', 'compra', 'compras', 'entrada', 'salida', 'pesos', 'mxn',
        'folio', 'pol', 'num', 'numero', 'iva', 'factura', 'facturas', 'mil', 'cobrado', 'pagada', 'pagadas', 'cobradas', 'muestra', 'dime', 'cuantas'];

    private Usuario $u;

    private ?int $empresaId = null;

    private ?string $empresaNombre = null;

    public function __construct(Usuario $u)
    {
        $this->u = $u;
        $ids = $u->empresas()->where('activo', true)->pluck('empresas.id')->map(fn ($id) => (int) $id)->all();
        $activa = (int) (session('empresa_movimientos') ?: session('empresa_seleccionada'));
        $this->empresaId = in_array($activa, $ids, true) ? $activa : ($ids[0] ?? null);
        $this->empresaNombre = $this->empresaId ? Empresa::whereKey($this->empresaId)->value('nombre_empresa') : null;
    }

    // =====================================================================
    // Entrada principal
    // =====================================================================

    public function responder(string $mensaje, bool $conGemini = true): array
    {
        $original = trim($mensaje);
        $t = $this->normalizar($original);

        if (! $this->empresaId) {
            return $this->r('No tienes ninguna empresa activa asignada, así que no puedo consultar pólizas. Pídele a un superusuario que te asigne una.');
        }

        if ($t === '' || preg_match('/^(hola|buen(os|as)? (dias|tardes|noches)|que tal|hey|ayuda|menu|inicio|que (puedes|sabes) hacer|en que me ayudas|como funcionas)\b/', $t)) {
            return $this->saludo();
        }
        if (preg_match('/^(gracias|muchas gracias|ok gracias|perfecto|excelente|listo)\b/', $t)) {
            return $this->r('Con gusto. Aquí sigo si necesitas otra consulta o registrar algo.', sugerencias: $this->sugerenciasBase());
        }

        $folio = $this->folio($t);

        // Abonos («abona 5000 a la póliza 12», «registrar abono», «liquida la 0012»)
        if (preg_match('/\b(abon(a|ar|o|ale|arle)|liquid(a|ar|ala|arla)|paga(r)? (la|el)? ?(poliza|folio)|registra(r)? (un )?(pago|cobro) (a|de) (la )?(poliza|folio))\b/', $t)) {
            return $folio ? $this->borradorAbono($folio, $t) : $this->diferidas($t, paraAbonar: true);
        }

        // Revisar / autorizar / rechazar / cerrar una póliza concreta
        if ($folio && preg_match('/\b(revis|autoriz|aprueb|aprob|rechaz|regres|devuelv|cierr|cerr)/', $t)) {
            return $this->borradorAccion($folio, $t);
        }

        // Abrir la captura de una póliza
        if (preg_match('/\b(nuev[oa]|captur(a|ar)|registr(a|ar)|crea(r)?|agreg(a|ar)|alta de|da(r)? de alta|levant(a|ar)|hacer|haz)\b.*\b(poliza|gasto|egreso|ingreso|traspaso|nomina|movimiento|cobro|pago|venta|compra)\b/', $t)
            && ! preg_match('/\b(reporte|cuanto|cuantos|total)\b/', $t)) {
            return $this->borradorCaptura($t, $original);
        }

        if (preg_match('/\b(venc|por pagar|por cobrar|diferid|deud|adeud|debemos|nos deben|cuentas por)/', $t)) {
            return $this->diferidas($t);
        }

        if (preg_match('/\b(por revisar|por autorizar|pendientes? de (revision|revisar|autoriza)|que (tengo|hay) (que|por) (revisar|autorizar)|sin revisar|sin autorizar|pendientes)\b/', $t)) {
            return $this->porAtender($t);
        }

        if (preg_match('/\bsaldos?\b|\bcuanto (hay|tengo|tenemos|queda) en\b|\bfondeadora/', $t)) {
            return $this->saldos($t);
        }

        if (preg_match('/\b(gast|egres|ingres|cobr|pag(os|ado|amos)|vent|reporte|cuanto|total|resumen|balance|movimientos)/', $t)) {
            return $this->reporte($t);
        }

        if ($folio && preg_match('/\b(poliza|folio)\b/', $t)) {
            return $this->detalle($folio);
        }

        if (preg_match('/\b(busca(r)?|encuentra|datos|informacion|rfc|persona|proveedor|cliente|empleado)\b/', $t)) {
            return $this->buscarPersonas($t);
        }

        if ($conGemini && ($ia = $this->conGemini($original))) {
            return $ia;
        }

        return $this->r(
            'No te entendí del todo. Puedo darte reportes de gastos o ingresos por fecha o por persona, avisarte qué vence, '
            .'revisar o autorizar pólizas, registrar abonos y abrir la captura de una póliza.',
            sugerencias: $this->sugerenciasBase(),
            entendido: false,
        );
    }

    // =====================================================================
    // Saludo y resumen proactivo
    // =====================================================================

    /** Conteos para la burbuja del botón y el panel de bienvenida. */
    public function resumen(): array
    {
        if (! $this->empresaId) {
            return ['conteos' => [], 'alertas' => [], 'urgentes' => 0, 'empresa' => null];
        }
        $hoy = Carbon::today();
        $c = ['vencidas' => 0, 'por_vencer' => 0, 'por_revisar' => 0, 'por_autorizar' => 0, 'capturadas_hoy' => 0];
        $alertas = [];

        foreach ($this->diferidasAbiertas()->get() as $p) {
            if (! $p->fecha_vencimiento) {
                continue;
            }
            $saldo = $this->saldoPoliza($p);
            if ($saldo <= 0.01) {
                continue;
            }
            $f = Carbon::parse($p->fecha_vencimiento);
            if ($f->lt($hoy)) {
                $c['vencidas']++;
                $alertas[] = $this->itemPoliza($p, $saldo, 'Vencida', '#dc2626', 3);
            } elseif ($f->lte($hoy->copy()->addDays(7))) {
                $c['por_vencer']++;
                $alertas[] = $this->itemPoliza($p, $saldo, $f->isSameDay($hoy) ? 'Vence hoy' : 'Por vencer', '#d97706', 2);
            }
        }
        if ($this->puede('revisar-polizas')) {
            $c['por_revisar'] = $this->polizas()->whereIn('estatus', ['CAPTURADO', 'PENDIENTE'])->whereNull('fecha_cierre')->count();
        }
        if ($this->puede('autorizar-polizas')) {
            $c['por_autorizar'] = $this->polizas()->where('estatus', 'REVISADO')->whereNull('fecha_cierre')->count();
        }
        $c['capturadas_hoy'] = $this->polizas()->whereDate('created_at', $hoy)->count();

        usort($alertas, fn ($a, $b) => $b['peso'] <=> $a['peso']);

        return [
            'conteos' => $c,
            'alertas' => array_slice($alertas, 0, 4),
            'urgentes' => $c['vencidas'] + $c['por_autorizar'] + $c['por_revisar'],
            'empresa' => $this->empresaNombre,
        ];
    }

    private function saludo(): array
    {
        $res = $this->resumen();
        $c = $res['conteos'];
        $partes = array_filter([
            $c['vencidas'] ? $c['vencidas'].' '.($c['vencidas'] === 1 ? 'póliza por pagar vencida' : 'pólizas por pagar vencidas') : null,
            $c['por_vencer'] ? $c['por_vencer'].' por vencer esta semana' : null,
            $c['por_revisar'] ? $c['por_revisar'].' por revisar' : null,
            $c['por_autorizar'] ? $c['por_autorizar'].' por autorizar' : null,
        ]);
        $nombre = Str::of($this->u->nombre_completo ?: $this->u->nombre_usuario)->explode(' ')->first();
        $texto = 'Hola, '.Str::title(Str::lower($nombre)).'. Estás en '.$this->empresaNombre.'. '
            .($partes ? 'Hoy tienes '.$this->lista($partes).'.' : 'No hay nada urgente por ahora.');

        if ($partes && ($ia = $this->saludoGemini($res))) {
            $texto = $ia;
        }

        return $this->r($texto, items: $this->accesos(), alertas: $res['alertas']);
    }

    /** Mosaicos de la bienvenida, agrupados y según lo que el usuario puede hacer. */
    private function accesos(): array
    {
        $a = fn (string $grupo, string $titulo, string $enviar, string $icono, string $color, string $detalle = '') => compact('grupo', 'titulo', 'enviar', 'icono', 'color', 'detalle');

        return array_values(array_filter([
            $a('Consultar', 'Gastos del mes', 'Gastos de este mes', 'egreso', '#dc2626', 'Total y a quién se le pagó'),
            $a('Consultar', 'Ingresos del mes', 'Ingresos de este mes', 'ingreso', '#059669', 'Total y de quién se recibió'),
            $a('Consultar', 'Saldos', 'Saldos de mis cuentas', 'cuenta', '#2563eb', 'Cuentas fondeadoras'),
            $a('Dar seguimiento', 'Por vencer', 'Pólizas por vencer', 'alerta', '#d97706', 'Por pagar y por cobrar'),
            $this->puede('revisar-polizas') ? $a('Dar seguimiento', 'Por revisar', 'Pólizas por revisar', 'revisar', '#7c3aed', 'Capturadas o pendientes') : null,
            $this->puede('autorizar-polizas') ? $a('Dar seguimiento', 'Por autorizar', 'Pólizas por autorizar', 'autorizar', '#0f766e', 'Ya revisadas') : null,
            ! $this->puede('revisar-polizas') && ! $this->puede('autorizar-polizas') ? $a('Dar seguimiento', 'En proceso', 'Pólizas pendientes', 'revisar', '#7c3aed', 'Mis pólizas sin autorizar') : null,
            $this->puede('crear-movimientos') ? $a('Registrar', 'Capturar gasto', 'Capturar un gasto', 'egreso', '#dc2626', 'Abre la captura de egreso') : null,
            $this->puede('crear-movimientos') ? $a('Registrar', 'Capturar ingreso', 'Capturar un ingreso', 'ingreso', '#059669', 'Abre la captura de ingreso') : null,
            $this->puede('crear-movimientos') ? $a('Registrar', 'Registrar abono', 'Registrar un abono', 'abono', '#2563eb', 'A una póliza por pagar o cobrar') : null,
        ]));
    }

    private function sugerenciasBase(): array
    {
        return array_values(array_filter([
            'Gastos de este mes',
            'Pólizas por vencer',
            $this->puede('revisar-polizas') ? 'Pólizas por revisar' : null,
            $this->puede('autorizar-polizas') ? 'Pólizas por autorizar' : null,
            $this->puede('crear-movimientos') ? 'Capturar un gasto' : null,
        ]));
    }

    // =====================================================================
    // Consultas
    // =====================================================================

    /** Pólizas por pagar / por cobrar con saldo pendiente. */
    private function diferidas(string $t, bool $paraAbonar = false): array
    {
        $hoy = Carbon::today();
        $tipo = preg_match('/por cobrar|nos deben|cobrar|ingres/', $t) ? 'INGRESO' : (preg_match('/por pagar|debemos|pagar|egres|proveedor/', $t) ? 'EGRESO' : null);
        $soloVencidas = (bool) preg_match('/\bvencid/', $t);
        $persona = $this->personaMencionada($t);

        $q = $this->diferidasAbiertas()->with('persona')
            ->when($tipo, fn (Builder $q) => $q->where('tipo_poliza', $tipo))
            ->when($persona, fn (Builder $q) => $q->where('id_persona', $persona->id_persona))
            ->when($soloVencidas, fn (Builder $q) => $q->whereDate('fecha_vencimiento', '<', $hoy))
            ->orderByRaw('fecha_vencimiento IS NULL')->orderBy('fecha_vencimiento');

        $items = [];
        $total = 0;
        $n = 0;
        foreach ($q->limit(60)->get() as $p) {
            $saldo = $this->saldoPoliza($p);
            if ($saldo <= 0.01) {
                continue;
            }
            $n++;
            $total += $saldo;
            if (count($items) < 8) {
                $f = $p->fecha_vencimiento ? Carbon::parse($p->fecha_vencimiento) : null;
                $etiqueta = ! $f ? null : ($f->lt($hoy) ? 'Vencida' : ($f->lte($hoy->copy()->addDays(7)) ? 'Por vencer' : null));
                $item = $this->itemPoliza($p, $saldo, $etiqueta, $etiqueta === 'Vencida' ? '#dc2626' : ($etiqueta ? '#d97706' : '#2563eb'));
                if ($paraAbonar || $this->puede('crear-movimientos')) {
                    $item['accion'] = 'Abonar a la póliza '.$p->folio;
                }
                $items[] = $item;
            }
        }

        $que = $tipo === 'INGRESO' ? 'por cobrar' : ($tipo === 'EGRESO' ? 'por pagar' : 'por pagar o por cobrar');
        $de = $persona ? ' de '.Str::squish($persona->nombre_completo) : '';
        if (! $n) {
            $otro = $tipo ? ($tipo === 'INGRESO' ? 'EGRESO' : 'INGRESO') : null;
            $hayOtro = $otro && $this->diferidasAbiertas()->where('tipo_poliza', $otro)->exists();

            return $this->r("No hay pólizas {$que}{$de} ".($soloVencidas ? 'vencidas' : 'con saldo pendiente').'.'
                .($hayOtro ? ' Sí hay pólizas '.($otro === 'INGRESO' ? 'por cobrar' : 'por pagar').'.' : ''),
                sugerencias: array_values(array_filter([$hayOtro ? ($otro === 'INGRESO' ? 'Pólizas por cobrar' : 'Pólizas por pagar') : null, 'Gastos de este mes'])));
        }

        $texto = ($paraAbonar ? '¿A cuál quieres abonar? ' : '')
            ."Hay {$n} ".($n === 1 ? 'póliza' : 'pólizas')." {$que}{$de}".($soloVencidas ? ' vencidas' : '')
            .' con un saldo pendiente de '.$this->dinero($total).'.'
            .($n > count($items) ? ' Te muestro las '.count($items).' más próximas a vencer.' : '');

        return $this->r($texto, items: $items,
            enlace: ['texto' => 'Ver diferidas', 'url' => route('movimientos.index', ['vista' => 'diferidas'])],
            sugerencias: $paraAbonar ? [] : ['Solo las vencidas', 'Gastos de este mes']);
    }

    /** Pólizas que esperan revisión o autorización de este usuario. */
    private function porAtender(string $t): array
    {
        $quiereAutorizar = (bool) preg_match('/autoriz|aprob/', $t);
        $quiereRevisar = (bool) preg_match('/revis/', $t);
        $puedeRev = $this->puede('revisar-polizas');
        $puedeAut = $this->puede('autorizar-polizas');

        if (! $puedeRev && ! $puedeAut) {
            // Capturista o lector: sus pólizas que siguen en proceso.
            $ps = $this->polizas()->with('persona')->whereIn('estatus', ['CAPTURADO', 'PENDIENTE', 'REVISADO'])->whereNull('fecha_cierre')
                ->orderByDesc('fecha_poliza')->limit(8)->get();
            if ($ps->isEmpty()) {
                return $this->r('No tienes pólizas en proceso de revisión o autorización.');
            }

            return $this->r('Estas pólizas siguen en proceso (revisión o autorización):', items: $ps->map(fn ($p) => $this->itemPoliza($p))->all());
        }

        $estatus = match (true) {
            $quiereAutorizar && $puedeAut => ['REVISADO'],
            $quiereRevisar && $puedeRev => ['CAPTURADO', 'PENDIENTE'],
            $puedeRev && $puedeAut => ['CAPTURADO', 'PENDIENTE', 'REVISADO'],
            $puedeAut => ['REVISADO'],
            default => ['CAPTURADO', 'PENDIENTE'],
        };
        if (($quiereAutorizar && ! $puedeAut) || ($quiereRevisar && ! $puedeRev && ! $quiereAutorizar)) {
            return $this->r('Tu perfil no puede '.($quiereAutorizar ? 'autorizar' : 'revisar').' pólizas.');
        }

        $q = $this->polizas()->with('persona')->whereIn('estatus', $estatus)->whereNull('fecha_cierre');
        $n = (clone $q)->count();
        if (! $n) {
            return $this->r('No hay pólizas '.(in_array('REVISADO', $estatus, true) && count($estatus) === 1 ? 'por autorizar' : 'por revisar').'. Todo al día.');
        }
        $items = $q->orderBy('fecha_poliza')->limit(8)->get()->map(function ($p) {
            $i = $this->itemPoliza($p);
            $i['accion'] = ($p->estatus === 'REVISADO' ? 'Autorizar' : 'Revisar').' la póliza '.$p->folio;

            return $i;
        })->all();
        $que = $estatus === ['REVISADO'] ? 'por autorizar' : (in_array('REVISADO', $estatus, true) ? 'por revisar o autorizar' : 'por revisar');

        return $this->r("Tienes {$n} ".($n === 1 ? 'póliza' : 'pólizas')." {$que}. Toca una para atenderla.", items: $items,
            enlace: ['texto' => 'Ver pendientes', 'url' => route('movimientos.index', ['vista' => 'pendientes', 'sin_fecha' => 1])]);
    }

    /** Saldos de las cuentas fondeadoras (las asignadas, para el capturista). */
    private function saldos(string $t): array
    {
        $q = Cuenta::query()->where('id_empresa', $this->empresaId)->where('fondeo_c', 1)->where('en_uso', true);
        if ($this->u->tipo_usuario === 'CAPTURISTA') {
            $q->whereIn('id_cuenta', $this->u->idsFondeadorasAsignadas($this->empresaId));
        }
        $cuentas = $q->orderBy('nombre_cuenta')->get(['id_cuenta', 'nombre_cuenta', 'codigo_cuenta']);
        if ($cuentas->isEmpty()) {
            return $this->r('No hay cuentas fondeadoras '.($this->u->tipo_usuario === 'CAPTURISTA' ? 'asignadas a ti ' : '').'en '.$this->empresaNombre.'.');
        }
        // «saldo de bancos»: si nombra una cuenta, solo esa.
        $nombradas = $cuentas->filter(fn ($c) => Str::contains($t, $this->normalizar($c->nombre_cuenta)));
        if ($nombradas->isNotEmpty()) {
            $cuentas = $nombradas;
        }

        $total = 0;
        $items = $cuentas->map(function ($c) use (&$total) {
            $s = $this->saldoCuenta((int) $c->id_cuenta);
            $total += $s;

            return ['titulo' => $c->nombre_cuenta, 'detalle' => $c->codigo_cuenta ? 'Cuenta '.$c->codigo_cuenta : 'Cuenta fondeadora',
                'monto' => $this->dinero($s), 'color' => $s < 0 ? '#dc2626' : '#059669', 'icono' => 'cuenta'];
        })->values()->all();

        $texto = count($items) === 1
            ? 'El saldo de '.$items[0]['titulo'].' es de '.$items[0]['monto'].'.'
            : 'Saldo de tus '.count($items).' cuentas fondeadoras en '.$this->empresaNombre.': '.$this->dinero($total).' en total.';

        return $this->r($texto, items: $items, sugerencias: ['Gastos de este mes', 'Ingresos de este mes']);
    }

    /** Reporte de gastos / ingresos por periodo, persona, categoría. */
    private function reporte(string $t): array
    {
        [$desde, $hasta, $periodo] = $this->rango($t) ?? [Carbon::today()->startOfMonth(), Carbon::today(), 'este mes'];
        $soloGastos = (bool) preg_match('/\b(gast|egres|pag(o|os|ado|amos)|compr|salid)/', $t);
        $soloIngresos = (bool) preg_match('/\b(ingres|cobr|vent|entrad|recib)/', $t);
        $tipos = $soloGastos && ! $soloIngresos ? ['EGRESO'] : ($soloIngresos && ! $soloGastos ? ['INGRESO'] : ['EGRESO', 'INGRESO']);
        $categoria = preg_match('/\bno fiscal/', $t) ? 'NO_FISCAL' : (preg_match('/\bfiscal/', $t) ? 'FISCAL' : null);
        $persona = $this->personaMencionada($t);
        $nombreBuscado = $persona ? null : $this->restoDeNombre($t);

        $base = fn () => $this->polizas()->where('es_por_pagar', false)->whereIn('tipo_poliza', $tipos)
            ->whereDate('fecha_poliza', '>=', $desde)->whereDate('fecha_poliza', '<=', $hasta)
            ->when($categoria, fn (Builder $q) => $q->where('categoria', $categoria))
            ->when($persona, fn (Builder $q) => $q->where('id_persona', $persona->id_persona));

        $totales = MovimientoPoliza::query()->join('polizas', 'polizas.id', '=', 'movimientos_poliza.id_poliza')
            ->whereIn('movimientos_poliza.id_poliza', $base()->select('polizas.id'))
            ->groupBy('polizas.tipo_poliza')
            ->selectRaw('polizas.tipo_poliza as tipo, SUM(ABS(movimientos_poliza.monto)) as total, COUNT(DISTINCT polizas.id) as n')
            ->get()->keyBy('tipo');

        $gastos = (float) ($totales['EGRESO']->total ?? 0);
        $ingresos = (float) ($totales['INGRESO']->total ?? 0);
        $n = (int) ($totales['EGRESO']->n ?? 0) + (int) ($totales['INGRESO']->n ?? 0);
        $de = $persona ? ' de '.Str::squish($persona->nombre_completo) : '';
        $cat = $categoria ? ($categoria === 'FISCAL' ? ' fiscales' : ' no fiscales') : '';
        $aviso = $nombreBuscado ? 'No encontré a «'.$nombreBuscado.'» entre las personas, así que te doy el total general. ' : '';

        if (! $n) {
            return $this->r($aviso.'No hay '.($tipos === ['EGRESO'] ? 'gastos' : ($tipos === ['INGRESO'] ? 'ingresos' : 'movimientos'))."{$cat}{$de} {$periodo}.",
                sugerencias: ['Gastos del mes pasado', 'Gastos de este año']);
        }

        if ($tipos === ['EGRESO']) {
            $texto = "Gastos{$cat}{$de} {$periodo}: ".$this->dinero($gastos).' en '.$n.' '.($n === 1 ? 'póliza' : 'pólizas').'.';
        } elseif ($tipos === ['INGRESO']) {
            $texto = "Ingresos{$cat}{$de} {$periodo}: ".$this->dinero($ingresos).' en '.$n.' '.($n === 1 ? 'póliza' : 'pólizas').'.';
        } else {
            $texto = "Movimientos{$cat}{$de} {$periodo}: ingresos por ".$this->dinero($ingresos).', gastos por '.$this->dinero($gastos)
                .' y un balance de '.$this->dinero($ingresos - $gastos).'.';
        }

        // Pólizas por pagar registradas en el periodo (aún no son salida de dinero).
        $diferido = MovimientoPoliza::query()->join('polizas', 'polizas.id', '=', 'movimientos_poliza.id_poliza')
            ->whereIn('movimientos_poliza.id_poliza', $this->polizas()->where('es_por_pagar', true)->whereIn('tipo_poliza', $tipos)
                ->whereDate('fecha_poliza', '>=', $desde)->whereDate('fecha_poliza', '<=', $hasta)
                ->when($categoria, fn (Builder $q) => $q->where('categoria', $categoria))
                ->when($persona, fn (Builder $q) => $q->where('id_persona', $persona->id_persona))->select('polizas.id'))
            ->sum(DB::raw('ABS(movimientos_poliza.monto)'));
        if ($diferido > 0) {
            $texto .= ' Además se registraron '.$this->dinero((float) $diferido).' en pólizas por pagar o por cobrar (cuentan cuando se abonan).';
        }

        $items = [];
        if ($persona) {
            // De una persona: sus últimas pólizas del periodo.
            foreach ($base()->with('persona')->orderByDesc('fecha_poliza')->limit(8)->get() as $p) {
                $items[] = $this->itemPoliza($p);
            }
        } else {
            // General: a quién se le pagó / de quién se recibió más.
            $top = MovimientoPoliza::query()->join('polizas', 'polizas.id', '=', 'movimientos_poliza.id_poliza')
                ->leftJoin('personas', 'personas.id_persona', '=', 'polizas.id_persona')
                ->whereIn('movimientos_poliza.id_poliza', $base()->select('polizas.id'))
                ->groupBy('polizas.id_persona', 'personas.Nombre', 'personas.Paterno', 'personas.Materno', 'polizas.tipo_poliza')
                ->selectRaw('polizas.id_persona, personas.Nombre as n1, personas.Paterno as n2, personas.Materno as n3, polizas.tipo_poliza as tipo, SUM(ABS(movimientos_poliza.monto)) as total, COUNT(DISTINCT polizas.id) as n')
                ->orderByDesc('total')->limit(6)->get();
            foreach ($top as $r) {
                $nombre = Str::squish("{$r->n1} {$r->n2} {$r->n3}") ?: 'Sin persona';
                $items[] = ['titulo' => $nombre, 'detalle' => ($r->tipo === 'EGRESO' ? 'Gasto' : 'Ingreso').' · '.$r->n.' '.($r->n == 1 ? 'póliza' : 'pólizas'),
                    'monto' => $this->dinero((float) $r->total), 'color' => $r->tipo === 'EGRESO' ? '#dc2626' : '#059669', 'icono' => 'persona',
                    'accion' => $r->id_persona ? ($r->tipo === 'EGRESO' ? 'Gastos' : 'Ingresos')." de {$nombre} {$periodo}" : null];
            }
        }

        $filtros = array_filter(['fecha_desde' => $desde->toDateString(), 'fecha_hasta' => $hasta->toDateString(),
            'tipo_poliza' => count($tipos) === 1 ? $tipos[0] : null, 'persona' => $persona ? Str::squish($persona->nombre_completo) : null]);

        return $this->r($aviso.$texto, items: $items,
            enlace: ['texto' => 'Ver en Movimientos', 'url' => route('movimientos.index', $filtros)],
            sugerencias: array_values(array_filter([
                $tipos === ['EGRESO'] ? 'Ingresos '.$periodo : 'Gastos '.$periodo,
                $periodo !== 'el mes pasado' ? 'Gastos del mes pasado' : 'Gastos de este año',
                $this->puede('ver-reportes') ? null : null,
            ])));
    }

    /** Ficha de una póliza con lo que el usuario puede hacer con ella. */
    private function detalle(string $folio): array
    {
        $p = $this->buscarPoliza($folio);
        if (! $p) {
            return $this->r("No encontré la póliza {$folio} en ".$this->empresaNombre.'.');
        }
        $saldo = $p->es_por_pagar ? $this->saldoPoliza($p) : null;
        $texto = 'Póliza '.$p->folio.': '.Str::lower($p->tipo_poliza).' '.($p->categoria === 'FISCAL' ? 'fiscal' : 'no fiscal')
            .' del '.$this->fecha($p->fecha_poliza).' por '.$this->dinero(abs($this->montoPoliza($p)))
            .($p->persona ? ' con '.Str::squish($p->persona->nombre_completo) : '').'. Estatus: '.$this->estatus($p->estatus).'.'
            .($saldo !== null ? ' Saldo pendiente: '.$this->dinero($saldo).($p->fecha_vencimiento ? ', vence el '.$this->fecha($p->fecha_vencimiento) : '').'.' : '')
            .($p->fecha_cierre ? ' Está marcada como cerrada.' : '');

        return $this->r($texto, items: [$this->itemPoliza($p, $saldo)], sugerencias: $this->accionesPara($p));
    }

    private function buscarPersonas(string $t): array
    {
        if (! $this->puede('ver-personas')) {
            return $this->r('Tu perfil no puede consultar el padrón de personas.');
        }
        $nombre = $this->restoDeNombre($t, permitirCorto: true);
        if (! $nombre) {
            return $this->r('¿A quién busco? Escribe por ejemplo «busca a Juan Pérez» o un RFC.');
        }
        $ps = $this->consultaPersonas($nombre)->limit(6)->get();
        if ($ps->isEmpty()) {
            return $this->r("No encontré personas que coincidan con «{$nombre}».");
        }
        $items = $ps->map(fn ($p) => ['titulo' => Str::squish($p->nombre_completo), 'detalle' => trim(($p->rfc ?: 'Sin RFC').($p->empleado ? ' · Empleado' : '')),
            'url' => route('personas.show', $p->id_persona), 'icono' => 'persona', 'accion' => 'Reporte de '.Str::squish($p->nombre_completo).' este año'])->all();

        return $this->r($ps->count() === 1 ? 'Encontré a esta persona:' : 'Encontré estas personas:', items: $items);
    }

    // =====================================================================
    // Borradores (el usuario los confirma en el chat)
    // =====================================================================

    private function borradorAccion(string $folio, string $t): array
    {
        $p = $this->buscarPoliza($folio);
        if (! $p) {
            return $this->r("No encontré la póliza {$folio} en ".$this->empresaNombre.'.');
        }
        $accion = match (true) {
            (bool) preg_match('/rechaz|regres|devuelv/', $t) => 'rechazar',
            (bool) preg_match('/cierr|cerr/', $t) => 'cerrar',
            (bool) preg_match('/autoriz|aprueb|aprob/', $t) => 'autorizar',
            default => 'revisar',
        };

        $error = match ($accion) {
            'revisar' => ! $this->puede('revisar-polizas') ? 'Tu perfil no puede revisar pólizas.'
                : (! in_array($p->estatus, ['CAPTURADO', 'PENDIENTE'], true) ? 'La póliza '.$p->folio.' está '.Str::lower($this->estatus($p->estatus)).'; solo se revisan las capturadas o pendientes.' : null),
            'autorizar' => ! $this->puede('autorizar-polizas') ? 'Tu perfil no puede autorizar pólizas.'
                : ($p->estatus !== 'REVISADO' ? 'La póliza '.$p->folio.' está '.Str::lower($this->estatus($p->estatus)).'; primero debe estar revisada.' : null),
            'rechazar' => ! $this->puede('editar-movimientos') ? 'Tu perfil no puede rechazar pólizas.'
                : (! in_array($p->estatus, ['REVISADO', 'AUTORIZADO'], true) ? 'Solo se rechazan pólizas revisadas o autorizadas; la '.$p->folio.' está '.Str::lower($this->estatus($p->estatus)).'.' : null),
            'cerrar' => ! $this->puede('editar-movimientos') ? 'Tu perfil no puede cerrar pólizas.'
                : (in_array($p->estatus, ['LIQUIDADO', 'AUTORIZADO'], true) ? 'No se puede cerrar una póliza '.Str::lower($this->estatus($p->estatus)).'.'
                    : ($p->fecha_cierre ? 'La póliza '.$p->folio.' ya está marcada como cerrada.' : null)),
        };
        if ($error) {
            return $this->r($error, items: [$this->itemPoliza($p)], sugerencias: $this->accionesPara($p));
        }

        $titulos = ['revisar' => 'Revisar póliza', 'autorizar' => 'Autorizar póliza', 'rechazar' => 'Rechazar póliza', 'cerrar' => 'Cerrar póliza'];

        return $this->r('Confirma para '.$accion.' la póliza '.$p->folio.'.', borrador: [
            'tipo' => 'accion',
            'accion' => $accion,
            'titulo' => $titulos[$accion],
            'poliza' => $this->fichaPoliza($p),
            'url' => route('movimientos.'.$accion, $p->id),
            'campo' => in_array($accion, ['rechazar', 'cerrar'], true) ? 'motivo' : 'comentario',
            'requerido' => $accion === 'rechazar',
            'minimo' => $accion === 'rechazar' ? 10 : 0,
            'texto' => $this->textoLibre($t),
        ]);
    }

    private function borradorAbono(string $folio, string $t): array
    {
        if (! $this->puede('crear-movimientos')) {
            return $this->r('Tu perfil no puede registrar abonos.');
        }
        $p = $this->buscarPoliza($folio);
        if (! $p) {
            return $this->r("No encontré la póliza {$folio} en ".$this->empresaNombre.'.');
        }
        if (! $p->es_por_pagar) {
            return $this->r('La póliza '.$p->folio.' no es por pagar ni por cobrar, así que no lleva abonos.', items: [$this->itemPoliza($p)]);
        }
        if (in_array($p->estatus, ['CERRADO', 'LIQUIDADO'], true)) {
            return $this->r('La póliza '.$p->folio.' ya está '.Str::lower($this->estatus($p->estatus)).'.', items: [$this->itemPoliza($p)]);
        }
        $mov = MovimientoPoliza::where('id_poliza', $p->id)->orderBy('id')->first();
        if (! $mov) {
            return $this->r('La póliza '.$p->folio.' no tiene movimiento; ábrela desde Movimientos.');
        }
        if (empty($this->u->idsFondeadorasAsignadas($this->empresaId))) {
            return $this->r('No tienes cuentas fondeadoras asignadas en esta empresa, por lo que no puedes registrar abonos. Pídele a un superusuario que te las asigne.');
        }
        $saldo = round($this->saldoPoliza($p), 2);
        if ($saldo <= 0.01) {
            return $this->r('La póliza '.$p->folio.' ya no tiene saldo pendiente.');
        }

        $monto = $this->monto($t);
        $monto = preg_match('/\b(liquid|todo|total|completo)/', $t) || ! $monto ? $saldo : min($monto, $saldo);
        $fondeadora = $mov->id_caja_fondo ? Cuenta::whereKey($mov->id_caja_fondo)->first(['id_cuenta', 'nombre_cuenta']) : null;
        $saldoFondeadora = $p->tipo_poliza === 'EGRESO' && $fondeadora ? round($this->saldoCuenta((int) $fondeadora->id_cuenta), 2) : null;

        return $this->r(
            ($p->tipo_poliza === 'INGRESO' ? 'Registra el cobro' : 'Registra el pago').' a la póliza '.$p->folio.'. Saldo pendiente: '.$this->dinero($saldo).'.',
            borrador: [
                'tipo' => 'abono',
                'titulo' => $p->tipo_poliza === 'INGRESO' ? 'Registrar cobro' : 'Registrar pago',
                'poliza' => $this->fichaPoliza($p),
                'id_poliza' => $p->id,
                'monto' => $monto,
                'saldo' => $saldo,
                'fecha' => Carbon::now('America/Mexico_City')->toDateString(),
                'nota' => $this->textoLibre($t),
                'fondeadora' => $fondeadora ? ['id' => $fondeadora->id_cuenta, 'nombre' => $fondeadora->nombre_cuenta, 'saldo' => $saldoFondeadora] : null,
                'ivas' => $this->ivasParaAbono($mov, $saldo),
                'url' => route('movimientos.abono.store'),
                'pantalla' => route('movimientos.abono', $mov->id),
            ]);
    }

    private function borradorCaptura(string $t, string $original): array
    {
        if (! $this->puede('crear-movimientos')) {
            return $this->r('Tu perfil solo puede consultar; no puede capturar pólizas.');
        }
        if (empty($this->u->idsFondeadorasAsignadas($this->empresaId))) {
            return $this->r('No tienes cuentas fondeadoras asignadas en esta empresa, por lo que no puedes generar pólizas. Pídele a un superusuario que te las asigne.');
        }
        $tipo = match (true) {
            (bool) preg_match('/\bnomina\b/', $t) => 'NOMINA',
            (bool) preg_match('/\btraspaso/', $t) => 'TRASPASO',
            (bool) preg_match('/\b(ingreso|cobro|venta|entrada)/', $t) => 'INGRESO',
            default => 'EGRESO',
        };
        $persona = in_array($tipo, ['INGRESO', 'EGRESO'], true) ? $this->personaMencionada($t) : null;
        $porPagar = (bool) preg_match('/\b(por pagar|por cobrar|a credito|diferid|despues|a plazo)/', $t);
        $vence = $porPagar ? $this->rango($t)[1] ?? null : null;
        $rango = $this->rango($t);

        return $this->r('Revisa los datos y abro la captura con ellos. Ahí eliges la cuenta y adjuntas la factura si es fiscal.', borrador: [
            'tipo' => 'captura',
            'titulo' => 'Capturar póliza',
            'tipo_poliza' => $tipo,
            'monto' => $this->monto($t),
            'fecha' => $rango && ! $porPagar ? $rango[0]->toDateString() : Carbon::now('America/Mexico_City')->toDateString(),
            'persona' => $persona ? ['id' => $persona->id_persona, 'nombre' => Str::squish($persona->nombre_completo)] : null,
            'por_pagar' => $porPagar,
            'vencimiento' => $vence?->toDateString(),
            'nota' => $this->textoLibre($t),
            'url' => route('movimientos.create'),
            'url_nomina' => route('movimientos.nomina.create'),
        ]);
    }

    /** Personas para el buscador del borrador de captura. */
    public function personas(string $q): array
    {
        if (! $this->puede('crear-movimientos')) {
            return [];
        }

        return $this->consultaPersonas($q)->limit(10)->get()
            ->map(fn ($p) => ['id' => $p->id_persona, 'nombre' => Str::squish($p->nombre_completo), 'rfc' => $p->rfc])->all();
    }

    // =====================================================================
    // Gemini (opcional)
    // =====================================================================

    private function conGemini(string $original): ?array
    {
        if (! Gemini::disponible()) {
            return null;
        }
        $hoy = Carbon::now('America/Mexico_City');
        $sistema = 'Eres Ricky, el asistente del sistema contable RIC (pólizas de ingreso, egreso y traspaso; pólizas por pagar o por cobrar con abonos; '
            .'revisión y autorización). Respondes en español de México, breve, amable y sin emojis. '
            .'Tu tarea: si el mensaje del usuario pide algo que sabes hacer, reescríbelo como una frase simple que tus reglas entiendan. '
            .'Acciones y ejemplos de frase: '
            .'reporte → «gastos de Juan Pérez en octubre», «ingresos de esta semana», «movimientos del 01/11/2026 al 15/11/2026», «gastos fiscales de este año»; '
            .'diferidas → «pólizas por pagar vencidas», «pólizas por cobrar»; '
            .'pendientes → «pólizas por revisar», «pólizas por autorizar»; '
            .'saldos → «saldos de mis cuentas», «saldo de bancos»; '
            .'accion → «revisar la póliza 12», «autorizar la póliza 12», «rechazar la póliza 12 porque …», «cerrar la póliza 12»; '
            .'abono → «abonar 5000 a la póliza 12», «liquidar la póliza 12»; '
            .'captura → «capturar un gasto de 1500 a Juan Pérez», «capturar un ingreso», «capturar un traspaso», «capturar la nómina»; '
            .'detalle → «póliza 12»; personas → «busca a Juan Pérez». '
            .'Escribe las fechas como dd/mm/aaaa o con palabras («este mes», «ayer»), conserva nombres, folios y montos que dijo. '
            .'Si es una pregunta general (cómo funciona algo del sistema, qué significa un estatus) contesta tú en «respuesta» en máximo 3 frases. '
            .'Estatus: Capturado → Revisado (administrador) → Autorizado (auditor); las por pagar pasan a Abonado y Liquidado con los abonos. '
            .'Si no tiene que ver con el sistema, dilo amablemente en «respuesta». Nunca inventes cifras. '
            .'Responde solo JSON: {"accion": "reporte|diferidas|pendientes|saldos|accion|abono|captura|detalle|personas|ninguna", "frase": "...", "respuesta": "..."}. '
            .'Hoy es '.$hoy->format('d/m/Y').'.';

        $datos = Gemini::json($sistema, $original);
        if (! $datos) {
            return null;
        }
        $frase = trim((string) ($datos['frase'] ?? ''));
        if (($datos['accion'] ?? 'ninguna') !== 'ninguna' && $frase !== '' && $this->normalizar($frase) !== $this->normalizar($original)) {
            $r = $this->responder($frase, conGemini: false);
            if ($r['entendido']) {
                return $r;
            }
        }
        $respuesta = trim((string) ($datos['respuesta'] ?? ''));

        return $respuesta !== '' ? $this->r($respuesta, sugerencias: $this->sugerenciasBase()) : null;
    }

    private function saludoGemini(array $res): ?string
    {
        if (! Gemini::disponible()) {
            return null;
        }
        $c = $res['conteos'];
        $contexto = 'Usuario: '.($this->u->nombre_completo ?: $this->u->nombre_usuario).' ('.Str::lower($this->u->tipo_usuario).'). Empresa: '.$res['empresa'].'. '
            ."Pólizas por pagar o cobrar vencidas: {$c['vencidas']}; por vencer en 7 días: {$c['por_vencer']}; "
            ."por revisar: {$c['por_revisar']}; por autorizar: {$c['por_autorizar']}; capturadas hoy: {$c['capturadas_hoy']}. "
            .'Lo más urgente: '.collect($res['alertas'])->map(fn ($a) => $a['titulo'].' ('.$a['detalle'].'; '.$a['etiqueta'].', '.$a['monto'].')')->implode('; ').'.';

        $texto = Gemini::generar(
            'Eres Ricky, asistente del sistema contable RIC. Saluda por su nombre de pila y resume en 2 frases lo más importante del día '
            .'con base solo en los datos dados, proponiendo qué atender primero. Español de México, cálido y profesional, sin emojis, sin listas, sin inventar cifras.',
            $contexto
        );

        return $texto ? Str::limit(trim($texto), 420) : null;
    }

    // =====================================================================
    // Consultas base
    // =====================================================================

    private function puede(string $gate): bool
    {
        return Gate::forUser($this->u)->allows($gate);
    }

    /** Pólizas de la empresa activa que el usuario puede ver. */
    private function polizas(): Builder
    {
        return Poliza::query()->where('polizas.id_empresa', $this->empresaId)
            ->when(! $this->puede('ver-todos-movimientos'), fn (Builder $q) => $q->where('polizas.id_usuario_creador', $this->u->id_usuario));
    }

    private function diferidasAbiertas(): Builder
    {
        return $this->polizas()->where('es_por_pagar', true)->whereNotIn('estatus', ['LIQUIDADO', 'CERRADO'])->whereNull('fecha_cierre');
    }

    private function buscarPoliza(string $folio): ?Poliza
    {
        return $this->polizas()->with('persona')
            ->where(fn (Builder $q) => $q->where('folio', $folio)->orWhereRaw('CAST(folio AS UNSIGNED) = ?', [(int) $folio]))
            ->first();
    }

    private function montoPoliza(Poliza $p): float
    {
        return (float) MovimientoPoliza::where('id_poliza', $p->id)->sum('monto');
    }

    private function saldoPoliza(Poliza $p): float
    {
        $total = abs((float) MovimientoPoliza::where('id_poliza', $p->id)->orderBy('id')->value('monto'));

        return max(0, $total - (float) DB::table('abonos_poliza')->where('id_poliza', $p->id)->sum('monto_abonado'));
    }

    /** Mismo cálculo que el sistema: movimientos de pólizas que mueven dinero (no las por pagar). */
    private function saldoCuenta(int $id): float
    {
        $afecta = fn ($q) => $q->where(fn ($s) => $s->where('es_por_pagar', false)->orWhereNull('es_por_pagar'));

        return (float) MovimientoPoliza::where('id_cuenta', $id)->whereHas('poliza', $afecta)->sum('monto')
            + (float) MovimientoPoliza::where('id_caja_fondo', $id)->whereHas('poliza', $afecta)->sum('monto');
    }

    /** IVAs del abono, con el mismo criterio que la pantalla de abono. */
    private function ivasParaAbono(MovimientoPoliza $mov, float $saldo): array
    {
        $ivas = [];
        $cero = abs((float) $mov->monto_iva_cero);
        $dieciseis = abs((float) $mov->monto_iva_dieciseis);
        $tCero = TipoIva::where('porcentaje', 0)->where('activo', true)->first();
        $tDieciseis = TipoIva::where('porcentaje', 16)->where('activo', true)->first();
        if ($cero > 0 && $tCero) {
            $ivas[] = ['id' => $tCero->id, 'porcentaje' => 0, 'disponible' => $cero];
        }
        if ($dieciseis > 0 && $tDieciseis) {
            $ivas[] = ['id' => $tDieciseis->id, 'porcentaje' => 16, 'disponible' => $dieciseis];
        }
        if (! $ivas && $mov->id_tipo_iva && ($iva = TipoIva::find($mov->id_tipo_iva))) {
            $original = abs((float) $mov->monto_iva);
            $ivas[] = ['id' => $iva->id, 'porcentaje' => (float) $iva->porcentaje, 'disponible' => $original > 0 ? $original : abs((float) $mov->monto)];
        }
        if (! $ivas && $tDieciseis) {
            $ivas[] = ['id' => $tDieciseis->id, 'porcentaje' => 16, 'disponible' => abs((float) $mov->monto)];
        }

        return array_map(fn ($i) => [...$i, 'disponible' => round(min($i['disponible'], $saldo), 2)], $ivas);
    }

    private function consultaPersonas(string $q): Builder
    {
        $palabras = preg_split('/\s+/', trim($q), -1, PREG_SPLIT_NO_EMPTY);

        return Persona::query()->where('activo', true)
            ->where(function (Builder $w) use ($palabras, $q) {
                $w->where('rfc', 'LIKE', trim($q).'%')
                    ->orWhere(function (Builder $n) use ($palabras) {
                        foreach ($palabras as $p) {
                            $n->whereRaw("CONCAT_WS(' ', Nombre, Paterno, Materno) LIKE ?", ['%'.$p.'%']);
                        }
                    });
            })
            ->orderBy('Nombre')->orderBy('Paterno');
    }

    /** Persona nombrada en la frase («gastos de Juan Pérez»), si existe. */
    private function personaMencionada(string $t): ?Persona
    {
        // Se prueba con las primeras palabras que quedan («juan perez gasolina» → «juan perez»).
        $palabras = $this->palabrasDeNombre($t);
        for ($n = min(4, count($palabras)); $n >= 1; $n--) {
            for ($i = 0; $i + $n <= count($palabras); $i++) {
                $nombre = implode(' ', array_slice($palabras, $i, $n));
                if ($n === 1 && mb_strlen($nombre) < 4) {
                    continue;
                }
                if ($p = $this->consultaPersonas($nombre)->first()) {
                    return $p;
                }
            }
        }

        return null;
    }

    /** @return string[] */
    private function palabrasDeNombre(string $t, bool $permitirCorto = false): array
    {
        $t = $this->sinFechas($t);
        $t = preg_replace('/\$?\s?\d[\d,]*(\.\d+)?\s*(pesos|mxn|mil)?/', ' ', $t);
        $t = preg_replace('/\b(porque|ya que|por que|motivo|nota|concepto|comentario)\b.*$/', ' ', $t);
        $palabras = array_filter(preg_split('/[^a-z0-9ñ]+/', $t), fn ($p) => $p !== '' && ! in_array($p, self::VOCABULARIO, true));

        return array_values(array_filter($palabras, fn ($p) => $permitirCorto || mb_strlen($p) >= 3));
    }

    /** Nombre que se buscó y no existe (para avisar «no encontré a …»); con $permitirCorto, el texto buscado tal cual. */
    private function restoDeNombre(string $t, bool $permitirCorto = false): ?string
    {
        $palabras = $this->palabrasDeNombre($t, $permitirCorto);
        if (! $palabras || $this->personaMencionada($t)) {
            return $permitirCorto && $palabras ? implode(' ', array_slice($palabras, 0, 4)) : null;
        }

        return implode(' ', array_slice($palabras, 0, 4));
    }

    // =====================================================================
    // Lectura de la frase
    // =====================================================================

    private function normalizar(string $s): string
    {
        $s = Str::lower(Str::ascii($s));
        $s = preg_replace('/(?<=\d),(?=\d{3}\b)/', '', $s);          // 1,500 → 1500
        $s = preg_replace('/(?<!\d)\.|\.(?!\d)/', ' ', $s);         // el punto solo se queda en decimales
        $s = preg_replace('/[¿?¡!,;:"«»()]+/', ' ', $s);

        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /** «póliza 12», «folio 0012», «la 12» después de un verbo de acción. */
    private function folio(string $t): ?string
    {
        if (preg_match('/\b(?:poliza|folio|pol)\s*(?:no\s*|num(?:ero)?\s*|#\s*)?(\d{1,8})\b/', $t, $m)
            || preg_match('/\b(?:revisa|revisar|autoriza|autorizar|rechaza|rechazar|cierra|cerrar|abona|abonar|liquida|liquidar|aprueba)(?:\s+(?:la|el|a la|al))?\s+(\d{1,8})\b/', $t, $m)) {
            return str_pad($m[1], 4, '0', STR_PAD_LEFT);
        }

        return null;
    }

    private function monto(string $t): ?float
    {
        $t = preg_replace('/\b(?:poliza|folio)\s*\d+/', ' ', $t);
        $t = preg_replace('/\b\d{1,2}[\/-]\d{1,2}([\/-]\d{2,4})?\b/', ' ', $t);
        if (preg_match('/\$\s?([\d,]+(?:\.\d{1,2})?)/', $t, $m) || preg_match('/\b([\d,]+(?:\.\d{1,2})?)\s*(?:pesos|mxn|mil)\b/', $t, $m)
            || preg_match('/\b(?:de|por|abona|abonar|abono|monto|pago|cobro)\s+([\d,]+(?:\.\d{1,2})?)\b/', $t, $m)) {
            $v = (float) str_replace(',', '', $m[1]);
            if (preg_match('/'.preg_quote($m[1], '/').'\s*mil\b/', $t)) {
                $v *= 1000;
            }

            return $v > 0 ? round($v, 2) : null;
        }

        return null;
    }

    /** Texto después de «porque», «nota:», «concepto:» (comentario o motivo). */
    private function textoLibre(string $t): string
    {
        return preg_match('/\b(?:porque|ya que|motivo|nota|concepto|comentario)\s*:?\s*(?:de\s+|del\s+|es\s+)?(.+)$/', $t, $m) ? Str::ucfirst(trim($m[1])) : '';
    }

    /** [desde, hasta, «etiqueta»] de la frase, o null si no menciona fechas. */
    private function rango(string $t): ?array
    {
        $hoy = Carbon::today();
        $meses = implode('|', array_keys(self::MESES));

        $d = fn (string $s) => $this->fechaTexto($s);
        if (preg_match('/\b(?:del?|desde(?: el)?|entre(?: el)?)\s+(.+?)\s+(?:al?|hasta(?: el)?|y(?: el)?)\s+(.+)$/', $t, $m) && ($a = $d($m[1])) && ($b = $d($m[2]))) {
            [$a, $b] = $a->lte($b) ? [$a, $b] : [$b, $a];

            return [$a, $b, 'del '.$this->fecha($a).' al '.$this->fecha($b)];
        }
        if (preg_match('/\bultim[oa]s?\s+(\d{1,3})\s+dias\b/', $t, $m)) {
            return [$hoy->copy()->subDays((int) $m[1] - 1), $hoy, 'de los últimos '.$m[1].' días'];
        }

        return match (true) {
            (bool) preg_match('/\bhoy\b/', $t) => [$hoy, $hoy->copy(), 'de hoy'],
            (bool) preg_match('/\bantier|antes de ayer\b/', $t) => [$hoy->copy()->subDays(2), $hoy->copy()->subDays(2), 'de antier'],
            (bool) preg_match('/\bayer\b/', $t) => [$hoy->copy()->subDay(), $hoy->copy()->subDay(), 'de ayer'],
            (bool) preg_match('/\b(semana pasada|la otra semana)\b/', $t) => [$hoy->copy()->subWeek()->startOfWeek(), $hoy->copy()->subWeek()->endOfWeek()->startOfDay(), 'de la semana pasada'],
            (bool) preg_match('/\b(esta semana|la semana)\b/', $t) => [$hoy->copy()->startOfWeek(), $hoy, 'de esta semana'],
            (bool) preg_match('/\bmes pasado\b/', $t) => [$hoy->copy()->subMonthNoOverflow()->startOfMonth(), $hoy->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay(), 'del mes pasado'],
            (bool) preg_match('/\b(este mes|el mes|del mes|mes actual)\b/', $t) => [$hoy->copy()->startOfMonth(), $hoy, 'de este mes'],
            (bool) preg_match('/\b(ano pasado)\b/', $t) => [$hoy->copy()->subYear()->startOfYear(), $hoy->copy()->subYear()->endOfYear()->startOfDay(), 'del año pasado'],
            (bool) preg_match('/\b(este ano|el ano|del ano|en el ano)\b/', $t) => [$hoy->copy()->startOfYear(), $hoy, 'de este año'],
            default => $this->rangoMesODia($t, $meses),
        };
    }

    private function rangoMesODia(string $t, string $meses): ?array
    {
        if (($f = $this->fechaTexto($t, estricta: false)) !== null) {
            return [$f, $f->copy(), 'del '.$this->fecha($f)];
        }
        if (preg_match('/\b('.$meses.')(?:\s+(?:de(?:l)?\s+)?(\d{4}))?\b/', $t, $m)) {
            $anio = isset($m[2]) ? (int) $m[2] : Carbon::today()->year;
            $mes = self::MESES[$m[1]];
            if (! isset($m[2]) && $mes > Carbon::today()->month) {
                $anio--; // «en diciembre» dicho en noviembre se refiere al del año pasado
            }
            $a = Carbon::create($anio, $mes, 1)->startOfDay();
            $b = $a->copy()->endOfMonth()->startOfDay();

            return [$a, $b->gt(Carbon::today()) ? Carbon::today() : $b, 'de '.self::NOMBRE_MES[$mes].' de '.$anio];
        }

        return null;
    }

    /** «15/11», «15/11/2026», «2026-11-15», «15 de noviembre (de 2026)», «mañana». */
    private function fechaTexto(string $s, bool $estricta = true): ?Carbon
    {
        $meses = implode('|', array_keys(self::MESES));
        $hoy = Carbon::today();
        $ancla = $estricta ? '^\s*(?:el\s+)?' : '\b';
        if (preg_match('/'.$ancla.'(\d{4})-(\d{2})-(\d{2})\b/', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3])->startOfDay();
        }
        if (preg_match('/'.$ancla.'(\d{1,2})[\/-](\d{1,2})(?:[\/-](\d{2,4}))?\b/', $s, $m)) {
            $anio = isset($m[3]) ? ((int) $m[3] < 100 ? 2000 + (int) $m[3] : (int) $m[3]) : $hoy->year;

            return checkdate((int) $m[2], (int) $m[1], $anio) ? Carbon::create($anio, (int) $m[2], (int) $m[1])->startOfDay() : null;
        }
        if (preg_match('/'.$ancla.'(\d{1,2})\s+de\s+('.$meses.')(?:\s+(?:de(?:l)?\s+)?(\d{4}))?/', $s, $m)) {
            $anio = isset($m[3]) ? (int) $m[3] : $hoy->year;

            return checkdate(self::MESES[$m[2]], (int) $m[1], $anio) ? Carbon::create($anio, self::MESES[$m[2]], (int) $m[1])->startOfDay() : null;
        }
        if (preg_match('/'.$ancla.'(hoy)\b/', $s)) {
            return $hoy;
        }
        if (preg_match('/'.$ancla.'(manana)\b/', $s)) {
            return $hoy->copy()->addDay();
        }
        if (preg_match('/'.$ancla.'en\s+(\d{1,3})\s+dias\b/', $s, $m)) {
            return $hoy->copy()->addDays((int) $m[1]);
        }

        return null;
    }

    private function sinFechas(string $t): string
    {
        $meses = implode('|', array_keys(self::MESES));

        return preg_replace([
            '/\b\d{4}-\d{2}-\d{2}\b/', '/\b\d{1,2}[\/-]\d{1,2}([\/-]\d{2,4})?\b/', '/\b\d{1,2}\s+de\s+('.$meses.')(\s+(del?\s+)?\d{4})?\b/',
            '/\b('.$meses.')(\s+(del?\s+)?\d{4})?\b/', '/\bultim[oa]s?\s+\d{1,3}\s+dias\b/', '/\ben\s+\d{1,3}\s+dias\b/',
            '/\b(antier|antes de ayer|manana)\b/',
        ], ' ', $t);
    }

    // =====================================================================
    // Formato
    // =====================================================================

    private function itemPoliza(Poliza $p, ?float $saldo = null, ?string $etiqueta = null, ?string $color = null, int $peso = 0): array
    {
        $monto = $saldo ?? abs($this->montoPoliza($p));
        $mov = MovimientoPoliza::where('id_poliza', $p->id)->orderBy('id')->value('id');
        $tipo = ['INGRESO' => 'Ingreso', 'EGRESO' => 'Egreso', 'TRASPASO' => 'Traspaso'][$p->tipo_poliza] ?? $p->tipo_poliza;

        return [
            'titulo' => 'Póliza '.$p->folio.($p->persona ? ' · '.Str::squish($p->persona->nombre_completo) : ''),
            'detalle' => $tipo.($p->es_por_pagar ? ($p->tipo_poliza === 'INGRESO' ? ' por cobrar' : ' por pagar') : '')
                .' · '.($p->es_por_pagar && $p->fecha_vencimiento ? 'vence '.$this->cuando(Carbon::parse($p->fecha_vencimiento)) : $this->fecha($p->fecha_poliza))
                .' · '.$this->estatus($p->estatus),
            'monto' => $this->dinero($monto).($saldo !== null && $p->es_por_pagar ? ' pendiente' : ''),
            'url' => $mov ? route('movimientos.show', $mov) : null,
            'icono' => $p->tipo_poliza === 'INGRESO' ? 'ingreso' : ($p->tipo_poliza === 'EGRESO' ? 'egreso' : 'traspaso'),
            'color' => $color ?? ($p->tipo_poliza === 'INGRESO' ? '#059669' : ($p->tipo_poliza === 'EGRESO' ? '#dc2626' : '#2563eb')),
            'etiqueta' => $etiqueta,
            'peso' => $peso,
        ];
    }

    private function fichaPoliza(Poliza $p): array
    {
        return [
            'folio' => $p->folio,
            'tipo' => $p->tipo_poliza,
            'persona' => $p->persona ? Str::squish($p->persona->nombre_completo) : null,
            'monto' => $this->dinero(abs($this->montoPoliza($p))),
            'fecha' => $this->fecha($p->fecha_poliza),
            'estatus' => $this->estatus($p->estatus),
            'nota' => Str::limit((string) $p->nota, 90),
        ];
    }

    private function accionesPara(Poliza $p): array
    {
        return array_values(array_filter([
            $this->puede('revisar-polizas') && in_array($p->estatus, ['CAPTURADO', 'PENDIENTE'], true) && ! $p->fecha_cierre ? 'Revisar la póliza '.$p->folio : null,
            $this->puede('autorizar-polizas') && $p->estatus === 'REVISADO' && ! $p->fecha_cierre ? 'Autorizar la póliza '.$p->folio : null,
            $this->puede('crear-movimientos') && $p->es_por_pagar && ! in_array($p->estatus, ['LIQUIDADO', 'CERRADO'], true) ? 'Abonar a la póliza '.$p->folio : null,
            $this->puede('editar-movimientos') && in_array($p->estatus, ['REVISADO', 'AUTORIZADO'], true) ? 'Rechazar la póliza '.$p->folio : null,
        ]));
    }

    private function estatus(?string $e): string
    {
        return self::ESTATUS[$e] ?? Str::title(Str::lower((string) $e));
    }

    private function dinero(float $v): string
    {
        return ($v < 0 ? '-' : '').'$'.number_format(abs($v), 2);
    }

    private function fecha($f): string
    {
        $c = Carbon::parse($f);

        return $c->day.' de '.self::NOMBRE_MES[$c->month].($c->year !== Carbon::today()->year ? ' de '.$c->year : '');
    }

    private function cuando(Carbon $f): string
    {
        $dias = (int) Carbon::today()->diffInDays($f->copy()->startOfDay(), false);

        return match (true) {
            $dias === 0 => 'hoy',
            $dias === 1 => 'mañana',
            $dias === -1 => 'ayer',
            $dias < 0 => 'hace '.abs($dias).' días',
            $dias <= 7 => 'en '.$dias.' días',
            default => 'el '.$this->fecha($f),
        };
    }

    private function lista(array $partes): string
    {
        $partes = array_values($partes);
        if (count($partes) <= 1) {
            return $partes[0] ?? '';
        }
        $ultimo = array_pop($partes);

        return implode(', ', $partes).' y '.$ultimo;
    }

    private function r(string $texto, array $items = [], ?array $borrador = null, array $sugerencias = [], array $alertas = [], ?array $enlace = null, bool $entendido = true): array
    {
        return [
            'texto' => $texto,
            'items' => array_map(fn ($i) => array_diff_key($i, ['peso' => 1]), $items),
            'borrador' => $borrador,
            'sugerencias' => array_values(array_unique(array_filter($sugerencias))),
            'alertas' => array_map(fn ($i) => array_diff_key($i, ['peso' => 1]), $alertas),
            'enlace' => $enlace,
            'entendido' => $entendido,
        ];
    }
}
