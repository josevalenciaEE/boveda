<?php

namespace App\Services\MercadoPublico;

use App\Models\MercadoPublico\CoberturaDiaria;
use App\Models\MercadoPublico\CuotaUso;
use App\Models\MercadoPublico\Licitacion;
use App\Models\MercadoPublico\LicitacionItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Integración con la API de Mercado Público (ChileCompra) y análisis de mercado.
 * Lógica de negocio traída tal cual desde DidaxiaHub (ChileCompraService). Adaptaciones para la bóveda:
 *  - el ticket y los límites vienen de config/mercado_publico.php (env() directo falla con config:cache);
 *  - la base de datos guarda UTC: las fechas de la API (hora de Chile) se convierten al guardar y al filtrar,
 *    y "hoy" (cuota, sincronización) es el día calendario de Chile.
 */
class MercadoPublicoService
{
    public const LIMITE_DIARIO_API = 10000; // valor por defecto; el efectivo es config('mercado_publico.limite_diario')

    private function ticket(): ?string
    {
        return config('mercado_publico.ticket') ?: null;
    }

    private function baseUrl(): string
    {
        return config('mercado_publico.base_url');
    }

    private function zona(): string
    {
        return config('mercado_publico.zona_horaria');
    }

    /** Día calendario actual en Chile. */
    public function hoy(): Carbon
    {
        return now($this->zona())->startOfDay();
    }

    public function limiteDiario(): int
    {
        return (int) config('mercado_publico.limite_diario', self::LIMITE_DIARIO_API);
    }

    public function tieneTicket(): bool
    {
        return $this->ticket() !== null;
    }

    public static function normalizarRut(?string $rut): ?string
    {
        if (! $rut) {
            return null;
        }
        $limpio = strtoupper(preg_replace('/[^0-9kK]/', '', $rut));

        return $limpio ?: null;
    }

    public const TIPOS_COMPRADOR = ['Municipalidad', 'Salud', 'Educación', 'Fuerzas Armadas y de Orden', 'Ministerio', 'Gobierno Regional', 'Servicio Público', 'Poder Judicial', 'Otros'];

    public static function clasificarTipoComprador(?string $organismoNombre): string
    {
        if (! $organismoNombre) {
            return 'Otros';
        }
        // Las reglas están sin tildes: se quitan también del nombre ("EDUCACIÓN" debe calzar con "EDUCACION")
        $n = BusquedaNatural::quitarTildes(mb_strtoupper($organismoNombre, 'UTF-8'));

        $reglas = [
            'Municipalidad' => ['MUNICIPALIDAD'],
            'Salud' => ['HOSPITAL', 'SERVICIO DE SALUD', 'CESFAM', 'CONSULTORIO', 'CENTRO DE SALUD', 'CRS ', 'SAPU'],
            'Educación' => ['UNIVERSIDAD', 'LICEO', 'ESCUELA', 'COLEGIO', 'ESTABLECIMIENTO EDUCACIONAL', 'INSTITUTO PROFESIONAL', 'CENTRO DE FORMACION TECNICA', 'DAEM', 'DEPARTAMENTO DE EDUCACION', 'SERVICIO LOCAL DE EDUCACION'],
            'Fuerzas Armadas y de Orden' => ['EJERCITO', 'ARMADA', 'FUERZA AEREA', 'DEFENSA NACIONAL', 'CARABINEROS', 'POLICIA DE INVESTIGACIONES', ' PDI'],
            'Ministerio' => ['MINISTERIO'],
            'Gobierno Regional' => ['GOBIERNO REGIONAL', 'INTENDENCIA', 'GOBERNACION', 'DELEGACION PRESIDENCIAL'],
            'Servicio Público' => ['SERVICIO NACIONAL', 'SUBSECRETARIA', 'DIRECCION GENERAL', 'INSTITUTO NACIONAL', 'SUPERINTENDENCIA', 'DIRECCION DE'],
            'Poder Judicial' => ['CORTE DE APELACIONES', 'CORTE SUPREMA', 'PODER JUDICIAL', 'FISCALIA'],
        ];

        foreach ($reglas as $tipo => $palabras) {
            foreach ($palabras as $palabra) {
                if (str_contains($n, $palabra)) {
                    return $tipo;
                }
            }
        }

        return 'Otros';
    }

    // ------------------------------------------------------------------
    // Cuota diaria de la API
    // ------------------------------------------------------------------

    private function registrarConsultaApi(int $cantidad = 1): void
    {
        $fila = CuotaUso::firstOrCreate(['fecha' => $this->hoy()->format('Y-m-d')], ['consultas_usadas' => 0]);
        $fila->increment('consultas_usadas', $cantidad);
    }

    public function cuotaUsadaHoy(): int
    {
        return (int) (CuotaUso::whereDate('fecha', $this->hoy()->format('Y-m-d'))->value('consultas_usadas') ?? 0);
    }

    public function cuotaDisponibleHoy(): int
    {
        return max(0, $this->limiteDiario() - $this->cuotaUsadaHoy());
    }

    // ------------------------------------------------------------------
    // Cobertura diaria (qué días ya tenemos sincronizados)
    // ------------------------------------------------------------------

    public function estaCubierto(\DateTimeInterface $fecha): bool
    {
        return CoberturaDiaria::whereDate('fecha', $fecha->format('Y-m-d'))->exists();
    }

    /** Fechas (Y-m-d) del rango que todavía NO están sincronizadas. */
    public function diasFaltantes(\DateTimeInterface $desde, \DateTimeInterface $hasta): array
    {
        $cubiertos = CoberturaDiaria::whereBetween('fecha', [
            Carbon::parse($desde)->format('Y-m-d'),
            Carbon::parse($hasta)->format('Y-m-d'),
        ])->pluck('fecha')->map(fn ($f) => $f->format('Y-m-d'))->all();

        $faltantes = [];
        $cursor = Carbon::parse($desde->format('Y-m-d'));
        $fin = Carbon::parse($hasta->format('Y-m-d'));
        while ($cursor->lte($fin)) {
            $clave = $cursor->format('Y-m-d');
            if (! in_array($clave, $cubiertos, true)) {
                $faltantes[] = $clave;
            }
            $cursor->addDay();
        }

        return $faltantes;
    }

    private function marcarCobertura(\DateTimeInterface $fecha, int $cantidad): void
    {
        CoberturaDiaria::updateOrCreate(
            ['fecha' => $fecha->format('Y-m-d')],
            ['cantidad_licitaciones' => $cantidad, 'sincronizado_at' => now()]
        );
    }

    // ------------------------------------------------------------------
    // Sincronización (dos etapas: resumen del día → detalle de cada licitación)
    // ------------------------------------------------------------------

    /** @return array{0: bool, 1: string, 2: int} [ok, mensaje, procesadas] */
    public function sincronizarFecha(\DateTimeInterface $fecha): array
    {
        $ticket = $this->ticket();
        if (! $ticket) {
            return [false, 'No hay ticket de ChileCompra configurado (CHILECOMPRA_TICKET en .env).', 0];
        }

        $fechaStr = $fecha->format('dmY');

        try {
            $response = Http::timeout(60)->get($this->baseUrl().'licitaciones.json', [
                'fecha' => $fechaStr,
                'estado' => 'todos',
                'ticket' => $ticket,
            ]);
            $this->registrarConsultaApi();
        } catch (\Exception $e) {
            Log::error('ChileCompra sync: error de conexión (listado) - '.$this->sinTicket($e->getMessage()));

            return [false, 'Error de conexión con la API de ChileCompra: '.$this->sinTicket($e->getMessage()), 0];
        }

        if (! $response->successful()) {
            Log::error('ChileCompra sync: respuesta no exitosa (listado) - HTTP '.$response->status());

            return [false, 'La API de ChileCompra respondió con error HTTP '.$response->status(), 0];
        }

        $data = $response->json();
        $listado = $data['Listado'] ?? [];

        if (! is_array($listado)) {
            return [false, 'Respuesta de la API con formato inesperado.', 0];
        }

        $procesadas = 0;
        foreach ($listado as $resumen) {
            $codigoExterno = $resumen['CodigoExterno'] ?? null;
            if (! $codigoExterno) {
                continue;
            }

            try {
                // El resumen no trae región, ítems, montos ni descripción: siempre se pide el detalle
                $detalle = $this->obtenerDetalle($codigoExterno, $ticket);
                if ($detalle) {
                    $this->guardarLicitacion($detalle, $fecha);
                } else {
                    $this->guardarLicitacion($resumen, $fecha);
                }
                $procesadas++;
            } catch (\Exception $e) {
                Log::error('ChileCompra sync: error guardando licitación '.$codigoExterno.' - '.$e->getMessage());
            }
        }

        $this->marcarCobertura($fecha, $procesadas);

        return [true, "Sincronización completada para {$fecha->format('d/m/Y')}.", $procesadas];
    }

    private function obtenerDetalle(string $codigoExterno, string $ticket, bool $esReintento = false): ?array
    {
        // Pausa breve para no disparar el límite de ráfaga de la API (distinto del límite diario)
        usleep(max(0, (int) config('mercado_publico.pausa_ms', 150)) * 1000);

        try {
            $response = Http::timeout(30)->get($this->baseUrl().'licitaciones.json', [
                'codigo' => $codigoExterno,
                'ticket' => $ticket,
            ]);
            $this->registrarConsultaApi();
        } catch (\Exception $e) {
            Log::warning("ChileCompra sync: error de conexión (detalle {$codigoExterno}) - ".$this->sinTicket($e->getMessage()));

            return null;
        }

        if ($response->status() === 429 && ! $esReintento) {
            // Límite de ráfaga: esperamos más y reintentamos una sola vez
            usleep(max(0, (int) config('mercado_publico.reintento_429_ms', 1500)) * 1000);

            return $this->obtenerDetalle($codigoExterno, $ticket, true);
        }

        if (! $response->successful()) {
            Log::warning("ChileCompra sync: detalle {$codigoExterno} respondió HTTP ".$response->status());

            return null;
        }

        $data = $response->json();

        return $data['Listado'][0] ?? null;
    }

    private function guardarLicitacion(array $lic, \DateTimeInterface $fechaSync): void
    {
        $codigoExterno = $lic['CodigoExterno'] ?? null;
        if (! $codigoExterno) {
            return;
        }

        $comprador = $lic['Comprador'] ?? [];
        $fechas = $lic['Fechas'] ?? [];
        $organismoNombre = $comprador['NombreOrganismo'] ?? null;

        $licitacion = Licitacion::updateOrCreate(
            ['codigo_externo' => $codigoExterno],
            [
                'nombre' => $lic['Nombre'] ?? null,
                'descripcion' => $lic['Descripcion'] ?? null,
                'codigo_estado' => $lic['CodigoEstado'] ?? null,
                'estado' => $lic['Estado'] ?? null,
                'tipo' => $lic['Tipo'] ?? null,
                'organismo_codigo' => $comprador['CodigoOrganismo'] ?? null,
                'organismo_nombre' => $organismoNombre,
                'tipo_comprador' => self::clasificarTipoComprador($organismoNombre),
                // RegionUnidad viene con un espacio al final
                'region' => isset($comprador['RegionUnidad']) ? trim($comprador['RegionUnidad']) : null,
                'comuna' => isset($comprador['ComunaUnidad']) ? trim($comprador['ComunaUnidad']) : null,
                'moneda' => $lic['Moneda'] ?? null,
                'monto_estimado' => $lic['MontoEstimado'] ?? null,
                'fecha_publicacion' => $this->parsearFecha($fechas['FechaPublicacion'] ?? null),
                'fecha_cierre' => $this->parsearFecha($fechas['FechaCierre'] ?? $lic['FechaCierre'] ?? null),
                'fecha_adjudicacion' => $this->parsearFecha($fechas['FechaAdjudicacion'] ?? null),
                'fecha_sincronizada' => $fechaSync->format('Y-m-d'),
            ]
        );

        $itemsRaw = $lic['Items']['Listado'] ?? [];
        if (is_array($itemsRaw) && ! empty($itemsRaw)) {
            $licitacion->items()->delete();
            foreach ($itemsRaw as $item) {
                $adjudicacion = $item['Adjudicacion'] ?? [];
                $rutProveedor = $adjudicacion['RutProveedor'] ?? null;
                LicitacionItem::create([
                    'licitacion_id' => $licitacion->id,
                    'correlativo' => $item['Correlativo'] ?? null,
                    'codigo_producto' => $item['CodigoProducto'] ?? null,
                    'codigo_categoria' => $item['CodigoCategoria'] ?? null,
                    'categoria' => $item['Categoria'] ?? null,
                    'nombre_producto' => $item['NombreProducto'] ?? null,
                    'descripcion' => $item['Descripcion'] ?? null,
                    'unidad_medida' => $item['UnidadMedida'] ?? null,
                    'cantidad' => $item['Cantidad'] ?? null,
                    'proveedor_rut' => $rutProveedor,
                    'proveedor_rut_normalizado' => self::normalizarRut($rutProveedor),
                    'proveedor_nombre' => $adjudicacion['NombreProveedor'] ?? null,
                    // La cantidad adjudicada viene en Adjudicacion.Cantidad (no existe "CantidadAdjudicada")
                    'cantidad_adjudicada' => $adjudicacion['Cantidad'] ?? null,
                    'monto_unitario' => $adjudicacion['MontoUnitario'] ?? null,
                ]);
            }
        }
    }

    /** Fecha de la API (hora de Chile, sin zona) → texto UTC para la base de datos. */
    private function parsearFecha($valor): ?string
    {
        if (! $valor) {
            return null;
        }
        try {
            return Carbon::parse($valor, $this->zona())->utc()->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return null;
        }
    }

    /** Inicio o fin de un día de Chile ('Y-m-d') expresado en UTC, para filtrar columnas guardadas en UTC. */
    private function bordeDia(string $fecha, bool $fin = false): string
    {
        $d = Carbon::parse($fecha, $this->zona());
        $d = $fin ? $d->endOfDay() : $d->startOfDay();

        return $d->utc()->format('Y-m-d H:i:s');
    }

    /** Las URL con ?ticket=... nunca deben quedar en los registros. */
    private function sinTicket(string $texto): string
    {
        return preg_replace('/ticket=[^&\s]+/i', 'ticket=***', $texto);
    }

    // ------------------------------------------------------------------
    // Búsqueda
    // ------------------------------------------------------------------

    public function buscar(string $palabrasClave, ?string $region = null, ?int $codigoEstado = null, ?string $categoria = null)
    {
        $query = Licitacion::query()
            ->where(function ($outer) use ($palabrasClave) {
                $outer->whereHas('items', function ($q) use ($palabrasClave) {
                    $q->where('nombre_producto', 'like', "%{$palabrasClave}%")
                        ->orWhere('descripcion', 'like', "%{$palabrasClave}%")
                        ->orWhere('categoria', 'like', "%{$palabrasClave}%");
                })
                    ->orWhere('nombre', 'like', "%{$palabrasClave}%")
                    ->orWhere('descripcion', 'like', "%{$palabrasClave}%");
            });

        if ($region) {
            $query->where('region', $region);
        }
        if ($codigoEstado) {
            $query->where('codigo_estado', $codigoEstado);
            if ($codigoEstado === 5) {
                // "Publicada" en la API no siempre significa vigente: se descartan las ya cerradas
                $query->where(function ($qq) {
                    $qq->whereNull('fecha_cierre')->orWhere('fecha_cierre', '>=', now());
                });
            }
        }
        if ($categoria) {
            $query->whereHas('items', fn ($q) => $q->where('categoria', $categoria));
        }

        return $query->with('items')->orderByDesc('fecha_publicacion');
    }

    public function categoriasDisponibles(int $limite = 40)
    {
        return LicitacionItem::whereNotNull('categoria')
            ->select('categoria')->distinct()->orderBy('categoria')->limit($limite)->pluck('categoria');
    }

    public function estadisticasPrecio(string $palabrasClave): array
    {
        $items = LicitacionItem::whereNotNull('monto_unitario')
            ->where(function ($q) use ($palabrasClave) {
                $q->where('nombre_producto', 'like', "%{$palabrasClave}%")
                    ->orWhere('descripcion', 'like', "%{$palabrasClave}%")
                    ->orWhere('categoria', 'like', "%{$palabrasClave}%");
            })
            ->get();

        if ($items->isEmpty()) {
            return ['count' => 0, 'min' => null, 'max' => null, 'promedio' => null];
        }

        return [
            'count' => $items->count(),
            'min' => $items->min('monto_unitario'),
            'max' => $items->max('monto_unitario'),
            'promedio' => round($items->avg('monto_unitario'), 0),
        ];
    }

    public function regionesQueMasCompran(string $palabrasClave, int $limite = 10)
    {
        return Licitacion::query()
            ->whereHas('items', function ($q) use ($palabrasClave) {
                $q->where('nombre_producto', 'like', "%{$palabrasClave}%")
                    ->orWhere('descripcion', 'like', "%{$palabrasClave}%")
                    ->orWhere('categoria', 'like', "%{$palabrasClave}%");
            })
            ->whereNotNull('region')
            ->selectRaw('region, count(*) as total')
            ->groupBy('region')->orderByDesc('total')->limit($limite)->get();
    }

    public function historialVentasPorRut(?string $rut): ?array
    {
        $rutNormalizado = self::normalizarRut($rut);
        if (! $rutNormalizado) {
            return null;
        }

        $items = LicitacionItem::where('proveedor_rut_normalizado', $rutNormalizado)
            ->whereNotNull('monto_unitario')->with('licitacion')->get();

        if ($items->isEmpty()) {
            return null;
        }

        return [
            'total_vendido' => $items->sum('monto_unitario'),
            'cantidad_contratos' => $items->count(),
            'organismos' => $items->pluck('licitacion.organismo_nombre')->filter()->unique()->values()->take(5),
        ];
    }

    /**
     * Oportunidades futuras en el mismo rubro de lo que el RUT ya vendió (spec. funcional, punto 5).
     * El panel de DidaxiaHub no venía en la exportación: se reconstruye con las mismas consultas del servicio.
     */
    public function oportunidadesPorRut(?string $rut, int $limite = 5): Collection
    {
        $rutNormalizado = self::normalizarRut($rut);
        if (! $rutNormalizado) {
            return collect();
        }

        $categorias = LicitacionItem::where('proveedor_rut_normalizado', $rutNormalizado)
            ->whereNotNull('categoria')
            ->selectRaw('categoria, count(*) as total')
            ->groupBy('categoria')->orderByDesc('total')->limit(5)->pluck('categoria');

        if ($categorias->isEmpty()) {
            return collect();
        }

        return Licitacion::query()
            ->where('codigo_estado', 5)
            ->where(fn ($q) => $q->whereNull('fecha_cierre')->orWhere('fecha_cierre', '>=', now()))
            ->whereHas('items', fn ($q) => $q->whereIn('categoria', $categorias))
            ->orderBy('fecha_cierre')->limit($limite)->get();
    }

    private function calcularMediana($valores)
    {
        $valores = $valores->sort()->values();
        $n = $valores->count();
        if ($n === 0) {
            return null;
        }
        $mitad = intdiv($n, 2);
        if ($n % 2 === 0) {
            return round(($valores[$mitad - 1] + $valores[$mitad]) / 2, 0);
        }

        return round($valores[$mitad], 0);
    }

    /** Filtros que acepta la búsqueda avanzada (los mismos 21 campos del formulario). */
    public const FILTROS_AVANZADOS = [
        'producto', 'comprador', 'tipo_comprador', 'region', 'comuna', 'categoria', 'estado', 'tipo_compra', 'codigo',
        'proveedor_nombre', 'proveedor_rut',
        'fecha_publicacion_desde', 'fecha_publicacion_hasta',
        'fecha_cierre_desde', 'fecha_cierre_hasta',
        'fecha_adjudicacion_desde', 'fecha_adjudicacion_hasta',
        'precio_min', 'precio_max', 'monto_min', 'monto_max',
    ];

    public function busquedaAvanzada(array $f): array
    {
        $licQuery = Licitacion::query();

        if (! empty($f['producto'])) {
            $texto = $f['producto'];
            $licQuery->where(function ($q) use ($texto) {
                $q->whereHas('items', fn ($qi) => $qi->where('nombre_producto', 'like', "%{$texto}%")->orWhere('descripcion', 'like', "%{$texto}%"))
                    ->orWhere('nombre', 'like', "%{$texto}%")
                    ->orWhere('descripcion', 'like', "%{$texto}%");
            });
        }
        if (! empty($f['comprador'])) {
            $licQuery->where('organismo_nombre', 'like', "%{$f['comprador']}%");
        }
        if (! empty($f['tipo_comprador'])) {
            $licQuery->where('tipo_comprador', $f['tipo_comprador']);
        }
        if (! empty($f['region'])) {
            $licQuery->where('region', $f['region']);
        }
        if (! empty($f['comuna'])) {
            $licQuery->where('comuna', 'like', "%{$f['comuna']}%");
        }
        if (! empty($f['categoria'])) {
            $licQuery->whereHas('items', fn ($q) => $q->where('categoria', $f['categoria']));
        }
        if (! empty($f['estado'])) {
            $licQuery->where('codigo_estado', $f['estado']);
        }
        if (! empty($f['tipo_compra'])) {
            $licQuery->where('tipo', $f['tipo_compra']);
        }
        if (! empty($f['codigo'])) {
            $licQuery->where('codigo_externo', 'like', "%{$f['codigo']}%");
        }
        if (! empty($f['proveedor_nombre'])) {
            $licQuery->whereHas('items', fn ($q) => $q->where('proveedor_nombre', 'like', "%{$f['proveedor_nombre']}%"));
        }
        if (! empty($f['proveedor_rut'])) {
            $rutNorm = self::normalizarRut($f['proveedor_rut']);
            $licQuery->whereHas('items', fn ($q) => $q->where('proveedor_rut_normalizado', $rutNorm));
        }
        // Rangos de fechas: días de Chile convertidos a UTC (así se guardan)
        foreach (['publicacion', 'cierre', 'adjudicacion'] as $campo) {
            if (! empty($f["fecha_{$campo}_desde"])) {
                $licQuery->where("fecha_{$campo}", '>=', $this->bordeDia($f["fecha_{$campo}_desde"]));
            }
            if (! empty($f["fecha_{$campo}_hasta"])) {
                $licQuery->where("fecha_{$campo}", '<=', $this->bordeDia($f["fecha_{$campo}_hasta"], true));
            }
        }
        if (! empty($f['precio_min'])) {
            $licQuery->whereHas('items', fn ($q) => $q->where('monto_unitario', '>=', $f['precio_min']));
        }
        if (! empty($f['precio_max'])) {
            $licQuery->whereHas('items', fn ($q) => $q->where('monto_unitario', '<=', $f['precio_max']));
        }
        if (! empty($f['monto_min'])) {
            $licQuery->whereHas('items', fn ($q) => $q->whereRaw('monto_unitario * cantidad_adjudicada >= ?', [$f['monto_min']]));
        }
        if (! empty($f['monto_max'])) {
            $licQuery->whereHas('items', fn ($q) => $q->whereRaw('monto_unitario * cantidad_adjudicada <= ?', [$f['monto_max']]));
        }

        $licitaciones = $licQuery->with('items')->get();
        $licitacionIds = $licitaciones->pluck('id');

        $itemsConPrecio = LicitacionItem::whereIn('licitacion_id', $licitacionIds)
            ->whereNotNull('monto_unitario')->get();

        $precios = $itemsConPrecio->pluck('monto_unitario');

        $basicas = [
            'total_procesos' => $licitaciones->count(),
            'abiertos' => $licitaciones->where('codigo_estado', 5)->count(),
            'cerrados' => $licitaciones->where('codigo_estado', 6)->count(),
            'adjudicados' => $licitaciones->where('codigo_estado', 8)->count(),
            'monto_total' => $itemsConPrecio->sum(fn ($i) => ($i->monto_unitario ?? 0) * ($i->cantidad_adjudicada ?? 0)),
            'precio_min' => $precios->isNotEmpty() ? $precios->min() : null,
            'precio_max' => $precios->isNotEmpty() ? $precios->max() : null,
            'precio_promedio' => $precios->isNotEmpty() ? round($precios->avg(), 0) : null,
            'precio_mediana' => $this->calcularMediana($precios),
        ];

        $porRegion = $licitaciones->whereNotNull('region')->groupBy('region');
        $regionesMonto = $porRegion->map(function ($grupo) {
            $ids = $grupo->pluck('id');

            return LicitacionItem::whereIn('licitacion_id', $ids)->whereNotNull('monto_unitario')
                ->get()->sum(fn ($i) => $i->monto_unitario * ($i->cantidad_adjudicada ?? 0));
        })->sortDesc();
        $tz = $this->zona();
        $recurrenciaRegion = $porRegion->map(function ($grupo) use ($tz) {
            return $grupo->pluck('fecha_publicacion')->filter()->map(fn ($f) => $f->copy()->timezone($tz)->format('Y-m'))->unique()->count();
        })->sortDesc();

        $territoriales = [
            'regiones' => $porRegion->keys()->values(),
            'regiones_por_conteo' => $porRegion->map->count()->sortDesc()->take(10),
            'regiones_por_monto' => $regionesMonto->take(10),
            'comunas_por_conteo' => $licitaciones->whereNotNull('comuna')->groupBy('comuna')->map->count()->sortDesc()->take(10),
            'regiones_recurrencia' => $recurrenciaRegion->take(10),
        ];

        $porOrganismo = $licitaciones->whereNotNull('organismo_nombre')->groupBy('organismo_nombre');
        $organismosMonto = $porOrganismo->map(function ($grupo) {
            $ids = $grupo->pluck('id');

            return LicitacionItem::whereIn('licitacion_id', $ids)->whereNotNull('monto_unitario')
                ->get()->sum(fn ($i) => $i->monto_unitario * ($i->cantidad_adjudicada ?? 0));
        })->sortDesc();

        $compradores = [
            'instituciones' => $porOrganismo->keys()->values(),
            'instituciones_por_frecuencia' => $porOrganismo->map->count()->sortDesc()->take(10),
            'instituciones_por_monto' => $organismosMonto->take(10),
            'por_tipo' => $licitaciones->groupBy(fn ($l) => $l->tipo_comprador ?: 'Otros')->map->count()->sortDesc(),
        ];

        $itemsAdjudicados = $itemsConPrecio->whereNotNull('proveedor_nombre')->load('licitacion');
        $porProveedor = $itemsAdjudicados->groupBy('proveedor_nombre');
        $proveedoresMonto = $porProveedor->map(fn ($grupo) => $grupo->sum(fn ($i) => $i->monto_unitario * ($i->cantidad_adjudicada ?? 0)))->sortDesc();
        $montoTotalAdjudicado = $proveedoresMonto->sum();

        $competitivas = [
            'proveedores' => $porProveedor->keys()->values(),
            'proveedores_por_adjudicaciones' => $porProveedor->map->count()->sortDesc()->take(10),
            'proveedores_por_monto' => $proveedoresMonto->take(10),
            'proveedor_regiones' => $porProveedor->map(function ($grupo) {
                return $grupo->pluck('licitacion.region')->filter()->unique()->values();
            }),
            'proveedores_dominantes' => $montoTotalAdjudicado > 0
                ? $proveedoresMonto->filter(fn ($monto) => ($monto / $montoTotalAdjudicado) >= 0.20)
                : collect(),
        ];

        return compact('basicas', 'territoriales', 'compradores', 'competitivas', 'licitaciones');
    }
}
