<?php

namespace App\Console\Commands;

use App\Support\EnvWriter;
use Illuminate\Console\Command;

use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Cambia una variable del .env sin editar el archivo a mano (respeta comillas, no duplica líneas) y aplica el cambio.
 *   php artisan boveda:env VENTAS_COT_RUT "76.123.456-7"
 *   php artisan boveda:env MAIL_PASSWORD --secreto      (pide el valor sin mostrarlo)
 *   php artisan boveda:env VENTAS_COT_RUT --ver
 */
class AjustarEnv extends Command
{
    protected $signature = 'boveda:env {clave : Nombre de la variable, p. ej. VENTAS_COT_RUT} {valor? : Valor nuevo (vacío = lo pregunta)}
        {--secreto : Pide el valor sin mostrarlo en pantalla}
        {--ver : Solo muestra el valor actual (oculta contraseñas y llaves)}';

    protected $description = 'Cambia o muestra una variable del .env y regenera la caché de configuración';

    private const PROTEGIDAS = ['APP_KEY'];

    public function handle(): int
    {
        $clave = strtoupper(trim((string) $this->argument('clave')));
        if (! preg_match('/^[A-Z][A-Z0-9_]{1,80}$/', $clave)) {
            $this->error('El nombre de la variable solo lleva mayúsculas, números y _ (p. ej. VENTAS_COT_RUT).');

            return self::FAILURE;
        }
        $path = base_path('.env');
        $actual = $this->current($path, $clave);
        $sensible = (bool) preg_match('/PASSWORD|SECRET|TICKET|TOKEN|KEY/', $clave);

        if ($this->option('ver')) {
            $this->line($actual === null ? "{$clave} no está definida." : "{$clave}=".($sensible && $actual !== '' ? '•••••• (oculta)' : $actual));

            return self::SUCCESS;
        }
        if (in_array($clave, self::PROTEGIDAS, true)) {
            $this->error("{$clave} no se cambia con este comando: cambiarla deja ilegibles los datos cifrados con ella.");

            return self::FAILURE;
        }
        $valor = $this->argument('valor');
        if ($valor === null) {
            $valor = $this->option('secreto') || $sensible
                ? password("Valor de {$clave}")
                : text("Valor de {$clave}", default: (string) $actual);
        }
        (new EnvWriter($path))->set([$clave => trim((string) $valor)]);
        @chmod($path, 0600);
        info("{$clave} actualizada.");
        if (app()->configurationIsCached()) {
            $this->callSilently('config:cache');
            info('Cambio aplicado (se actualizó la caché de configuración).');
        }

        return self::SUCCESS;
    }

    private function current(string $path, string $clave): ?string
    {
        if (! is_file($path) || ! preg_match('/^'.preg_quote($clave, '/').'=(.*)$/m', file_get_contents($path), $m)) {
            return null;
        }
        $v = trim($m[1]);

        return preg_match('/^"(.*)"$/s', $v, $q) ? stripcslashes($q[1]) : $v;
    }
}
