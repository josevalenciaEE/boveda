<?php

namespace App\Services;

use App\Models\KnownDevice;
use App\Models\User;
use App\Notifications\NuevoInicioSesion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Reconoce el navegador con una cookie aleatoria de larga duración (no es huella del equipo).
 * Si el navegador es nuevo para el usuario, envía un correo de alerta.
 */
class DeviceTracker
{
    public const COOKIE = 'bv_dispositivo';

    public function touch(User $user, Request $request): void
    {
        $token = $request->cookie(self::COOKIE);
        if (! is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(24));
        }
        Cookie::queue(self::COOKIE, $token, 60 * 24 * 400, null, null, null, true, false, 'Strict');

        $hash = hash('sha256', $user->id.'|'.$token);
        $device = KnownDevice::where('user_id', $user->id)->where('device_hash', $hash)->first();
        $agent = mb_substr((string) $request->userAgent(), 0, 255);

        if (! $device) {
            $isFirst = ! KnownDevice::where('user_id', $user->id)->exists();
            KnownDevice::create([
                'user_id' => $user->id,
                'device_hash' => $hash,
                'ip_address' => $request->ip(),
                'user_agent' => $agent,
                'last_seen_at' => now(),
            ]);
            // El primer dispositivo es el de activación: no se alerta.
            if (! $isFirst) {
                \App\Support\Audit::log('dispositivo.nuevo', $user, ['navegador' => \App\Support\AuditEvents::device($agent)]);
                $user->notify(new NuevoInicioSesion($request->ip(), $agent, now()->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i')));
            }

            return;
        }

        $device->forceFill(['ip_address' => $request->ip(), 'user_agent' => $agent, 'last_seen_at' => now()])->save();
    }
}
