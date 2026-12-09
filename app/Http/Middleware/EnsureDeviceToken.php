<?php

namespace App\Http\Middleware;

use App\Models\TrustedDevice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica la sincronización sin conexión con el token del dispositivo vinculado (Authorization: Bearer).
 * No usa la sesión: la sesión del navegador puede haber vencido mientras el teléfono estuvo sin señal.
 */
class EnsureDeviceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $device = $token !== '' ? TrustedDevice::where('token_hash', TrustedDevice::hashToken($token))->with('user')->first() : null;
        $user = $device?->user;

        if (! $device || ! $device->isValid() || ! $user?->isActive() || ! $user->hasModule('calendario')) {
            return response()->json(['message' => 'El dispositivo no está vinculado, su vinculación venció o la cuenta no tiene acceso al Calendario.'], 401);
        }

        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('device', $device);

        return $next($request);
    }
}
