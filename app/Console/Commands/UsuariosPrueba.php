<?php

namespace App\Console\Commands;

use App\Models\Consent;
use App\Models\OrganizationKey;
use App\Models\User;
use App\Support\Audit;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PragmaRX\Google2FA\Google2FA;

/**
 * Crea cuentas de prueba ya activadas (misma contraseña y mismo Google Authenticator para todas),
 * con llaves reales generadas por el módulo de cifrado del navegador (vía Node).
 * Pensado para entornos locales o de pruebas: en producción exige --force.
 */
class UsuariosPrueba extends Command
{
    protected $signature = 'usuarios:prueba
        {--cantidad=5 : Cuántas cuentas crear (máx. 20)}
        {--clave=Prueba-Boveda-2026! : Contraseña maestra común}
        {--dominio=prueba.cl : Dominio de los correos de prueba}
        {--eliminar : Elimina las cuentas de prueba creadas antes (y sus datos)}
        {--mostrar : Vuelve a mostrar la clave de Google Authenticator y el QR, sin crear cuentas}
        {--force : Permite ejecutarlo en producción}';

    protected $description = 'Crea (o elimina) cuentas de prueba activadas con la misma contraseña y el mismo código 2FA';

    private const NOMBRES = ['Camila Rojas', 'Diego Soto', 'Valentina Muñoz', 'Matías Pérez', 'Fernanda Díaz', 'Joaquín Vargas', 'Isidora Castro', 'Benjamín Reyes', 'Antonia Silva', 'Tomás Fuentes'];

    private const ARCHIVO = 'usuarios-prueba.json';

    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Estás en producción. Si de verdad quieres cuentas de prueba aquí, agrega --force (y elimínalas después con --eliminar).');

            return self::FAILURE;
        }

        if ($this->option('mostrar')) {
            return $this->show();
        }

        return $this->option('eliminar') ? $this->remove() : $this->create();
    }

    private function create(): int
    {
        $org = OrganizationKey::current();
        if (! $org) {
            $this->error('Primero el administrador debe activar su cuenta (crea la llave de la organización).');

            return self::FAILURE;
        }
        $count = max(1, min(20, (int) $this->option('cantidad')));
        $password = (string) $this->option('clave');
        $domain = ltrim((string) $this->option('dominio'), '@');

        $state = $this->state();
        $secret = $state['secret'] ?? (new Google2FA)->generateSecretKey(32);

        // correos libres
        $people = [];
        for ($i = 1; count($people) < $count && $i <= 200; $i++) {
            $name = self::NOMBRES[($i - 1) % count(self::NOMBRES)].($i > count(self::NOMBRES) ? ' '.$i : '');
            $email = 'prueba'.$i.'@'.$domain;
            if (! User::findByEmail($email)) {
                $people[] = [$name, $email];
            }
        }

        $this->info("Generando llaves de {$count} cuenta(s) con Node (puede tardar unos segundos)…");
        $node = Process::timeout(300)->env([
            'BOVEDA_ORG_PUBLIC_KEY' => $org->public_key,
            'BOVEDA_PRUEBA_CLAVE' => $password,
            'BOVEDA_PRUEBA_CANTIDAD' => (string) count($people),
            'BOVEDA_KDF_ITERATIONS' => (string) config('boveda.kdf_iterations'),
        ])->path(base_path())->run(['node', 'scripts/crear-usuarios-prueba.mjs']);
        if ($node->failed()) {
            $this->error('No se pudo ejecutar Node: '.trim($node->errorOutput() ?: $node->output()));
            $this->line('Verifica que "node --version" funcione en esta terminal (Node 20 o superior).');

            return self::FAILURE;
        }
        $accounts = json_decode($node->output(), true);

        $created = [];
        DB::transaction(function () use ($people, $accounts, $org, $secret, &$created) {
            foreach ($people as $n => [$name, $email]) {
                $p = $accounts[$n]['payload'];
                $user = new User(['name' => $name, 'email' => $email, 'is_admin' => false]);
                $user->forceFill([
                    'status' => User::STATUS_ACTIVE,
                    'auth_hash' => Hash::make($p['auth_key']),
                    'kdf_salt' => $p['kdf_salt'],
                    'kdf_iterations' => $p['kdf_iterations'],
                    'protected_vault_key' => $p['protected_vault_key'],
                    'recovery_vault_key' => $p['recovery_vault_key'],
                    'public_key' => $p['public_key'],
                    'protected_private_key' => $p['protected_private_key'],
                    'escrow_vault_key' => $p['escrow_vault_key'],
                    'escrow_org_key_id' => $org->id,
                    'two_factor_secret' => $secret,
                    'two_factor_confirmed_at' => now(),
                    'activated_at' => now(),
                    'password_changed_at' => now(),
                ])->save();
                foreach ([Consent::POLITICA, Consent::INFO_RECUPERACION] as $type) {
                    Consent::create(['user_id' => $user->id, 'type' => $type, 'version' => config('empresa.politica_version'), 'ip_address' => '127.0.0.1', 'accepted_at' => now()]);
                }
                Audit::log('activacion.completada', $user, ['paso' => 'cuenta de prueba (usuarios:prueba)']);
                $created[] = ['id' => $user->id, 'name' => $name, 'email' => $email, 'recovery' => $accounts[$n]['recoveryKey']];
            }
        });

        $state['secret'] = $secret;
        $state['ids'] = array_values(array_unique(array_merge($state['ids'] ?? [], array_column($created, 'id'))));
        Storage::disk('local')->put(self::ARCHIVO, json_encode($state, JSON_PRETTY_PRINT));

        $this->newLine();
        $this->table(['Nombre', 'Correo', 'Clave de recuperación'], array_map(fn ($c) => [$c['name'], $c['email'], $c['recovery']], $created));
        $this->line("Contraseña maestra de todas: <info>{$password}</info>");
        $this->twoFactorHelp($secret);
        $this->line('Para borrarlas después: php artisan usuarios:prueba --eliminar');
        $this->warn('Úsalas solo para pruebas: comparten contraseña y código 2FA.');

        return self::SUCCESS;
    }

    /** Clave y QR del Google Authenticator común (se pueden volver a ver con --mostrar). */
    private function twoFactorHelp(string $secret): void
    {
        $uri = (new Google2FA)->getQRCodeUrl(config('empresa.nombre').' (pruebas)', 'usuarios-prueba', $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(300, 2), new SvgImageBackEnd)))->writeString($uri);
        Storage::disk('local')->put('usuarios-prueba-2fa.svg', $svg);
        // página HTML que se abre con doble clic y muestra el QR grande
        Storage::disk('local')->put('usuarios-prueba-2fa.html', '<!doctype html><meta charset="utf-8"><title>2FA cuentas de prueba</title>'
            .'<body style="font-family:sans-serif;text-align:center;padding:2rem"><h1>Google Authenticator · cuentas de prueba</h1>'
            .'<p>Escanea este código una sola vez: sirve para todas las cuentas de prueba.</p>'.$svg
            .'<p>O ingresa la clave manualmente: <b style="font-family:monospace;font-size:1.2rem">'.e(trim(chunk_split($secret, 4, ' '))).'</b></p></body>');

        $this->newLine();
        $this->line('<comment>Google Authenticator</comment> (una sola entrada para todas las cuentas de prueba):');
        $this->line('  1) Abre en el navegador: <info>'.Storage::disk('local')->path('usuarios-prueba-2fa.html').'</info> y escanea el QR, o');
        $this->line('  2) En la app: "+" → "Ingresar una clave de configuración" → nombre "Pruebas", clave <info>'.trim(chunk_split($secret, 4, ' ')).'</info>, tipo "Basada en el tiempo".');
        $this->line('  Luego, al iniciar sesión con cualquier cuenta de prueba, usa el código de 6 dígitos de esa entrada.');
    }

    private function show(): int
    {
        $state = $this->state();
        if (empty($state['secret'])) {
            $this->error('No hay cuentas de prueba creadas. Ejecuta primero: php artisan usuarios:prueba');

            return self::FAILURE;
        }
        $this->table(['Nombre', 'Correo'], User::whereIn('id', $state['ids'] ?? [])->get()->map(fn ($u) => [$u->name, $u->email])->all());
        $this->twoFactorHelp($state['secret']);

        return self::SUCCESS;
    }

    private function remove(): int
    {
        $state = $this->state();
        $users = User::whereIn('id', $state['ids'] ?? [])->get();
        if ($users->isEmpty()) {
            $this->info('No hay cuentas de prueba registradas.');

            return self::SUCCESS;
        }
        $this->table(['Nombre', 'Correo'], $users->map(fn ($u) => [$u->name, $u->email])->all());
        if (! $this->confirm('¿Eliminar estas cuentas y todos sus datos (claves, agendas, tareas, bases de datos)?', true)) {
            return self::SUCCESS;
        }
        foreach ($users as $u) {
            Audit::log('usuario.eliminado', $u, ['paso' => 'cuenta de prueba (usuarios:prueba --eliminar)']);
            $u->delete();
        }
        Storage::disk('local')->delete([self::ARCHIVO, 'usuarios-prueba-2fa.svg', 'usuarios-prueba-2fa.html']);
        $this->info("Se eliminaron {$users->count()} cuenta(s) de prueba.");

        return self::SUCCESS;
    }

    private function state(): array
    {
        return json_decode(Storage::disk('local')->get(self::ARCHIVO) ?? '[]', true) ?: [];
    }
}
