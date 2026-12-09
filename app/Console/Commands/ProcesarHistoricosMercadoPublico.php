<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\MercadoPublicoController as AdminMercado;
use App\Models\MercadoPublico\SolicitudHistorica;
use App\Notifications\HistoricoLicitacionesListo;
use App\Services\MercadoPublico\MercadoPublicoService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcesarHistoricosMercadoPublico extends Command
{
    protected $signature = 'mercado:historicos';

    protected $description = 'Completa rangos históricos pendientes de Mercado Público usando solo la cuota de API sobrante del día';

    public function handle(MercadoPublicoService $servicio): int
    {
        // Cada pasada puede durar más de 30 minutos (cron de hPanel): nunca dos a la vez
        $lock = Cache::lock('mercado:historicos', 6 * 3600);
        if (! $lock->get()) {
            $this->info('Hay otra ejecución en curso.');

            return self::SUCCESS;
        }

        try {
            $this->sincronizacionPedida($servicio);

            return $this->procesar($servicio);
        } finally {
            $lock->release();
        }
    }

    /** "Sincronizar hoy" desde Administración → Mercado Público (no corre en la petición web). */
    private function sincronizacionPedida(MercadoPublicoService $servicio): void
    {
        if (! Cache::pull(AdminMercado::MARCA)) {
            return;
        }
        [$ok, $mensaje, $cantidad] = $servicio->sincronizarFecha($servicio->hoy());
        $ok ? $this->info("{$mensaje} ({$cantidad} licitación(es))") : $this->error($mensaje);
    }

    private function procesar(MercadoPublicoService $servicio): int
    {
        // Cuota que siempre se reserva para la sincronización diaria normal
        $margen = (int) config('mercado_publico.margen_seguridad', 1500);

        $disponible = $servicio->cuotaDisponibleHoy() - $margen;
        if ($disponible <= 50) {
            $this->info("Sin cuota sobrante disponible por ahora (se reservan {$margen} para la sincronización diaria).");

            return self::SUCCESS;
        }

        $solicitud = SolicitudHistorica::whereIn('estado', ['pendiente', 'en_proceso'])
            ->orderBy('created_at')
            ->first();

        if (! $solicitud) {
            $this->info('No hay solicitudes históricas pendientes.');

            return self::SUCCESS;
        }

        if ($solicitud->estado === 'pendiente') {
            $solicitud->update(['estado' => 'en_proceso']);
        }

        $diasTotales = (int) $solicitud->fecha_desde->diffInDays($solicitud->fecha_hasta) + 1;
        $diasFaltantes = $servicio->diasFaltantes($solicitud->fecha_desde, $solicitud->fecha_hasta);

        if (empty($diasFaltantes)) {
            $this->completarSolicitud($solicitud, $diasTotales, 0);

            return self::SUCCESS;
        }

        $procesados = 0;
        foreach ($diasFaltantes as $fechaStr) {
            $disponibleActual = $servicio->cuotaDisponibleHoy() - $margen;
            if ($disponibleActual <= 50) {
                $this->info('Cuota sobrante agotada por ahora, se sigue en la próxima ejecución.');
                break;
            }

            $fecha = Carbon::parse($fechaStr, config('mercado_publico.zona_horaria'));
            [$ok, $mensaje, $cantidad] = $servicio->sincronizarFecha($fecha);
            if ($ok) {
                $procesados++;
                $this->info("Sincronizado {$fechaStr} ({$cantidad} licitación(es)).");
            } else {
                $this->error("Error sincronizando {$fechaStr}: {$mensaje}");
                Log::error("ProcesarHistoricosMercadoPublico: error en {$fechaStr} - {$mensaje}");
            }
        }

        $this->info("Procesados {$procesados} día(s) de la solicitud #{$solicitud->id} en esta ejecución.");

        $diasFaltantesDespues = $servicio->diasFaltantes($solicitud->fecha_desde, $solicitud->fecha_hasta);
        $solicitud->update([
            'dias_totales' => $diasTotales,
            'dias_completados' => $diasTotales - count($diasFaltantesDespues),
        ]);

        if (empty($diasFaltantesDespues)) {
            $this->completarSolicitud($solicitud, $diasTotales, 0);
        }

        return self::SUCCESS;
    }

    private function completarSolicitud(SolicitudHistorica $solicitud, int $diasTotales, int $diasFaltantes): void
    {
        $solicitud->update([
            'estado' => 'completado',
            'dias_totales' => $diasTotales,
            'dias_completados' => $diasTotales - $diasFaltantes,
        ]);

        if (! $solicitud->notificado && EnviarAlertasMercadoPublico::puedeRecibir($solicitud->user)) {
            try {
                $solicitud->user->notify(new HistoricoLicitacionesListo($solicitud));
                $solicitud->update(['notificado' => true]);
                $this->info("Solicitud #{$solicitud->id} completada; aviso enviado a {$solicitud->user->name}.");
            } catch (\Exception $e) {
                Log::error('Error enviando aviso de histórico completado: '.$e->getMessage());
            }
        }
    }
}
