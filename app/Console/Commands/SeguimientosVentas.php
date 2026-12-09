<?php

namespace App\Console\Commands;

use App\Support\Seguimientos;
use Illuminate\Console\Command;

/**
 * Seguimientos automáticos al cliente. Correr cada 30 minutos (hPanel): arma la cola del día una vez por día hábil
 * (también la arma el resumen de las 07:30) y envía lo que ya está a la hora, en horario hábil de Chile.
 */
class SeguimientosVentas extends Command
{
    protected $signature = 'ventas:seguimientos
        {--solo-planificar : Solo arma la cola del día, sin enviar}
        {--forzar : Vuelve a revisar la cola de hoy aunque ya se haya armado}';

    protected $description = 'Arma la cola diaria de seguimientos al cliente y envía los que ya están a la hora';

    public function handle(): int
    {
        $n = Seguimientos::planificar(null, (bool) $this->option('forzar'));
        if ($n) {
            $this->info("Seguimientos programados para hoy: {$n}");
        }
        if ($this->option('solo-planificar')) {
            return self::SUCCESS;
        }
        $r = Seguimientos::procesar();
        if (array_sum($r)) {
            $this->info("Enviados: {$r['enviados']} · Omitidos: {$r['omitidos']} · Errores: {$r['errores']} · Para otro día: {$r['postergados']}");
        }

        return self::SUCCESS;
    }
}
