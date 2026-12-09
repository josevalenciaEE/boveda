<?php

namespace App\Services;

use App\Models\Invitation;
use App\Models\OrganizationKey;
use App\Models\User;
use App\Notifications\InvitacionCuenta;
use App\Support\Audit;
use App\Support\DevLinks;
use App\Support\Tokens;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class InvitationService
{
    /**
     * Crea (o reutiliza) un usuario invitado y le envía el enlace de activación.
     * Devuelve la URL de activación (útil para mostrarla en consola en entornos locales).
     */
    public function invite(string $name, string $email, bool $isAdmin = false, ?User $actor = null, bool $send = true): string
    {
        $existing = User::findByEmail($email);
        if ($existing && $existing->status !== User::STATUS_INVITED) {
            throw new RuntimeException('Ya existe una cuenta activa con ese correo.');
        }

        // Los usuarios normales solo pueden activarse cuando existe la llave de la organización,
        // que crea el primer administrador al activar su cuenta.
        if (! $isAdmin && ! OrganizationKey::current()) {
            throw new RuntimeException('Primero el administrador debe activar su cuenta (crea la llave de recuperación de la organización).');
        }

        [$plain, $hash] = Tokens::make();
        $expires = now()->addHours(config('boveda.invitation_ttl_hours'));

        $user = DB::transaction(function () use ($existing, $name, $email, $isAdmin, $actor, $hash, $expires) {
            $user = $existing ?? new User;
            $user->fill(['name' => $name, 'email' => $email, 'is_admin' => $isAdmin]);
            $user->status = User::STATUS_INVITED;
            $user->save();

            Invitation::where('user_id', $user->id)->whereNull('used_at')->delete();
            Invitation::create([
                'user_id' => $user->id,
                'token_hash' => $hash,
                'created_by' => $actor?->id,
                'expires_at' => $expires,
            ]);

            Audit::log('invitacion.creada', $user, ['admin' => $isAdmin], $actor);

            return $user;
        });

        $url = url('/activar/'.$plain);
        if ($send) {
            $user->notify(new InvitacionCuenta($url, $expires));
            DevLinks::record('Invitación', $url, $email);
        }

        return $url;
    }
}
