<?php

namespace App\Http\Controllers;

use App\Models\Consent;
use App\Models\Invitation;
use App\Models\OrganizationKey;
use App\Models\OrganizationKeyHolder;
use App\Models\User;
use App\Notifications\CuentaActivada;
use App\Services\DeviceTracker;
use App\Support\Audit;
use App\Support\CryptoRules;
use App\Support\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * Activación por invitación:
 *  1. GET  muestra el formulario (contraseña maestra + aceptación de la política)
 *  2. POST recibe el material criptográfico generado en el navegador y devuelve el QR de 2FA
 *  3. POST /2fa confirma el primer código → cuenta activa
 */
class ActivationController extends Controller
{
    public function show(string $token): View
    {
        $invitation = Invitation::findValid($token);
        if (! $invitation) {
            Audit::log('enlace.invalido', null, ['tipo' => 'invitación']);

            return view('auth.enlace-invalido', ['motivo' => 'La invitación no existe, ya se usó o venció. Pide una nueva al administrador.']);
        }
        $user = $invitation->user;
        $org = OrganizationKey::current();

        return view('auth.activar', [
            'user' => $user,
            'config' => [
                'token' => $token,
                'kdf_iterations' => config('boveda.kdf_iterations'),
                'create_organization_key' => $user->is_admin && ! $org,
                'org_public_key' => $org?->public_key,
                'login_url' => route('login'),
            ],
        ]);
    }

    public function store(Request $request, string $token, TwoFactor $twoFactor): JsonResponse
    {
        $invitation = Invitation::findValid($token);
        abort_unless($invitation, 410, 'La invitación ya no es válida.');
        $user = $invitation->user;
        $org = OrganizationKey::current();
        $createsOrg = $user->is_admin && ! $org;

        $data = $request->validate([
            'auth_key' => CryptoRules::authKey(),
            'kdf_salt' => CryptoRules::salt(),
            'kdf_iterations' => CryptoRules::iterations(),
            'protected_vault_key' => CryptoRules::envelope(200),
            'recovery_vault_key' => CryptoRules::envelope(200),
            'public_key' => CryptoRules::rsa(),
            'protected_private_key' => CryptoRules::envelope(4000),
            'escrow_vault_key' => CryptoRules::rsa(),
            'organization' => [$createsOrg ? 'required' : 'prohibited', 'array'],
            'organization.public_key' => $createsOrg ? CryptoRules::rsa() : ['prohibited'],
            'organization.protected_private_key' => $createsOrg ? CryptoRules::envelope(4000) : ['prohibited'],
            'acepta_politica' => ['accepted'],
            'acepta_info_recuperacion' => ['accepted'],
        ]);

        if (! $createsOrg && ! $org) {
            return response()->json(['message' => 'La organización aún no tiene llave de recuperación. El administrador debe activar su cuenta primero.'], 409);
        }

        $secret = $twoFactor->newSecret();

        DB::transaction(function () use ($user, $data, $createsOrg, &$org, $secret, $request) {
            if ($createsOrg) {
                $org = OrganizationKey::create(['public_key' => $data['organization']['public_key'], 'created_by' => $user->id]);
                OrganizationKeyHolder::create([
                    'organization_key_id' => $org->id,
                    'user_id' => $user->id,
                    'protected_private_key' => $data['organization']['protected_private_key'],
                ]);
                Audit::log('organizacion.llave_creada', $user);
            }

            $user->forceFill([
                'auth_hash' => Hash::make($data['auth_key']),
                'kdf_salt' => $data['kdf_salt'],
                'kdf_iterations' => $data['kdf_iterations'],
                'protected_vault_key' => $data['protected_vault_key'],
                'recovery_vault_key' => $data['recovery_vault_key'],
                'public_key' => $data['public_key'],
                'protected_private_key' => $data['protected_private_key'],
                'escrow_vault_key' => $data['escrow_vault_key'],
                'escrow_org_key_id' => $org->id,
                'two_factor_secret' => $secret,
                'two_factor_confirmed_at' => null,
                'two_factor_last_timestep' => null,
            ])->save();

            // Ley 21.719: registro de lo aceptado e informado, con versión de la política
            $user->consents()->delete();
            foreach ([Consent::POLITICA, Consent::INFO_RECUPERACION] as $type) {
                $user->consents()->create([
                    'type' => $type,
                    'version' => config('empresa.politica_version'),
                    'ip_address' => $request->ip(),
                    'accepted_at' => now(),
                ]);
            }
        });

        Audit::log('activacion.llaves_registradas', $user);

        return response()->json([
            'qr' => 'data:image/svg+xml;base64,'.base64_encode($twoFactor->qrSvg($user, $secret)),
            'secret' => $secret,
        ]);
    }

    public function confirm(Request $request, string $token, TwoFactor $twoFactor, DeviceTracker $devices): JsonResponse
    {
        $invitation = Invitation::findValid($token);
        abort_unless($invitation, 410, 'La invitación ya no es válida.');
        $user = $invitation->user;
        abort_unless($user->two_factor_secret && $user->auth_hash, 409, 'Primero define tu contraseña maestra.');

        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $key = 'activar-2fa:'.$invitation->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response()->json(['message' => 'Demasiados intentos. Espera unos minutos.'], 429);
        }
        if (! $twoFactor->verifyAndConsume($user, $data['code'])) {
            RateLimiter::hit($key, 600);

            return response()->json(['message' => 'El código no coincide. Revisa que la hora de tu teléfono sea automática.'], 422);
        }
        RateLimiter::clear($key);

        DB::transaction(function () use ($user, $invitation) {
            $user->forceFill([
                'status' => User::STATUS_ACTIVE,
                'two_factor_confirmed_at' => now(),
                'activated_at' => now(),
                'password_changed_at' => now(),
            ])->save();
            $invitation->forceFill(['used_at' => now()])->save();
        });

        Auth::login($user);
        $request->session()->regenerate();
        $devices->touch($user, $request);
        Audit::log('activacion.completada', $user);
        $user->notify(new CuentaActivada);

        return response()->json(['redirect' => route($user->fresh()->homeRoute())]);
    }
}
