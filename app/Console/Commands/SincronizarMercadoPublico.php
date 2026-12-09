<?php

namespace App\Console\Commands;

use App\Services\MercadoPublico\MercadoPublicoService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class SincronizarMercadoPublico extends Command
{
    protected $signature = 'mercado:sincronizar {--fecha= : Fecha específica a sincronizar, formato d-m-Y} {--forzar : Sincronizar aunque el día ya se haya hecho en las últimas 6 horas}';

    protected $description = 'Descarga y guarda las licitaciones de ChileCompra del día (hora de Chile) o de una fecha específica';

    public function handle(MercadoPublicoService $servicio): int
    {
        // "Hoy" es el día de Chile: la tarea de las 23:30 corre a las 02:30 UTC del día siguiente
        $fecha = $this->option('fecha')
            ? Carbon::createFromFormat('!d-m-Y', $this->option('fecha'), config('mercado_publico.zona_horaria'))
            : $servicio->hoy();

        // Protege la cuota diaria si la tarea programada queda configurada para correr más de una vez al día
        if (! $this->option('fecha') && ! $this->option('forzar')) {
            $ultima = \App\Models\MercadoPublico\CoberturaDiaria::where('fecha', $fecha->format('Y-m-d'))->value('sincronizado_at');
            if ($ultima && \Illuminate\Support\Carbon::parse($ultima)->gt(now()->subHours(6))) {
                $this->info('El día '.$fecha->format('d/m/Y').' ya se sincronizó hace menos de 6 horas (usa --forzar para repetir).');

                return self::SUCCESS;
            }
        }

        // Una sola ejecución a la vez (las tareas cron de hPanel no evitan solapamientos)
        $lock = Cache::lock('mercado:sincronizar', 3 * 3600);
        if (! $lock->get()) {
            $this->warn('Ya hay una sincronización en curso.');

            return self::SUCCESS;
        }

        try {
            $this->info("Sincronizando licitaciones de ChileCompra para {$fecha->format('d/m/Y')}...");
            [$ok, $mensaje, $total] = $servicio->sincronizarFecha($fecha);
        } finally {
            $lock->release();
        }

        if ($ok) {
            $this->info($mensaje." ({$total} licitación(es) procesada(s))");
        } else {
            $this->error($mensaje);
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
