<?php

namespace App\Console\Commands;

use App\Support\AyudaBanco;
use Illuminate\Console\Command;

/** Agrega al asistente las preguntas nuevas del banco (al actualizar la bóveda) sin tocar las editadas en ChatBot. */
class BancoAyuda extends Command
{
    protected $signature = 'ayuda:banco {--actualizar : También pone al día el texto de las preguntas del banco que nadie editó}';

    protected $description = 'Carga las preguntas del banco inicial del asistente de ayuda';

    public function handle(): int
    {
        $r = AyudaBanco::cargar((bool) $this->option('actualizar'));
        $this->info("Preguntas nuevas: {$r['nuevas']} · actualizadas: {$r['actualizadas']}");

        return self::SUCCESS;
    }
}
