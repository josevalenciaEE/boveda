<?php

namespace App\Http\Controllers;

use App\Models\SalesLead;
use App\Models\SalesQuote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Reportes de Ventas, calculados en el servidor con los datos legibles del embudo (D8): etapas, montos, países,
 * orígenes, fechas y cotizaciones. Nunca usan nombres ni datos de contacto. Cada vendedor ve los suyos; los
 * supervisores, los de todos (con filtro por vendedor).
 */
class SalesReportController extends SalesController
{
    public function report(Request $request): JsonResponse
    {
        $me = $request->user();
        $tz = config('boveda.zona_horaria');
        $data = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'vendedor' => ['nullable', 'integer'],
        ]);
        $desde = Carbon::parse($data['desde'] ?? now($tz)->subDays(89)->toDateString(), $tz)->startOfDay()->utc();
        $hasta = Carbon::parse($data['hasta'] ?? now($tz)->toDateString(), $tz)->endOfDay()->utc();

        $lists = $this->visibleLists($me)->when($me->isSalesSupervisor() && ! empty($data['vendedor']), fn ($c) => $c->where('owner_id', (int) $data['vendedor']));
        $owner = $lists->pluck('owner_id', 'id');
        $names = $this->team()->pluck('name', 'id');
        $leads = SalesLead::whereIn('data_list_id', $lists->pluck('id'))->get();
        $vend = fn (SalesLead $l) => $names[$owner[$l->data_list_id] ?? 0] ?? 'Sin asignar';
        $in = fn ($date) => $date && $date->between($desde, $hasta);
        $etapas = config('ventas.etapas');
        $ganadoKeys = collect($etapas)->filter(fn ($e) => ! empty($e['ganado']))->keys()->all();
        $cerradas = collect($etapas)->filter(fn ($e) => ! empty($e['cerrada']))->keys()->all();

        $nuevos = $leads->filter(fn ($l) => $in($l->created_at));
        $ganados = $leads->filter(fn ($l) => in_array($l->etapa, $ganadoKeys, true) && $in($l->cerrado_at));
        $perdidos = $leads->filter(fn ($l) => $l->etapa === 'perdido' && $in($l->cerrado_at));
        $abiertos = $leads->reject(fn ($l) => in_array($l->etapa, $cerradas, true));

        // por persona: lo que entró, lo que se cerró en el período y lo que sigue abierto hoy
        $porVendedor = $leads->groupBy($vend)->map(function (Collection $ls, $name) use ($in, $ganadoKeys, $cerradas) {
            $g = $ls->filter(fn ($l) => in_array($l->etapa, $ganadoKeys, true) && $in($l->cerrado_at));
            $p = $ls->filter(fn ($l) => $l->etapa === 'perdido' && $in($l->cerrado_at));

            return [
                'vendedor' => $name,
                'nuevos' => $ls->filter(fn ($l) => $in($l->created_at))->count(),
                'abiertos' => $ls->reject(fn ($l) => in_array($l->etapa, $cerradas, true))->count(),
                'ganados' => $g->count(),
                'perdidos' => $p->count(),
                'tasa_cierre' => $g->count() + $p->count() ? (int) round($g->count() / ($g->count() + $p->count()) * 100) : null,
                'monto_ganado' => $this->sumByCurrency($g),
                'monto_abierto' => $this->sumByCurrency($ls->reject(fn ($l) => in_array($l->etapa, $cerradas, true))),
                'respuesta_horas' => $this->medianHours($ls->filter(fn ($l) => $in($l->created_at))),
            ];
        })->sortBy('vendedor')->values();

        $group = fn (Collection $ls, callable $key) => $ls->groupBy($key)->map(fn ($g, $k) => ['clave' => (string) $k, 'cantidad' => $g->count()])->sortByDesc('cantidad')->values();

        // cotizaciones creadas en el período
        $quotes = SalesQuote::whereIn('sales_lead_id', $leads->pluck('id'))->whereBetween('created_at', [$desde, $hasta])->get();
        $emitidas = $quotes->whereNotNull('emitida_at')->whereNotIn('estado', ['borrador', 'por_aprobar']);
        $aceptadas = $quotes->where('estado', 'aceptada');
        $productos = [];
        foreach ($aceptadas as $q) {
            foreach ($q->items as $it) {
                $k = ($it['codigo'] ?: '—').'|'.$q->moneda;
                $productos[$k] ??= ['codigo' => $it['codigo'] ?: '—', 'descripcion' => $it['descripcion'], 'moneda' => $q->moneda, 'cantidad' => 0, 'monto' => 0];
                $productos[$k]['cantidad'] += $it['cantidad'];
                $productos[$k]['monto'] += $it['total'];
            }
        }

        // ganados por mes (según fecha de cierre), dentro del período
        $porMes = $ganados->groupBy(fn ($l) => $l->cerrado_at->timezone(config('boveda.zona_horaria'))->format('Y-m'))
            ->map(fn ($g, $mes) => ['mes' => $mes, 'cantidad' => $g->count(), 'monto' => $this->sumByCurrency($g)])->sortKeys()->values();

        return response()->json([
            'periodo' => ['desde' => $desde->timezone($tz)->toDateString(), 'hasta' => $hasta->timezone($tz)->toDateString()],
            'resumen' => [
                'nuevos' => $nuevos->count(),
                'abiertos' => $abiertos->count(),
                'ganados' => $ganados->count(),
                'perdidos' => $perdidos->count(),
                'tasa_cierre' => $ganados->count() + $perdidos->count() ? (int) round($ganados->count() / ($ganados->count() + $perdidos->count()) * 100) : null,
                'monto_ganado' => $this->sumByCurrency($ganados),
                'monto_abierto' => $this->sumByCurrency($abiertos),
                'respuesta_horas' => $this->medianHours($nuevos),
            ],
            'por_etapa' => collect($etapas)->map(fn ($e, $k) => ['clave' => $k, 'nombre' => $e['nombre'], 'cantidad' => $leads->where('etapa', $k)->count(), 'monto' => $this->sumByCurrency($leads->where('etapa', $k))])->values(),
            'por_vendedor' => $porVendedor,
            'por_origen' => $group($nuevos, fn ($l) => $l->origen),
            'por_pais' => $group($nuevos, fn ($l) => $l->pais ?? '—'),
            'motivos_perdida' => $group($perdidos, fn ($l) => $l->motivo_perdida ?? 'otro'),
            'ganados_por_mes' => $porMes,
            'cotizaciones' => [
                'creadas' => $quotes->count(),
                'emitidas' => $emitidas->count(),
                'aceptadas' => $aceptadas->count(),
                'rechazadas' => $quotes->where('estado', 'rechazada')->count(),
                'vencidas' => $quotes->where('estado', 'vencida')->count(),
                'por_aprobar' => $quotes->where('estado', 'por_aprobar')->count(),
                'monto_emitido' => $this->sumQuotes($emitidas),
                'monto_aceptado' => $this->sumQuotes($aceptadas),
                'dias_a_aceptacion' => $this->median($aceptadas->filter(fn ($q) => $q->emitida_at && $q->cerrada_at)->map(fn ($q) => $q->emitida_at->diffInHours($q->cerrada_at) / 24)),
                'productos' => collect($productos)->sortByDesc('monto')->values(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    private function sumByCurrency(Collection $leads): array
    {
        return $leads->filter(fn ($l) => $l->monto_estimado !== null && $l->moneda)->groupBy('moneda')
            ->map(fn ($g) => round($g->sum(fn ($l) => (float) $l->monto_estimado), 2))->all();
    }

    private function sumQuotes(Collection $quotes): array
    {
        return $quotes->groupBy('moneda')->map(fn ($g) => round($g->sum('total'), 2))->all();
    }

    private function medianHours(Collection $leads): ?float
    {
        return $this->median($leads->filter(fn ($l) => $l->primer_contacto_at && $l->primer_contacto_at->gte($l->created_at))
            ->map(fn ($l) => $l->created_at->diffInMinutes($l->primer_contacto_at) / 60));
    }

    private function median(Collection $values): ?float
    {
        $v = $values->values()->sort()->values();
        if ($v->isEmpty()) {
            return null;
        }
        $mid = intdiv($v->count(), 2);

        return round($v->count() % 2 ? $v[$mid] : ($v[$mid - 1] + $v[$mid]) / 2, 1);
    }
}
