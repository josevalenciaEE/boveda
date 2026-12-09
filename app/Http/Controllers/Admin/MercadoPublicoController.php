<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MercadoPublico\CoberturaDiaria;
use App\Models\MercadoPublico\CuotaUso;
use App\Models\MercadoPublico\Licitacion;
use App\Models\MercadoPublico\SolicitudHistorica;
use App\Services\MercadoPublico\MercadoPublicoService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Estado de la sincronización con la API (equivale a ChileCompraAdminController, que no venía en la exportación).
 * "Sincronizar ahora" no corre en la petición web (un día completo son ~1.000 llamadas con pausa de 150 ms y
 * superaría el tiempo máximo de PHP): deja una marca que procesa la tarea programada mercado:historicos.
 */
class MercadoPublicoController extends Controller
{
    public const MARCA = 'mercado.sincronizacion_solicitada';

    public function index(MercadoPublicoService $servicio)
    {
        $hoy = $servicio->hoy();

        return view('admin.mercado.index', [
            'tieneTicket' => $servicio->tieneTicket(),
            'limite' => $servicio->limiteDiario(),
            'usadaHoy' => $servicio->cuotaUsadaHoy(),
            'margen' => (int) config('mercado_publico.margen_seguridad'),
            'ultimosDias' => CoberturaDiaria::orderByDesc('fecha')->limit(10)->get(),
            'diasCubiertos' => CoberturaDiaria::count(),
            'primerDia' => CoberturaDiaria::min('fecha'),
            'totalLicitaciones' => Licitacion::count(),
            'cuota7' => CuotaUso::where('fecha', '>=', $hoy->copy()->subDays(6)->format('Y-m-d'))->orderBy('fecha')->get(),
            'solicitudes' => SolicitudHistorica::with('user')->whereIn('estado', ['pendiente', 'en_proceso'])->orderBy('created_at')->get(),
            'marca' => Cache::get(self::MARCA),
            'hoy' => $hoy,
        ]);
    }

    public function sincronizar(Request $request)
    {
        Cache::put(self::MARCA, ['por' => $request->user()->name, 'en' => now()->toIso8601String()], now()->addDay());
        Audit::log('mercado.sincronizacion_solicitada', $request->user());

        return redirect()->route('admin.mercado')->with('ok', 'Listo: la sincronización de hoy se ejecutará en la próxima pasada de la tarea programada (máximo 30 minutos).');
    }
}
