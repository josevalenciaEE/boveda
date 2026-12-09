<?php

namespace App\Console\Commands;

use App\Models\MercadoPublico\NotificacionEnviada;
use App\Notifications\RecordatorioCierreLicitacion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class EnviarRecordatoriosMercadoPublico extends Command
{
    protected $signature = 'mercado:recordatorios';

    protected $description = 'Avisa a quienes recibieron una alerta de una licitación que está por cerrar';

    public function handle(): int
    {
        $pendientes = NotificacionEnviada::where('recordatorio_enviado', false)
            ->whereHas('licitacion', function ($q) {
                $q->whereNotNull('fecha_cierre')
                    ->where('fecha_cierre', '>=', now())
                    ->where('fecha_cierre', '<=', now()->addDays(2))
                    ->where('codigo_estado', 5);
            })
            ->with(['licitacion', 'busqueda.user'])
            ->get();

        $enviados = 0;

        foreach ($pendientes as $notif) {
            $user = $notif->busqueda?->user;
            if (! $notif->busqueda || ! $notif->licitacion || ! EnviarAlertasMercadoPublico::puedeRecibir($user) || ! $notif->busqueda->activo) {
                $notif->update(['recordatorio_enviado' => true]);
                continue;
            }

            try {
                $user->notify(new RecordatorioCierreLicitacion($notif->licitacion, $notif->busqueda));
                $notif->update(['recordatorio_enviado' => true]);
                $enviados++;
                $this->info("Recordatorio enviado a {$user->name} («{$notif->licitacion->nombre}»).");
            } catch (\Exception $e) {
                Log::error('Error enviando recordatorio de Mercado Público: '.$e->getMessage());
            }
        }

        $this->info("Listo. Recordatorios enviados: {$enviados}.");

        return self::SUCCESS;
    }
}
