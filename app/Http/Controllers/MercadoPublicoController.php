<?php

namespace App\Http\Controllers;

use App\Exports\MercadoPublico\AnalisisExport;
use App\Exports\MercadoPublico\ResultadosExport;
use App\Models\MercadoPublico\Alerta;
use App\Models\MercadoPublico\Licitacion;
use App\Models\MercadoPublico\LicitacionItem;
use App\Models\MercadoPublico\SolicitudHistorica;
use App\Services\MercadoPublico\BusquedaNatural;
use App\Services\MercadoPublico\MercadoPublicoService;
use App\Support\Audit;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Módulo Mercado Público (licitaciones de ChileCompra). Mismo flujo que ChileCompraController de DidaxiaHub.
 * Los datos de licitaciones son públicos; las alertas y solicitudes históricas son de cada persona.
 * En la bóveda no hay layouts por rol: todas las vistas usan layouts.app.
 */
class MercadoPublicoController extends Controller
{
    public const REGIONES = [
        'Arica y Parinacota', 'Tarapacá', 'Antofagasta', 'Atacama', 'Coquimbo', 'Valparaíso', 'Metropolitana de Santiago',
        "Libertador Bernardo O'Higgins", 'Maule', 'Ñuble', 'Biobío', 'La Araucanía', 'Los Ríos', 'Los Lagos', 'Aysén',
        'Magallanes y de la Antártica Chilena',
    ];

    /**
     * Regiones para los filtros: las que realmente trae la API (en la base), o la lista fija si aún no hay datos.
     * El filtro compara texto exacto, así que conviene ofrecer los mismos valores que se guardaron.
     */
    private function regiones(): array
    {
        $enBase = Licitacion::whereNotNull('region')->distinct()->orderBy('region')->pluck('region')->all();

        return $enBase ?: self::REGIONES;
    }

    public function buscar(Request $request, MercadoPublicoService $servicio)
    {
        $q = trim((string) $request->query('q', ''));
        $region = $request->query('region');
        $categoria = $request->query('categoria');
        $resultados = collect();
        $estadisticas = null;
        $regiones = collect();

        if ($q !== '') {
            $resultados = $servicio->buscar($q, $region, 5, $categoria)->paginate(20)->withQueryString();
            $estadisticas = $servicio->estadisticasPrecio($q);
            $regiones = $servicio->regionesQueMasCompran($q);
        }

        $categorias = $servicio->categoriasDisponibles();
        $alertas = Alerta::where('user_id', Auth::id())->latest()->get();

        // Historial de ventas por RUT: en la bóveda, el RUT de la empresa (php artisan empresa:configurar)
        $rutEmpresa = config('empresa.rut');
        $ventas = $q === '' ? $servicio->historialVentasPorRut($rutEmpresa) : null;
        $oportunidades = $ventas ? $servicio->oportunidadesPorRut($rutEmpresa) : collect();

        return view('mercado.buscar', compact('q', 'region', 'categoria', 'categorias', 'resultados', 'estadisticas', 'regiones', 'alertas', 'ventas', 'oportunidades') + [
            'regionesChile' => $this->regiones(),
        ]);
    }

    public function compras(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $region = $request->query('region');
        $items = collect();

        if ($q !== '') {
            $itemsQuery = LicitacionItem::whereNotNull('monto_unitario')
                ->where(function ($qq) use ($q) {
                    $qq->where('nombre_producto', 'like', "%{$q}%")
                        ->orWhere('descripcion', 'like', "%{$q}%")
                        ->orWhere('categoria', 'like', "%{$q}%");
                })
                ->with('licitacion');

            if ($region) {
                $itemsQuery->whereHas('licitacion', fn ($l) => $l->where('region', $region));
            }

            $items = $itemsQuery->orderByDesc('monto_unitario')->paginate(30)->withQueryString();
        }

        return view('mercado.compras', compact('q', 'region', 'items'));
    }

    public function guardarBusqueda(Request $request)
    {
        $request->validate([
            'nombre' => 'required|string|max:255',
            'palabras_clave' => 'required|string|max:255',
            'region_filtro' => 'nullable|string|max:255',
            'frecuencia' => 'required|in:diaria,semanal,mensual',
        ]);

        Alerta::create([
            'user_id' => Auth::id(),
            'nombre' => $request->nombre,
            'palabras_clave' => $request->palabras_clave,
            'region_filtro' => $request->region_filtro ?: null,
            'frecuencia' => $request->frecuencia,
            'activo' => true,
        ]);
        Audit::log('mercado.alerta_creada', $request->user(), ['busqueda' => 'simple']);

        return redirect()->route('mercado.buscar', array_filter(['q' => $request->palabras_clave, 'region' => $request->region_filtro]))
            ->with('ok', 'Alerta guardada correctamente. Te avisaremos por correo cuando encontremos nuevos resultados.');
    }

    public function misAlertas()
    {
        $alertas = Alerta::where('user_id', Auth::id())->latest()->get();

        return view('mercado.alertas', compact('alertas'));
    }

    public function toggleAlerta(Alerta $alerta)
    {
        $this->propia($alerta);
        $alerta->update(['activo' => ! $alerta->activo]);

        return redirect()->route('mercado.alertas')->with('ok', $alerta->activo ? 'Alerta activada.' : 'Alerta pausada.');
    }

    public function eliminarAlerta(Request $request, Alerta $alerta)
    {
        $this->propia($alerta);
        $alerta->delete();
        Audit::log('mercado.alerta_eliminada', $request->user());

        return redirect()->route('mercado.alertas')->with('ok', 'Alerta eliminada.');
    }

    public function editarAlerta(Alerta $alerta)
    {
        $this->propia($alerta);

        return view('mercado.editar-alerta', ['alerta' => $alerta, 'regionesChile' => $this->regiones()]);
    }

    public function actualizarAlerta(Request $request, Alerta $alerta)
    {
        $this->propia($alerta);
        $request->validate([
            'nombre' => 'required|string|max:255',
            'palabras_clave' => 'required|string|max:255',
            'region_filtro' => 'nullable|string|max:255',
            'frecuencia' => 'required|in:diaria,semanal,mensual',
        ]);
        $alerta->update([
            'nombre' => $request->nombre,
            'palabras_clave' => $request->palabras_clave,
            'region_filtro' => $request->region_filtro ?: null,
            'frecuencia' => $request->frecuencia,
        ]);

        return redirect()->route('mercado.alertas')->with('ok', 'Alerta actualizada correctamente.');
    }

    public function exportar(Request $request, MercadoPublicoService $servicio)
    {
        $q = trim((string) $request->query('q', ''));
        $region = $request->query('region');

        if ($q === '') {
            return redirect()->route('mercado.buscar')->with('error', 'Ingresa una búsqueda antes de exportar.');
        }

        $resultados = $servicio->buscar($q, $region, 5)->get();
        Audit::log('mercado.exportado', $request->user(), ['formato' => 'xlsx', 'busqueda' => 'simple']);

        return Excel::download(new ResultadosExport($resultados), 'licitaciones-'.Str::slug($q).'-'.now()->format('Ymd').'.xlsx');
    }

    public function verLicitacion(Licitacion $licitacion)
    {
        $licitacion->load('items');

        return view('mercado.licitacion', compact('licitacion'));
    }

    public function exportarPdf(Request $request, MercadoPublicoService $servicio)
    {
        $q = trim((string) $request->query('q', ''));
        $region = $request->query('region');

        if ($q === '') {
            return redirect()->route('mercado.buscar')->with('error', 'Ingresa una búsqueda antes de exportar.');
        }

        $resultados = $servicio->buscar($q, $region, 5)->get();
        $estadisticas = $servicio->estadisticasPrecio($q);
        Audit::log('mercado.exportado', $request->user(), ['formato' => 'pdf', 'busqueda' => 'simple']);

        return Pdf::loadView('mercado.pdf.resultados', compact('q', 'region', 'resultados', 'estadisticas'))
            ->setPaper('a4', 'portrait')
            ->download('licitaciones-'.Str::slug($q).'-'.now()->format('Ymd').'.pdf');
    }

    public function exportarAvanzada(Request $request, MercadoPublicoService $servicio)
    {
        $filtros = array_filter($this->filtros($request), fn ($v) => $v !== null && $v !== '');

        if (empty($filtros)) {
            return redirect()->route('mercado.avanzada')->with('error', 'Realiza una búsqueda antes de exportar.');
        }

        $resultado = $servicio->busquedaAvanzada($filtros);
        Audit::log('mercado.exportado', $request->user(), ['formato' => 'xlsx', 'busqueda' => 'avanzada']);

        return Excel::download(new AnalisisExport($resultado, $filtros), 'licitaciones-analisis-'.now()->format('Ymd-His').'.xlsx');
    }

    public function exportarAvanzadaPdf(Request $request, MercadoPublicoService $servicio)
    {
        $filtros = array_filter($this->filtros($request), fn ($v) => $v !== null && $v !== '');

        if (empty($filtros)) {
            return redirect()->route('mercado.avanzada')->with('error', 'Realiza una búsqueda antes de exportar.');
        }

        $resultado = $servicio->busquedaAvanzada($filtros);
        Audit::log('mercado.exportado', $request->user(), ['formato' => 'pdf', 'busqueda' => 'avanzada']);

        return Pdf::loadView('mercado.pdf.avanzada', compact('resultado', 'filtros'))
            ->setPaper('a4', 'landscape')
            ->download('licitaciones-analisis-'.now()->format('Ymd-His').'.pdf');
    }

    public function guardarBusquedaAvanzada(Request $request)
    {
        $request->validate([
            'nombre' => 'required|string|max:255',
            'frecuencia' => 'required|in:diaria,semanal,mensual',
        ]);

        $filtros = array_filter($this->filtros($request), fn ($v) => $v !== null && $v !== '');

        Alerta::create([
            'user_id' => Auth::id(),
            'nombre' => $request->nombre,
            'palabras_clave' => $filtros['producto'] ?? ($filtros['comprador'] ?? 'Búsqueda avanzada'),
            'region_filtro' => $filtros['region'] ?? null,
            'filtros_avanzados' => $filtros,
            'frecuencia' => $request->frecuencia,
            'activo' => true,
        ]);
        Audit::log('mercado.alerta_creada', $request->user(), ['busqueda' => 'avanzada']);

        return redirect()->route('mercado.avanzada', $filtros)
            ->with('ok', 'Alerta avanzada guardada correctamente. Te avisaremos por correo cuando encontremos nuevos resultados.');
    }

    public function avanzada(Request $request, MercadoPublicoService $servicio)
    {
        $filtros = $this->filtros($request);

        $hayFiltros = collect($filtros)->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty();
        $resultado = $hayFiltros ? $servicio->busquedaAvanzada($filtros) : null;

        $categorias = $servicio->categoriasDisponibles();
        $tabInicial = in_array($request->query('tab'), ['basicas', 'territoriales', 'compradores', 'competitivas'], true) ? $request->query('tab') : 'basicas';

        // Solo la propia solicitud (en el original se podía consultar la de otra persona cambiando el número)
        $solicitudPendiente = null;
        if ($request->query('solicitud_pendiente')) {
            $solicitudPendiente = SolicitudHistorica::where('user_id', Auth::id())->find($request->query('solicitud_pendiente'));
        }

        return view('mercado.avanzada', compact('filtros', 'resultado', 'categorias', 'tabInicial', 'solicitudPendiente') + [
            'regionesChile' => $this->regiones(),
            'tiposComprador' => MercadoPublicoService::TIPOS_COMPRADOR,
            'estados' => Licitacion::ESTADOS,
        ]);
    }

    public function buscarNatural(Request $request, MercadoPublicoService $servicio)
    {
        $request->validate([
            'texto' => 'required|string|max:255',
            'modo' => 'nullable|in:actuales,historicas',
            'rango_preset' => 'nullable|in:3,6,12,24,custom',
            'fecha_desde_natural' => 'nullable|date|required_if:rango_preset,custom',
            'fecha_hasta_natural' => 'nullable|date|required_if:rango_preset,custom|after_or_equal:fecha_desde_natural',
        ]);
        $interpretado = BusquedaNatural::interpretar($request->texto);
        $modo = $request->input('modo', 'actuales');

        if ($modo !== 'historicas') {
            return redirect()->route('mercado.avanzada', [
                'producto' => $interpretado['producto'],
                'tab' => $interpretado['intent'],
            ]);
        }

        $hoy = $servicio->hoy();
        $rangoPreset = $request->input('rango_preset', '12');
        if ($rangoPreset === 'custom') {
            $fechaDesde = $request->input('fecha_desde_natural');
            $fechaHasta = $request->input('fecha_hasta_natural');
        } else {
            $fechaHasta = $hoy->format('Y-m-d');
            $fechaDesde = $hoy->copy()->subMonths((int) $rangoPreset)->format('Y-m-d');
        }

        if (! $fechaDesde || ! $fechaHasta) {
            return redirect()->route('mercado.buscar')->with('error', 'Selecciona un rango de fechas válido para la búsqueda histórica.');
        }

        $diasFaltantes = $servicio->diasFaltantes(Carbon::parse($fechaDesde), Carbon::parse($fechaHasta));
        $filtrosBase = ['producto' => $interpretado['producto']];

        if (empty($diasFaltantes)) {
            return redirect()->route('mercado.avanzada', array_merge($filtrosBase, [
                'tab' => $interpretado['intent'],
                'fecha_publicacion_desde' => $fechaDesde,
                'fecha_publicacion_hasta' => $fechaHasta,
            ]));
        }

        $diasTotales = (int) Carbon::parse($fechaDesde)->diffInDays(Carbon::parse($fechaHasta)) + 1;
        $solicitud = SolicitudHistorica::create([
            'user_id' => Auth::id(),
            'fecha_desde' => $fechaDesde,
            'fecha_hasta' => $fechaHasta,
            'filtros' => $filtrosBase,
            'estado' => 'pendiente',
            'dias_totales' => $diasTotales,
            'dias_completados' => $diasTotales - count($diasFaltantes),
        ]);
        Audit::log('mercado.historico_solicitado', $request->user(), ['dias' => count($diasFaltantes)]);

        return redirect()->route('mercado.avanzada', array_merge($filtrosBase, [
            'tab' => $interpretado['intent'],
            'fecha_publicacion_desde' => $fechaDesde,
            'fecha_publicacion_hasta' => $fechaHasta,
            'solicitud_pendiente' => $solicitud->id,
        ]));
    }

    /** Los 21 filtros de la búsqueda avanzada, validados (fechas y montos mal escritos no llegan a la consulta). */
    private function filtros(Request $request): array
    {
        $request->validate([
            'producto' => 'nullable|string|max:255',
            'comprador' => 'nullable|string|max:255',
            'tipo_comprador' => 'nullable|string|max:50',
            'region' => 'nullable|string|max:255',
            'comuna' => 'nullable|string|max:255',
            'categoria' => 'nullable|string|max:400',
            'estado' => 'nullable|integer',
            'tipo_compra' => 'nullable|string|max:20',
            'codigo' => 'nullable|string|max:100',
            'proveedor_nombre' => 'nullable|string|max:255',
            'proveedor_rut' => 'nullable|string|max:20',
            'fecha_publicacion_desde' => 'nullable|date_format:Y-m-d',
            'fecha_publicacion_hasta' => 'nullable|date_format:Y-m-d',
            'fecha_cierre_desde' => 'nullable|date_format:Y-m-d',
            'fecha_cierre_hasta' => 'nullable|date_format:Y-m-d',
            'fecha_adjudicacion_desde' => 'nullable|date_format:Y-m-d',
            'fecha_adjudicacion_hasta' => 'nullable|date_format:Y-m-d',
            'precio_min' => 'nullable|numeric|min:0',
            'precio_max' => 'nullable|numeric|min:0',
            'monto_min' => 'nullable|numeric|min:0',
            'monto_max' => 'nullable|numeric|min:0',
        ]);

        return $request->only(MercadoPublicoService::FILTROS_AVANZADOS);
    }

    private function propia(Alerta $alerta): void
    {
        if ($alerta->user_id !== Auth::id()) {
            abort(403);
        }
    }
}
