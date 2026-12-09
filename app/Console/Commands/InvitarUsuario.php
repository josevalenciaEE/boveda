<?php

namespace App\Console\Commands;

use App\Services\InvitationService;
use Illuminate\Console\Command;
use RuntimeException;

use function Laravel\Prompts\text;

/**
 * Uso:
 *   php artisan usuarios:invitar                                   (pregunta los datos)
 *   php artisan usuarios:invitar ana@empresa.cl Ana Pérez          (el nombre puede ir sin comillas)
 *   php artisan usuarios:invitar ana@empresa.cl Ana Pérez --admin
 */
class InvitarUsuario extends Command
{
    protected $signature = 'usuarios:invitar
        {email? : Correo del usuario}
        {nombre?* : Nombre completo (con o sin comillas)}
        {--admin : Darle rol de administrador}
        {--mostrar-enlace : Muestra en consola el enlace de activación}';

    protected $description = 'Crea un usuario y le envía la invitación por correo (también sirve para reenviarla)';

    public function handle(InvitationService $invitations): int
    {
        $email = trim((string) ($this->argument('email') ?: text('Correo del usuario', required: true)));
        $nombre = trim(implode(' ', (array) $this->argument('nombre')));
        if ($nombre === '') {
            $nombre = text('Nombre completo', required: true);
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Correo inválido: {$email}. El correo va primero y luego el nombre.");

            return self::FAILURE;
        }

        try {
            $link = $invitations->invite($nombre, $email, (bool) $this->option('admin'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Invitación enviada a {$email} ({$nombre}).");
        if ($this->option('mostrar-enlace') || config('mail.default') === 'log') {
            $this->line('Enlace de activación (un solo uso): '.$link);
        }

        return self::SUCCESS;
    }
}
