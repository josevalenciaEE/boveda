<?php

namespace App\Http\Controllers;

use App\Models\DataList;
use App\Models\DataListAccess;
use App\Models\ItemAccess;
use App\Models\User;
use App\Models\VaultItem;
use App\Notifications\ContrasenaCambiada;
use App\Notifications\CuentaEliminada;
use App\Notifications\TransferenciaRealizada;
use App\Notifications\TransferenciaRecibida;
use App\Support\AccountGuards;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Mi perfil. Las acciones sensibles exigen la contraseña maestra actual:
 * el navegador deriva el authKey y el servidor lo compara con su hash (nunca ve la contraseña).
 */
class ProfileController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();

        return view('perfil.index', [
            'user' => $user,
            'ownedCount' => $user->ownedItems()->count(),
            'ownedListsCount' => $user->ownedLists()->count(),
            'sharedWithMeCount' => ItemAccess::where('user_id', $user->id)->count(),
            'deletionBlocker' => AccountGuards::deletionBlocker($user),
            'devices' => \App\Models\TrustedDevice::where('user_id', $user->id)->orderByDesc('created_at')->get(),
            'config' => [
                'keys_url' => route('cuenta.llaves'),
                'items_url' => route('items.index'),
                'lists_url' => route('listas.index'),
                'recipients_url' => route('items.recipients'),
                'kdf_iterations' => config('boveda.kdf_iterations'),
                'login_url' => route('login'),
            ],
        ]);
    }

    public function updateName(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $user = $request->user();
        $user->forceFill(['name' => trim($data['name'])])->save();
        Audit::log('perfil.nombre_actualizado', $user);

        return back()->with('ok', 'Tu nombre quedó actualizado.');
    }

    /** Cambio de contraseña maestra: la llave de bóveda es la misma, solo se vuelve a envolver. */
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_auth_key' => CryptoRules::authKey(),
            'auth_key' => CryptoRules::authKey(),
            'kdf_salt' => CryptoRules::salt(),
            'kdf_iterations' => CryptoRules::iterations(),
            'protected_vault_key' => CryptoRules::envelope(200),
            'recovery_vault_key' => CryptoRules::envelope(200),
        ]);
        if ($fail = $this->verifyCurrent($user, $data['current_auth_key'])) {
            return $fail;
        }
        if ($data['auth_key'] === $data['current_auth_key']) {
            return response()->json(['message' => 'La contraseña nueva debe ser distinta de la actual.'], 422);
        }

        $user->forceFill([
            'auth_hash' => Hash::make($data['auth_key']),
            'kdf_salt' => $data['kdf_salt'],
            'kdf_iterations' => $data['kdf_iterations'],
            'protected_vault_key' => $data['protected_vault_key'],
            'recovery_vault_key' => $data['recovery_vault_key'],
            'password_changed_at' => now(),
        ])->save();

        // cierra las demás sesiones abiertas; esta continúa
        AccountGuards::closeSessions($user, $request->session()->getId());
        Audit::log('perfil.contrasena_cambiada', $user);
        $user->notify(new ContrasenaCambiada($request->ip(), now()->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i'), 'desde Mi perfil'));

        return response()->json(['ok' => true]);
    }

    /**
     * Transfiere todos los productos propios a otra persona. El navegador sella la llave de cada
     * producto con la llave pública del destinatario; él la re-envuelve al abrir su bóveda.
     */
    public function transfer(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_auth_key' => CryptoRules::authKey(),
            'recipient_id' => ['required', 'integer', Rule::notIn([$user->id])],
            'items' => ['present', 'array'],
            'items.*' => CryptoRules::rsa(),
            'lists' => ['present', 'array'],
            'lists.*' => CryptoRules::rsa(),
        ]);
        if (! $data['items'] && ! $data['lists']) {
            return response()->json(['message' => 'No tienes productos ni bases de datos propias para transferir.'], 422);
        }
        if ($fail = $this->verifyCurrent($user, $data['current_auth_key'])) {
            return $fail;
        }

        $recipient = User::active()->whereNotNull('public_key')->find($data['recipient_id']);
        if (! $recipient) {
            return response()->json(['message' => 'La persona elegida no existe o su cuenta no está activa.'], 422);
        }

        $owned = VaultItem::where('owner_id', $user->id)->pluck('uuid')->sort()->values()->all();
        $sent = collect(array_keys($data['items']))->sort()->values()->all();
        $ownedLists = DataList::where('owner_id', $user->id)->pluck('uuid')->sort()->values()->all();
        $sentLists = collect(array_keys($data['lists']))->sort()->values()->all();
        if ($owned !== $sent || $ownedLists !== $sentLists) {
            return response()->json(['message' => 'Tu bóveda cambió mientras preparabas la transferencia. Inténtalo de nuevo.', 'conflict' => true], 409);
        }

        DB::transaction(function () use ($user, $recipient, $data) {
            foreach (VaultItem::where('owner_id', $user->id)->lockForUpdate()->get() as $item) {
                $item->forceFill([
                    'owner_id' => $recipient->id,
                    'owner_key' => $data['items'][$item->uuid],
                    'revision' => $item->revision + 1,
                ])->save();
                // si el destinatario ya lo tenía compartido, ahora es dueño
                ItemAccess::where('vault_item_id', $item->id)->where('user_id', $recipient->id)->delete();
            }
            foreach (DataList::where('owner_id', $user->id)->lockForUpdate()->get() as $list) {
                $list->forceFill([
                    'owner_id' => $recipient->id,
                    'owner_key' => $data['lists'][$list->uuid],
                    'revision' => $list->revision + 1,
                ])->save();
                DataListAccess::where('data_list_id', $list->id)->where('user_id', $recipient->id)->delete();
            }
        });

        $count = count($owned);
        $lists = count($ownedLists);
        Audit::log('boveda.transferida', $user, ['a' => $recipient->id, 'productos' => $count, 'listas' => $lists]);
        $recipient->notify(new TransferenciaRecibida($user->name, $count, $lists));
        $user->notify(new TransferenciaRealizada($recipient->name, $count, $lists));

        return response()->json(['count' => $count, 'lists' => $lists, 'recipient' => $recipient->name]);
    }

    /** Supresión de la propia cuenta (Ley 21.719). */
    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_auth_key' => CryptoRules::authKey(),
            'confirmacion' => ['required', 'string'],
        ]);
        if (trim($data['confirmacion']) !== 'ELIMINAR') {
            return response()->json(['message' => 'Escribe ELIMINAR (en mayúsculas) para confirmar.', 'errors' => ['confirmacion' => ['Escribe ELIMINAR para confirmar.']]], 422);
        }
        if ($fail = $this->verifyCurrent($user, $data['current_auth_key'])) {
            return $fail;
        }
        if ($reason = AccountGuards::deletionBlocker($user)) {
            return response()->json(['message' => $reason], 409);
        }

        $name = $user->name;
        $email = $user->email;
        $items = $user->ownedItems()->count();

        DB::transaction(function () use ($user, $items) {
            Audit::log('perfil.cuenta_eliminada', $user, ['productos' => $items]);
            AccountGuards::closeSessions($user);
            $user->delete();
        });

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Notification::route('mail', $email)->notify(new CuentaEliminada($name, porAdmin: false));

        return response()->json(['redirect' => route('login', ['cuenta' => 'eliminada'])]);
    }

    private function verifyCurrent(User $user, string $authKey): ?JsonResponse
    {
        $key = 'perfil-verificar:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            return response()->json(['message' => "Demasiados intentos. Espera {$minutes} minuto(s)."], 429);
        }
        if (! Hash::check($authKey, (string) $user->auth_hash)) {
            RateLimiter::hit($key, 900);
            Audit::log('perfil.contrasena_incorrecta', $user);

            return response()->json(['message' => 'La contraseña maestra actual no es correcta.'], 422);
        }
        RateLimiter::clear($key);

        return null;
    }
}
