<?php

namespace App\Console\Commands;

use App\Http\Controllers\AcademiaController;
use App\Models\AcademiaInbox;
use App\Models\User;
use App\Support\EnvWriter;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

/**
 * Conexión con la Academia Efecto Educativo (config/academia.php).
 * Sin opciones: muestra el estado. --responsable=correo: quién recibe e incorpora los datos.
 * --token: crea (o renueva) la llave de conexión que se pega en el config.php de la Academia.
 */
class ConexionAcademia extends Command
{
    protected $signature = 'academia:conexion {--responsable= : Correo de la cuenta que incorpora los datos (necesita el módulo Bases de datos)}
        {--token : Crea (o renueva) la llave de conexión}';

    protected $description = 'Configura la recepción de datos desde la Academia Efecto Educativo';

    public function handle(): int
    {
        $env = new EnvWriter(base_path('.env'));
        if ($correo = $this->option('responsable')) {
            $u = User::findByEmail(mb_strtolower(trim($correo)));   // el correo está cifrado: se busca por su huella
            if (! $u || ! $u->isActive() || ! $u->public_key) {
                warning('No hay una cuenta activa con ese correo (debe haber activado su cuenta en la Bóveda).');

                return self::FAILURE;
            }
            if (! $u->hasModule('listas')) {
                warning("{$u->name} no tiene el módulo Bases de datos. Asígnaselo en Administración → Asignar módulos y vuelve a intentarlo.");

                return self::FAILURE;
            }
            $env->set(['ACADEMIA_RESPONSABLE' => mb_strtolower($u->email)]);
            config(['academia.responsable' => mb_strtolower($u->email)]);
            info("Responsable: {$u->name} <{$u->email}>. Los cambios nuevos se cifrarán para esta cuenta.");
        }

        if ($this->option('token')) {
            if (config('academia.token') && ! confirm('Ya existe una llave. ¿Crear otra? La anterior deja de funcionar de inmediato.', default: false)) {
                return self::SUCCESS;
            }
            $token = 'bvd_'.bin2hex(random_bytes(24));
            $env->set(['ACADEMIA_TOKEN_HASH' => hash('sha256', $token)]);
            config(['academia.token' => hash('sha256', $token)]);
            info('Llave creada. Cópiala ahora en el config.php de la Academia: no se vuelve a mostrar (solo se guarda su huella).');
            $this->line("  'boveda' => [");
            $this->line("      'url' => '".rtrim(config('app.url'), '/')."/api/academia',");
            $this->line("      'token' => '{$token}',");
            $this->line('  ],');
        }

        $r = AcademiaController::responsable();
        $this->newLine();
        $this->line('Dirección:    '.rtrim(config('app.url'), '/').'/api/academia');
        $this->line('Llave:        '.(strlen(config('academia.token')) === 64 ? 'configurada' : 'falta (usa --token)'));
        $this->line('Responsable:  '.($r ? "{$r->name} <{$r->email}>" : (config('academia.responsable') ? config('academia.responsable').' (no válida: revisa que esté activa y tenga Bases de datos)' : 'falta (usa --responsable=correo)')));
        $this->line('Pendientes:   '.AcademiaInbox::count().' cambios esperan que la responsable abra Bases de datos');
        if (app()->configurationIsCached()) {
            $this->callSilently('config:cache');
        }

        return self::SUCCESS;
    }
}
