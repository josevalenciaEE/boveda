<?php

namespace App\Http\Controllers;

use App\Models\TrustedDevice;
use App\Support\Audit;
use App\Support\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Dispositivos de confianza para trabajar sin conexión. Vincular exige un código de Google Authenticator;
 * el token sirve 30 días y se puede revocar desde Mi perfil.
 */
class DeviceController extends Controller
{
    public function store(Request $request, TwoFactor $twoFactor): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'code' => ['required', 'string', 'max:10'],
        ]);
        if (! $twoFactor->verifyAndConsume($user, $data['code'])) {
            Audit::log('perfil.contrasena_incorrecta', $user, ['paso' => 'código 2FA al vincular dispositivo']);

            return response()->json(['message' => 'El código de Google Authenticator no es correcto o ya se usó.', 'errors' => ['code' => ['Código incorrecto.']]], 422);
        }

        $token = Str::random(64);
        $device = TrustedDevice::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'name' => trim($data['name']),
            'token_hash' => TrustedDevice::hashToken($token),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            'expires_at' => now()->addDays(TrustedDevice::DAYS),
        ]);
        Audit::log('sync.dispositivo_vinculado', $user, ['dispositivo' => $device->name]);

        // el token se muestra una sola vez; el servidor solo guarda su huella
        return response()->json([
            'token' => $token,
            'device' => ['uuid' => $device->uuid, 'name' => $device->name, 'expires_at' => $device->expires_at->toIso8601String()],
            'user_id' => $user->id,
        ], 201);
    }

    /** Desde Mi perfil: revoca un dispositivo (por ejemplo, un teléfono perdido). */
    public function destroy(Request $request, string $uuid): RedirectResponse
    {
        $device = TrustedDevice::where('uuid', $uuid)->where('user_id', $request->user()->id)->firstOrFail();
        $device->delete();
        Audit::log('sync.dispositivo_revocado', $request->user(), ['dispositivo' => $device->name]);

        return back()->with('ok', "Se desvinculó «{$device->name}». Sus datos locales se borrarán la próxima vez que intente sincronizar.");
    }
}
