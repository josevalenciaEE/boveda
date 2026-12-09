<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\InvitationService;
use App\Support\EnvWriter;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

/**
 * Deja lista una instalación para una empresa y dominio:
 * marca, datos legales (Ley 21.719), dominio, base de datos, correo y primer administrador.
 *
 * No usa subprocesos (exec/proc_open suelen estar deshabilitados en Hostinger):
 * escribe el .env y aplica la configuración en caliente para migrar e invitar en la misma ejecución.
 */
class ConfigurarEmpresa extends Command
{
    protected $signature = 'empresa:configurar
        {--solo-marca : Solo actualiza nombre, datos legales, logo y color}
        {--sin-migrar : No ejecuta las migraciones}
        {--mostrar-enlace : Muestra en consola el enlace de activación del administrador}';

    protected $description = 'Configura empresa, dominio, base de datos, correo y primer administrador';

    public function handle(InvitationService $invitations): int
    {
        $envPath = base_path('.env');
        if (! is_file($envPath)) {
            copy(base_path('.env.example'), $envPath);
            info('Se creó .env a partir de .env.example');
        }
        $env = new EnvWriter($envPath);
        $values = [];

        note('1/5 · Empresa y datos que exige la Ley 21.719 (art. 14 ter)');
        $nombre = text('Nombre de la empresa', default: (string) config('empresa.nombre'), required: true);
        $values += [
            'APP_NAME' => 'Bóveda '.$nombre,
            'EMPRESA_NOMBRE' => $nombre,
            'EMPRESA_RUT' => text('RUT', default: (string) config('empresa.rut'), required: true),
            'EMPRESA_REPRESENTANTE' => text('Representante legal', default: (string) config('empresa.representante_legal'), required: true),
            'EMPRESA_ENCARGADO_DATOS' => text('Encargado/a de protección de datos', default: (string) config('empresa.encargado_datos'), hint: 'Persona responsable de responder solicitudes de los titulares'),
            'EMPRESA_DIRECCION' => text('Domicilio postal', default: (string) config('empresa.direccion'), required: true),
            'EMPRESA_EMAIL_DATOS' => text('Correo para ejercer derechos de datos personales', default: (string) config('empresa.email_datos'), required: true, validate: fn ($v) => filter_var($v, FILTER_VALIDATE_EMAIL) ? null : 'Correo inválido'),
            'EMPRESA_UBICACION_SERVIDORES' => text('Ubicación de los servidores (para la política)', default: (string) config('empresa.ubicacion_servidores'), hint: 'Revisa en hPanel el centro de datos de tu plan (p. ej. EE.UU., Brasil, Países Bajos)'),
            'EMPRESA_COLOR' => text('Color principal (hex)', default: (string) config('empresa.color'), validate: fn ($v) => preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? null : 'Usa formato #RRGGBB'),
        ];

        $logo = text('Ruta a un logo (SVG o PNG), vacío para mantener el actual', default: '');

        if (! $this->option('solo-marca')) {
            note('2/5 · Dominio y entorno');
            $entorno = select('Entorno', ['local' => 'Local (desarrollo)', 'production' => 'Producción (Hostinger)'], default: app()->environment('production') ? 'production' : 'local');
            $url = text('URL completa', default: (string) config('app.url'), required: true, validate: fn ($v) => filter_var($v, FILTER_VALIDATE_URL) ? null : 'URL inválida');
            $prod = $entorno === 'production';
            if ($prod && ! str_starts_with($url, 'https://')) {
                warning('En producción la URL debe usar https://');

                return self::FAILURE;
            }
            if ($prod) {
                $values['BOVEDA_PUBLIC_PATH'] = text(
                    'Ruta absoluta de public_html',
                    default: (string) (config('boveda.public_path') ?: dirname(base_path()).'/public_html'),
                    hint: 'Carpeta pública del dominio en Hostinger (ver DESPLIEGUE.md)',
                    validate: fn ($v) => is_dir($v) ? null : 'La carpeta no existe',
                );
            }
            $values += [
                'APP_ENV' => $entorno,
                'APP_DEBUG' => ! $prod,
                'APP_URL' => rtrim($url, '/'),
                'SESSION_SECURE_COOKIE' => $prod,
            ];

            note('3/5 · Base de datos');
            $driver = select('Motor', ['sqlite' => 'SQLite (solo local)', 'mysql' => 'MySQL / MariaDB (Hostinger)'], default: $prod ? 'mysql' : (string) config('database.default'));
            $values['DB_CONNECTION'] = $driver;
            if ($driver === 'mysql') {
                $values += [
                    'DB_HOST' => text('Host', default: (string) env('DB_HOST', 'localhost')),
                    'DB_PORT' => text('Puerto', default: (string) env('DB_PORT', '3306')),
                    'DB_DATABASE' => text('Base de datos', default: (string) env('DB_DATABASE', ''), required: true),
                    'DB_USERNAME' => text('Usuario', default: (string) env('DB_USERNAME', ''), required: true),
                    'DB_PASSWORD' => password('Contraseña de la base de datos', required: true),
                ];
            } else {
                $file = database_path('database.sqlite');
                if (! is_file($file)) {
                    touch($file);
                }
            }

            note('4/5 · Correo (alertas, invitaciones y recuperación)');
            $mailer = select('Envío de correos', ['smtp' => 'SMTP (buzón del dominio en Hostinger)', 'log' => 'Solo registrar en storage/logs (pruebas locales)'], default: $prod ? 'smtp' : 'log');
            $values['MAIL_MAILER'] = $mailer;
            if ($mailer === 'smtp') {
                $port = text('Puerto SMTP', default: (string) env('MAIL_PORT', '465'));
                $values += [
                    'MAIL_HOST' => text('Servidor SMTP', default: (string) env('MAIL_HOST', 'smtp.hostinger.com')),
                    'MAIL_PORT' => $port,
                    'MAIL_SCHEME' => $port === '465' ? 'smtps' : 'smtp',
                    'MAIL_USERNAME' => text('Usuario SMTP (correo completo)', default: (string) env('MAIL_USERNAME', ''), required: true),
                    'MAIL_PASSWORD' => password('Contraseña SMTP', required: true),
                ];
            }
            $values['MAIL_FROM_ADDRESS'] = text('Remitente de los correos', default: (string) ($values['MAIL_USERNAME'] ?? config('mail.from.address')), required: true);
            $values['MAIL_FROM_NAME'] = $nombre;
        }

        $this->applyRuntime($values);
        if ($logo !== '') {
            $values['EMPRESA_LOGO'] = $this->copyLogo($logo);
            config(['empresa.logo' => $values['EMPRESA_LOGO']]);
        }
        $env->set($values);
        $this->ensureAppKey($env);
        info('Configuración guardada en .env');

        if ($this->option('solo-marca')) {
            return self::SUCCESS;
        }

        if (! $this->option('sin-migrar') && confirm('¿Crear o actualizar las tablas ahora?', default: true)) {
            $this->call('migrate', ['--force' => true]);
        }

        note('5/5 · Primer administrador');
        if (User::where('is_admin', true)->where('status', User::STATUS_ACTIVE)->exists()) {
            info('Ya existe un administrador activo. Para invitar usuarios: php artisan usuarios:invitar');

            return self::SUCCESS;
        }
        $adminName = text('Nombre del administrador', required: true);
        $adminEmail = text('Correo del administrador', required: true, validate: fn ($v) => filter_var($v, FILTER_VALIDATE_EMAIL) ? null : 'Correo inválido');
        $link = $invitations->invite($adminName, $adminEmail, true);

        info('Invitación enviada a '.$adminEmail.'.');
        if ($this->option('mostrar-enlace') || ($values['MAIL_MAILER'] ?? config('mail.default')) === 'log') {
            note('Enlace de activación (un solo uso): '.$link);
        }
        warning('Al activar su cuenta, el administrador crea la llave de recuperación de la organización. Recién entonces se pueden invitar usuarios.');

        return self::SUCCESS;
    }

    private function copyLogo(string $source): string
    {
        $source = trim($source, " \"'");
        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        if (! is_file($source) || ! in_array($ext, ['svg', 'png', 'jpg', 'jpeg', 'webp'], true)) {
            warning('No se encontró el logo o el formato no es válido; se mantiene el actual.');

            return (string) config('empresa.logo');
        }
        $dir = public_path('branding');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        copy($source, $dir.'/logo.'.$ext);

        return '/branding/logo.'.$ext;
    }

    /** Aplica los valores recién escritos al proceso actual (sin reiniciar). */
    private function applyRuntime(array $v): void
    {
        $map = [
            'APP_NAME' => 'app.name', 'APP_URL' => 'app.url', 'APP_ENV' => 'app.env',
            'EMPRESA_NOMBRE' => 'empresa.nombre', 'EMPRESA_RUT' => 'empresa.rut', 'EMPRESA_REPRESENTANTE' => 'empresa.representante_legal',
            'EMPRESA_ENCARGADO_DATOS' => 'empresa.encargado_datos', 'EMPRESA_DIRECCION' => 'empresa.direccion',
            'EMPRESA_EMAIL_DATOS' => 'empresa.email_datos', 'EMPRESA_UBICACION_SERVIDORES' => 'empresa.ubicacion_servidores', 'EMPRESA_COLOR' => 'empresa.color', 'EMPRESA_LOGO' => 'empresa.logo',
            'BOVEDA_PUBLIC_PATH' => 'boveda.public_path', 'DB_CONNECTION' => 'database.default',
            'DB_HOST' => 'database.connections.mysql.host', 'DB_PORT' => 'database.connections.mysql.port',
            'DB_DATABASE' => 'database.connections.mysql.database', 'DB_USERNAME' => 'database.connections.mysql.username',
            'DB_PASSWORD' => 'database.connections.mysql.password',
            'MAIL_MAILER' => 'mail.default', 'MAIL_HOST' => 'mail.mailers.smtp.host', 'MAIL_PORT' => 'mail.mailers.smtp.port',
            'MAIL_SCHEME' => 'mail.mailers.smtp.scheme', 'MAIL_USERNAME' => 'mail.mailers.smtp.username',
            'MAIL_PASSWORD' => 'mail.mailers.smtp.password', 'MAIL_FROM_ADDRESS' => 'mail.from.address', 'MAIL_FROM_NAME' => 'mail.from.name',
        ];
        foreach ($map as $envKey => $configKey) {
            if (array_key_exists($envKey, $v)) {
                config([$configKey => $v[$envKey]]);
            }
        }
        if (! empty($v['BOVEDA_PUBLIC_PATH'])) {
            app()->usePublicPath($v['BOVEDA_PUBLIC_PATH']);
        }
        if (isset($v['APP_URL'])) {
            url()->forceRootUrl($v['APP_URL']);
        }
        DB::purge();
        app()->forgetInstance('mail.manager');
        app()->forgetInstance('mailer');
        Facade::clearResolvedInstance('mail.manager');
        Facade::clearResolvedInstance('mailer');
    }

    private function ensureAppKey(EnvWriter $env): void
    {
        if (config('app.key')) {
            return;
        }
        $key = 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher')));
        $env->set(['APP_KEY' => $key]);
        config(['app.key' => $key]);
        app()->forgetInstance('encrypter');
        Facade::clearResolvedInstance('encrypter');
        warning('Se generó APP_KEY. Respáldala: sin ella no se pueden leer los correos ni los secretos de 2FA guardados.');
    }
}
