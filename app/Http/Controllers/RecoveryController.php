<?php

namespace App\Http\Controllers;

use App\Models\AccountRecovery;
use App\Models\User;
use App\Notifications\ContrasenaCambiada;
use App\Notifications\RecuperacionSolicitada;
use App\Notifications\SolicitudAyudaRecuperacion;
use App\Support\Audit;
use App\Support\CryptoRules;
use App\Support\DevLinks;
use App\Support\EmailIndex;
use App\Support\Tokens;
use App\Support\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * "Olvidé mi contraseña maestra".
 * El correo solo abre la puerta; para recuperar los datos se necesita además
 * el código de Google Authenticator y la clave de recuperación personal.
 * Sin clave de recuperación → solicitud de recuperación asistida al administrador (opción B).
 */
class RecoveryController extends Controller
{
    public function create(): View
    {
        return view('auth.recuperar-solicitar');
    }

    public function send(Request $request): View
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $key = 'recuperar:'.$request->ip().'|'.EmailIndex::hash($data['email']);

        if (! RateLimiter::tooManyAttempts($key, 3)) {
            RateLimiter::hit($key, 900);
            $user = User::findByEmail($data['email']);
            if ($user && $user->isActive()) {
                [$plain, $hash] = Tokens::make();
                $minutes = config('boveda.recovery_ttl_minutes');
                AccountRecovery::where('user_id', $user->id)->whereNull('used_at')->delete();
                AccountRecovery::create(['user_id' => $user->id, 'token_hash' => $hash, 'expires_at' => now()->addMinutes($minutes)]);
                $user->notify(new RecuperacionSolicitada(url('/recuperar/'.$plain), $minutes));
                DevLinks::record('Recuperación', url('/recuperar/'.$plain), $user->email);
                Audit::log('recuperacion.solicitada', $user);
            }
        }

        // Misma respuesta exista o no la cuenta
        return view('auth.recuperar-enviado');
    }

    public function show(string $token): View
    {
        $recovery = AccountRecovery::findValid($token);
        if (! $recovery) {
            Audit::log('enlace.invalido', null, ['tipo' => 'recuperación']);

            return view('auth.enlace-invalido', ['motivo' => 'El enlace de recuperación no existe, ya se usó o venció. Solicita uno nuevo.']);
        }

        return view('auth.recuperar', ['config' => [
            'token' => $token,
            'kdf_iterations' => config('boveda.kdf_iterations'),
            'login_url' => route('login'),
        ]]);
    }

    /** Paso 1: código de Google Authenticator → entrega la llave de bóveda envuelta con la clave de recuperación. */
    public function verify(Request $request, string $token, TwoFactor $twoFactor): JsonResponse
    {
        $recovery = AccountRecovery::findValid($token);
        abort_unless($recovery, 410, 'El enlace ya no es válido.');
        $user = $recovery->user;
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);

        $key = 'recuperar-2fa:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['message' => 'Demasiados intentos. Espera unos minutos.'], 429);
        }
        if (! $twoFactor->verifyAndConsume($user, $data['code'])) {
            RateLimiter::hit($key, 900);
            Audit::log('recuperacion.2fa_fallido', $user);

            return response()->json(['message' => 'Código incorrecto o ya utilizado.'], 422);
        }
        RateLimiter::clear($key);

        $recovery->forceFill(['verified_at' => now()])->save();
        $request->session()->put('recovery.id', $recovery->id);

        return response()->json(['recovery_vault_key' => $user->recovery_vault_key]);
    }

    /** Paso 2: el navegador abrió la bóveda con la clave de recuperación y la envuelve con la contraseña nueva. */
    public function complete(Request $request, string $token): JsonResponse
    {
        $recovery = AccountRecovery::findValid($token);
        abort_unless($recovery, 410, 'El enlace ya no es válido.');
        abort_unless(
            $recovery->verified_at && $recovery->verified_at->gt(now()->subMinutes(15)) && $request->session()->get('recovery.id') === $recovery->id,
            403,
            'Primero verifica el código de Google Authenticator.'
        );

        $data = $request->validate([
            'auth_key' => CryptoRules::authKey(),
            'kdf_salt' => CryptoRules::salt(),
            'kdf_iterations' => CryptoRules::iterations(),
            'protected_vault_key' => CryptoRules::envelope(200),
            'recovery_vault_key' => CryptoRules::envelope(200),
        ]);
        $user = $recovery->user;

        DB::transaction(function () use ($user, $data, $recovery) {
            $user->forceFill([
                'auth_hash' => Hash::make($data['auth_key']),
                'kdf_salt' => $data['kdf_salt'],
                'kdf_iterations' => $data['kdf_iterations'],
                'protected_vault_key' => $data['protected_vault_key'],
                'recovery_vault_key' => $data['recovery_vault_key'],
                'password_changed_at' => now(),
            ])->save();
            $recovery->forceFill(['used_at' => now()])->save();
            // cierra todas las sesiones abiertas de esta cuenta
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
        });

        $request->session()->forget('recovery.id');
        Audit::log('recuperacion.completada', $user, ['via' => 'clave_recuperacion']);
        $user->notify(new ContrasenaCambiada($request->ip(), now()->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i'), 'con clave de recuperación'));

        return response()->json(['redirect' => route('login')]);
    }

    /** Sin clave de recuperación: avisa a los administradores para la recuperación asistida. */
    public function help(Request $request, string $token): JsonResponse
    {
        $recovery = AccountRecovery::findValid($token);
        abort_unless($recovery, 410, 'El enlace ya no es válido.');
        $user = $recovery->user;

        $key = 'ayuda:'.$user->id;
        if (! RateLimiter::tooManyAttempts($key, 1)) {
            RateLimiter::hit($key, 3600);
            $admins = User::active()->where('is_admin', true)->get();
            Notification::send($admins, new SolicitudAyudaRecuperacion($user->id, $user->name));
            Audit::log('recuperacion.ayuda_solicitada', $user);
        }

        return response()->json(['message' => 'Avisamos al administrador. Te contactará para confirmar tu identidad antes de restaurar tu acceso.']);
    }
}
