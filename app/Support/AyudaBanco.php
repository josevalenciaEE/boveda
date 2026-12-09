<?php

namespace App\Support;

use App\Models\HelpArticle;

/**
 * Banco inicial del asistente (database/data/ayuda-banco.php). Se carga al migrar y con `php artisan ayuda:banco`.
 * Agrega las preguntas que falten (por clave). Con $actualizar, también pone al día el texto de las del banco que
 * ningún administrador editó; las editadas o creadas en ChatBot nunca se tocan.
 */
final class AyudaBanco
{
    public static function entradas(): array
    {
        return require database_path('data/ayuda-banco.php');
    }

    /** @return array{nuevas: int, actualizadas: int} */
    public static function cargar(bool $actualizar = false): array
    {
        $res = ['nuevas' => 0, 'actualizadas' => 0];
        foreach (self::entradas() as $i => $e) {
            $data = [
                'categoria' => $e['categoria'],
                'titulo' => $e['titulo'],
                'variantes' => implode("\n", $e['variantes'] ?? []),
                'respuesta' => trim($e['respuesta']),
                'perfiles' => $e['perfiles'] ?? ['todos'],
                'modulo' => $e['modulo'] ?? null,
                'orden' => $e['orden'] ?? ($i + 1) * 10,
            ];
            $a = HelpArticle::where('clave', $e['clave'])->first();
            if (! $a) {
                HelpArticle::create($data + ['clave' => $e['clave'], 'activo' => true]);
                $res['nuevas']++;
            } elseif ($actualizar && ! $a->editado_at) {
                $a->fill($data)->save();
                $res['actualizadas']++;
            }
        }

        return $res;
    }
}
