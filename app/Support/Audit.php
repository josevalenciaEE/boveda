<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use Throwable;

/** Bitácora de eventos. Nunca registrar contenido de la bóveda ni secretos. */
final class Audit
{
    public static function log(string $event, ?User $user = null, array $meta = [], ?User $actor = null): void
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        AuditLog::create([
            'user_id' => $user?->id,
            'actor_id' => $actor?->id,
            'user_label' => $user ? self::label($user) : null,
            'actor_label' => $actor ? self::label($actor) : null,
            'event' => $event,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'route' => $request ? mb_substr($request->method().' '.$request->path(), 0, 120) : null,
            'meta' => $meta ?: null,
            'created_at' => now(),
        ]);
    }

    /** Versión que nunca interrumpe la petición (para el manejador de errores). */
    public static function quiet(string $event, ?User $user = null, array $meta = []): void
    {
        try {
            self::log($event, $user, $meta);
        } catch (Throwable) {
            // la bitácora no debe convertir un error controlado en uno no controlado
        }
    }

    private static function label(User $user): string
    {
        try {
            return mb_substr($user->name.' <'.$user->email.'>', 0, 160);
        } catch (Throwable) {
            return mb_substr((string) $user->name, 0, 160);
        }
    }
}
