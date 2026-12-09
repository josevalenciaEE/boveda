<?php

namespace App\Console\Commands;

use App\Models\MercadoPublico\Alerta;
use App\Models\MercadoPublico\NotificacionEnviada;
use App\Models\User;
use App\Notifications\AlertaLicitaciones;
use App\Services\MercadoPublico\MercadoPublicoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class EnviarAlertasMercadoPublico extends Command
{
    protected $signature = 'mercado:alertas';

    protected $description = 'Revisa las alertas guardadas de Mercado Público y envía las licitaciones nuevas que calzan';

    public function handle(MercadoPublicoService $servicio): int
    {
        $busquedas = Alerta::where('activo', true)->with('user')->get();
        $enviadas = 0;

        foreach ($busquedas as $busqueda) {
            // En la bóveda: solo cuentas activas que mantienen el módulo asignado
            if (! self::puedeRecibir($busqueda->user) || ! $busqueda->debeEjecutarse()) {
                continue;
            }

            if (! empty($busqueda->filtros_avanzados)) {
                $filtrosConEstado = array_merge($busqueda->filtros_avanzados, ['estado' => 5]);
                $resultadoAvanzado = $servicio->busquedaAvanzada($filtrosConEstado);
                $resultados = $resultadoAvanzado['licitaciones']->where('codigo_estado', 5)->values();
            } else {
                $resultados = $servicio->buscar($busqueda->palabras_clave, $busqueda->region_filtro, 5)->get();
            }

            $yaEnviados = NotificacionEnviada::where('busqueda_id', $busqueda->id)
                ->pluck('licitacion_id')->toArray();
            $nuevos = $resultados->reject(fn ($lic) => in_array($lic->id, $yaEnviados))->values();

            $busqueda->update(['ultima_ejecucion' => now()]);

            if ($nuevos->isEmpty()) {
                continue;
            }

            try {
                $busqueda->user->notify(new AlertaLicitaciones($busqueda, $nuevos));
                foreach ($nuevos as $lic) {
                    NotificacionEnviada::create([
                        'busqueda_id' => $busqueda->id,
                        'licitacion_id' => $lic->id,
                        'enviado_at' => now(),
                    ]);
                }
                $enviadas++;
                $this->info("Alerta «{$busqueda->nombre}» enviada a {$busqueda->user->name} ({$nuevos->count()} resultado(s) nuevo(s)).");
            } catch (\Exception $e) {
                Log::error('Error enviando alerta de Mercado Público: '.$e->getMessage());
            }
        }

        $this->info("Listo. Alertas enviadas: {$enviadas}.");

        return self::SUCCESS;
    }

    public static function puedeRecibir(?User $user): bool
    {
        return $user !== null && $user->isActive() && $user->hasModule('mercado_publico');
    }
}
