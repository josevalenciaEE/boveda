<?php

namespace App\Console\Commands;

use App\Models\DataList;
use App\Models\SalesLead;
use App\Models\User;
use App\Notifications\ResumenVentas as ResumenVentasMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Resumen diario de Ventas: seguimientos de hoy y vencidos de cada persona y, para supervisores, el estado del
 * equipo y lo de ayer (nuevos, ganados, perdidos). Lo lanza boveda:resumen-calendario (07:30 de Chile), así que
 * no necesita otra tarea programada. Sale una vez al día aunque el cron corra más seguido.
 */
class ResumenVentas extends Command
{
    protected $signature = 'ventas:resumen {--forzar : Enviar aunque ya se haya enviado hoy}';

    protected $description = 'Envía el resumen diario de Ventas a quienes lo tienen activado';

    public function handle(): int
    {
        $tz = config('boveda.zona_horaria');

        // Cotizaciones vencidas (lista o enviada, con la validez ya pasada). Se hace siempre, aunque el resumen ya haya salido.
        $hoy = now($tz)->toDateString();
        \App\Models\SalesQuote::whereIn('estado', ['lista', 'enviada'])->where('valida_hasta', '<', $hoy)->get()
            ->each(function (\App\Models\SalesQuote $q) {
                $q->forceFill(['estado' => 'vencida', 'cerrada_at' => now()])->save();
                \App\Support\Audit::log('cotizacion.vencida', null, ['folio' => $q->folio]);
            });

        // la cola de seguimientos al cliente de hoy se arma antes del resumen, para incluirla
        \App\Support\Seguimientos::planificar();

        $marca = 'ventas.resumen.'.now($tz)->format('Y-m-d');
        if (! $this->option('forzar') && ! Cache::add($marca, true, now()->addHours(36))) {
            $this->info('El resumen de Ventas de hoy ya se envió.');

            return self::SUCCESS;
        }

        $start = now($tz)->startOfDay()->utc();
        $end = now($tz)->endOfDay()->utc();
        $abiertas = array_keys(array_filter(config('ventas.etapas'), fn ($e) => empty($e['cerrada'])));
        $team = User::active()->get()->filter->hasModule('ventas');
        $listOwner = DataList::where('kind', 'leads')->pluck('owner_id', 'id');

        // seguimientos pendientes (hasta el fin de hoy) de prospectos abiertos, agrupados por vendedor
        $pending = SalesLead::whereIn('etapa', $abiertas)->whereNotNull('proximo_seguimiento_at')
            ->where('proximo_seguimiento_at', '<=', $end)->orderBy('proximo_seguimiento_at')->get()
            ->groupBy(fn (SalesLead $l) => $listOwner[$l->data_list_id] ?? 0);

        $item = fn (SalesLead $l) => ['resumen' => $l->resumen(), 'enlace' => $l->enlace(), 'fecha' => $l->proximo_seguimiento_at->timezone($tz)->format('d-m')];
        $split = function ($leads) use ($start, $item) {
            [$vencidos, $hoy] = collect($leads)->partition(fn (SalesLead $l) => $l->proximo_seguimiento_at->lt($start));

            return [$hoy->map($item)->values()->all(), $vencidos->map($item)->values()->all()];
        };

        // lo de ayer, para supervisores
        $yStart = now($tz)->subDay()->startOfDay()->utc();
        $yEnd = now($tz)->subDay()->endOfDay()->utc();
        $ganadas = array_keys(array_filter(config('ventas.etapas'), fn ($e) => ! empty($e['ganado'])));
        $ayer = [
            'nuevos' => SalesLead::whereBetween('created_at', [$yStart, $yEnd])->count(),
            'ganados' => SalesLead::whereIn('etapa', $ganadas)->whereBetween('cerrado_at', [$yStart, $yEnd])->count(),
            'perdidos' => SalesLead::where('etapa', 'perdido')->whereBetween('cerrado_at', [$yStart, $yEnd])->count(),
        ];

        // seguimientos al cliente que salen hoy, por vendedor
        $cola = \App\Models\SalesFollowup::where('estado', 'pendiente')->where('programado_para', '<=', $end)->with('lead:id,data_list_id')->get()
            ->groupBy(fn ($f) => $listOwner[$f->lead?->data_list_id] ?? 0)->map->count();
        $hora = sprintf('%02d:00', (int) config('ventas.seguimientos.hora', 11));

        $bandeja = \App\Models\SalesInbox::count();
        $porAprobar = \App\Models\SalesQuote::where('estado', 'por_aprobar')->count();
        $sent = 0;
        foreach ($team->where('sales_digest', true) as $user) {
            [$hoy, $vencidos] = $split($pending->get($user->id, []));
            $equipo = null;
            if ($user->isSalesSupervisor()) {
                $equipo = ['vencidos' => [], 'hoy' => [], 'bandeja' => $bandeja, 'por_aprobar' => $porAprobar] + $ayer;
                foreach ($team->where('id', '!=', $user->id) as $other) {
                    [$h, $v] = $split($pending->get($other->id, []));
                    if ($v) {
                        $equipo['vencidos'][$other->name] = count($v);
                    }
                    if ($h) {
                        $equipo['hoy'][$other->name] = count($h);
                    }
                }
                if (! $equipo['vencidos'] && ! $equipo['hoy'] && ! array_sum($ayer) && ! $bandeja && ! $porAprobar) {
                    $equipo = null;
                }
            }
            $correos = (int) ($cola[$user->id] ?? 0);
            if (! $hoy && ! $vencidos && ! $equipo && ! $correos) {
                continue;
            }
            $user->notify(new ResumenVentasMail($hoy, $vencidos, $equipo, $correos ? ['cantidad' => $correos, 'hora' => $hora] : null));
            $sent++;
        }

        $this->info("Resúmenes de Ventas enviados: {$sent}");

        return self::SUCCESS;
    }
}
