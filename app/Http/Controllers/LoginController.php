<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\IntentosFallidos;
use App\Services\DeviceTracker;
use App\Support\Audit;
use App\Support\CryptoRules;
use App\Support\EmailIndex;
use App\Support\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * Inicio de sesión de conocimiento cero en dos pasos:
 *  1. el navegador pide la sal, deriva authKey + wrapKey y envía solo authKey
 *  2. código de Google Authenticator → recién ahí se entregan las llaves (cifradas)
 */
class LoginController extends Controller
{
    public function show(): View|RedirectResponse
    {
        return Auth::check() ? redirect()->route(Auth::user()->homeRoute()) : view('auth.login');
    }

    /** Parámetros de derivación. Para correos inexistentes devuelve una sal falsa estable. */
    public function params(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $user = User::findByEmail($data['email']);
        $real = $user && $user->isActive() && $user->kdf_salt;

        return response()->json([
            'kdf_salt' => $real ? $user->kdf_salt : EmailIndex::decoySalt($data['email']),
            'kdf_iterations' => $real ? $user->kdf_iterations : config('boveda.kdf_iterations'),
        ]);
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'auth_key' => CryptoRules::authKey(),
        ]);

        $max = config('boveda.login_max_attempts');
        $decay = config('boveda.login_decay_minutes');
        $key = 'login:'.EmailIndex::hash($data['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, $max)) {
            return $this->locked($key);
        }

        $user = User::findByEmail($data['email']);
        // se ejecuta un hash aunque el usuario no exista, para no revelar su existencia por tiempo de respuesta
        $ok = Hash::check($data['auth_key'], $user?->auth_hash ?: '$2y$12$'.str_repeat('a', 53));

        if (! $user || ! $user->auth_hash || ! $ok) {
            RateLimiter::hit($key, $decay * 60);
            Audit::log('login.fallido', $user, ['paso' => 'contraseña']);
            if (RateLimiter::attempts($key) === $max) {
                Audit::log('login.bloqueado', $user, ['paso' => 'contraseña', 'minutos' => $decay]);
                $user?->notify(new IntentosFallidos($request->ip(), $decay, 'contraseña'));
            }

            return response()->json(['message' => 'Correo o contraseña maestra incorrectos.'], 422);
        }

        if (! $user->isActive()) {
            return response()->json(['message' => 'Tu cuenta no está activa. Contacta al administrador.'], 403);
        }

        RateLimiter::clear($key);
        if (Hash::needsRehash($user->auth_hash)) {
            $user->forceFill(['auth_hash' => Hash::make($data['auth_key'])])->save();
        }

        $request->session()->put('login.pending', ['id' => $user->id, 'at' => now()->timestamp]);

        return response()->json(['next' => 'two_factor']);
    }

    public function twoFactor(Request $request, TwoFactor $twoFactor, DeviceTracker $devices): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $pending = $request->session()->get('login.pending');
        $window = config('boveda.two_factor_window_minutes') * 60;

        if (! $pending || now()->timestamp - $pending['at'] > $window || ! ($user = User::find($pending['id'])) || ! $user->isActive()) {
            $request->session()->forget('login.pending');

            return response()->json(['message' => 'El tiempo para ingresar el código expiró. Vuelve a ingresar tu contraseña.', 'restart' => true], 422);
        }

        $max = config('boveda.login_max_attempts');
        $decay = config('boveda.login_decay_minutes');
        $key = 'login-2fa:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return $this->locked($key);
        }

        if (! $twoFactor->verifyAndConsume($user, $data['code'])) {
            RateLimiter::hit($key, $decay * 60);
            Audit::log('login.fallido', $user, ['paso' => '2fa']);
            if (RateLimiter::attempts($key) === $max) {
                Audit::log('login.bloqueado', $user, ['paso' => '2fa', 'minutos' => $decay]);
                $user->notify(new IntentosFallidos($request->ip(), $decay, 'código de verificación'));
            }

            return response()->json(['message' => 'Código incorrecto o ya utilizado.'], 422);
        }

        RateLimiter::clear($key);
        $request->session()->forget('login.pending');
        Auth::login($user);
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();
        $devices->touch($user, $request);
        Audit::log('login.exitoso', $user);

        return response()->json([
            'keys' => $user->keyMaterial(),
            'redirect' => route($user->homeRoute()),
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Audit::log('logout', $request->user());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function locked(string $key): JsonResponse
    {
        $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

        return response()->json(['message' => "Demasiados intentos. Intenta nuevamente en {$minutes} minuto(s)."], 429);
    }
}
