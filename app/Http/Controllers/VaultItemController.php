<?php

namespace App\Http\Controllers;

use App\Models\ItemAccess;
use App\Models\User;
use App\Models\VaultItem;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * API de productos de la bóveda. El servidor solo guarda y entrega sobres cifrados:
 * nunca ve producto, usuario, contraseña, URL ni comentario.
 *
 * Permisos:
 *  - dueño: todo (editar, eliminar, compartir, revocar)
 *  - compartido "edit": puede editar el contenido (con la misma llave del registro)
 *  - compartido "view": solo lectura
 */
class VaultItemController extends Controller
{
    private const MAX_CIPHERTEXT = 120000; // comentarios de hasta 20.000 caracteres

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $own = VaultItem::where('owner_id', $user->id)
            ->with(['accesses.user:id,name,email,public_key,status'])
            ->get()
            ->map(fn (VaultItem $i) => [
                'uuid' => $i->uuid,
                'ciphertext' => $i->ciphertext,
                'owner_key' => $i->owner_key,
                'revision' => $i->revision,
                'permission' => 'owner',
                'updated_at' => $i->updated_at?->toIso8601String(),
                'shares' => $i->accesses->map(fn (ItemAccess $a) => [
                    'user_id' => $a->user_id,
                    'name' => $a->user->name,
                    'email' => $a->user->email,
                    'active' => $a->user->isActive(),
                    'public_key' => $a->user->public_key,
                    'permission' => $a->permission,
                ])->values(),
            ]);

        $shared = ItemAccess::where('user_id', $user->id)
            ->with('item.owner:id,name')
            ->get()
            ->map(fn (ItemAccess $a) => [
                'uuid' => $a->item->uuid,
                'ciphertext' => $a->item->ciphertext,
                'sealed_key' => $a->sealed_key,
                'revision' => $a->item->revision,
                'permission' => $a->permission,
                'owner_name' => $a->item->owner->name,
                'updated_at' => $a->item->updated_at?->toIso8601String(),
            ]);

        return response()->json(['items' => $own->concat($shared)->values()])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'uuid' => ['required', 'uuid', 'unique:vault_items,uuid'],
            'ciphertext' => CryptoRules::envelope(self::MAX_CIPHERTEXT),
            'owner_key' => CryptoRules::envelope(200),
        ]);

        $item = VaultItem::create($data + ['owner_id' => $request->user()->id, 'revision' => 1]);
        Audit::log('producto.creado', $request->user(), ['item' => $item->uuid]);

        return response()->json(['uuid' => $item->uuid, 'revision' => $item->revision], 201);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $item = $this->findItem($uuid);
        $user = $request->user();
        abort_unless($this->canEdit($item, $user), 403, 'No tienes permiso para editar este producto.');

        $data = $request->validate([
            'ciphertext' => CryptoRules::envelope(self::MAX_CIPHERTEXT),
            'revision' => ['required', 'integer'],
        ]);

        // Control de concurrencia: si otra persona guardó antes, no se sobrescribe a ciegas
        $updated = VaultItem::where('id', $item->id)->where('revision', $data['revision'])
            ->update(['ciphertext' => $data['ciphertext'], 'revision' => $data['revision'] + 1, 'updated_at' => now()]);
        if (! $updated) {
            return response()->json(['message' => 'Otra persona modificó este producto. Se recargó la versión más reciente.', 'conflict' => true], 409);
        }

        Audit::log('producto.editado', $user, ['item' => $item->uuid]);

        return response()->json(['revision' => $data['revision'] + 1]);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $item = $this->findItem($uuid);
        abort_unless($item->owner_id === (int) $request->user()->id, 403, 'Solo el dueño puede eliminar este producto.');

        $item->delete();
        Audit::log('producto.eliminado', $request->user(), ['item' => $uuid]);

        return response()->json(['ok' => true]);
    }

    /**
     * Tras una transferencia, la llave del dueño llega sellada (RSA). El nuevo dueño la
     * re-envuelve con su propia bóveda y la guarda aquí, una sola vez por producto.
     */
    public function normalizeKey(Request $request, string $uuid): JsonResponse
    {
        $item = $this->findItem($uuid);
        abort_unless($item->owner_id === (int) $request->user()->id, 403, 'Solo el dueño puede actualizar la llave.');
        $data = $request->validate(['owner_key' => CryptoRules::envelope(200)]);

        $item->forceFill(['owner_key' => $data['owner_key']])->save();

        return response()->json(['ok' => true]);
    }

    /** Personas con quienes se puede compartir (cuentas activas con llave pública). */
    public function recipients(Request $request): JsonResponse
    {
        // ?modulo=calendario → solo quienes tienen ese módulo asignado (con quienes tiene sentido compartir)
        $module = (string) $request->query('modulo', '');
        $list = User::active()
            ->where('id', '!=', $request->user()->id)
            ->whereNotNull('public_key')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'public_key', 'is_admin', 'modules'])
            ->filter(fn (User $u) => $module === '' || ! \App\Support\Modules::exists($module) || $u->hasModule($module))
            ->values()
            ->map(fn (User $u) => ['user_id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'public_key' => $u->public_key]);

        return response()->json(['recipients' => $list]);
    }

    /** Comparte (o cambia el permiso): la llave del registro llega sellada con la llave pública del destinatario. */
    public function share(Request $request, string $uuid): JsonResponse
    {
        $item = $this->findItem($uuid);
        $owner = $request->user();
        abort_unless($item->owner_id === (int) $owner->id, 403, 'Solo el dueño puede compartir este producto.');

        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::notIn([$owner->id])],
            'sealed_key' => CryptoRules::rsa(),
            'permission' => ['required', Rule::in(['view', 'edit'])],
        ]);
        $recipient = User::active()->whereNotNull('public_key')->find($data['user_id']);
        abort_unless($recipient, 422, 'La persona no existe o su cuenta no está activa.');
        abort_unless($recipient->hasModule('claves'), 422, 'Esa persona no tiene asignado el módulo Mis claves de aplicación.');

        ItemAccess::updateOrCreate(
            ['vault_item_id' => $item->id, 'user_id' => $recipient->id],
            ['sealed_key' => $data['sealed_key'], 'permission' => $data['permission'], 'granted_by' => $owner->id],
        );
        Audit::log('producto.compartido', $owner, ['item' => $uuid, 'con' => $recipient->id, 'permiso' => $data['permission']]);

        return response()->json(['ok' => true]);
    }

    /**
     * Revoca un acceso. El navegador del dueño rota la llave del registro y entrega:
     * el contenido recifrado, la llave nueva para sí mismo y la llave nueva sellada
     * para cada persona que conserva acceso. Así quien fue revocado no puede leer versiones futuras.
     */
    public function revoke(Request $request, string $uuid): JsonResponse
    {
        $item = $this->findItem($uuid);
        $owner = $request->user();
        abort_unless($item->owner_id === (int) $owner->id, 403, 'Solo el dueño puede quitar accesos.');

        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'ciphertext' => CryptoRules::envelope(self::MAX_CIPHERTEXT),
            'owner_key' => CryptoRules::envelope(200),
            'revision' => ['required', 'integer'],
            'shares' => ['present', 'array'],
            'shares.*' => CryptoRules::rsa(),
        ]);

        $remaining = $item->accesses()->where('user_id', '!=', $data['user_id'])->pluck('user_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $sent = collect(array_keys($data['shares']))->map(fn ($id) => (string) $id)->sort()->values()->all();
        if ($remaining !== $sent) {
            return response()->json(['message' => 'La lista de accesos cambió. Recarga e intenta de nuevo.', 'conflict' => true], 409);
        }

        $ok = DB::transaction(function () use ($item, $data) {
            $updated = VaultItem::where('id', $item->id)->where('revision', $data['revision'])->update([
                'ciphertext' => $data['ciphertext'],
                'owner_key' => $data['owner_key'],
                'revision' => $data['revision'] + 1,
                'updated_at' => now(),
            ]);
            if (! $updated) {
                return false;
            }
            ItemAccess::where('vault_item_id', $item->id)->where('user_id', $data['user_id'])->delete();
            foreach ($data['shares'] as $userId => $sealed) {
                ItemAccess::where('vault_item_id', $item->id)->where('user_id', $userId)->update(['sealed_key' => $sealed]);
            }

            return true;
        });

        if (! $ok) {
            return response()->json(['message' => 'El producto cambió mientras tanto. Recarga e intenta de nuevo.', 'conflict' => true], 409);
        }

        Audit::log('producto.acceso_revocado', $owner, ['item' => $uuid, 'a' => (int) $data['user_id']]);

        return response()->json(['revision' => $data['revision'] + 1]);
    }

    private function findItem(string $uuid): VaultItem
    {
        $item = VaultItem::where('uuid', $uuid)->first();
        abort_unless($item, 404, 'El producto no existe.');
        $user = request()->user();
        // Sin acceso se responde 404 para no revelar que existe
        abort_unless($item->owner_id === (int) $user->id || $item->accesses()->where('user_id', $user->id)->exists(), 404, 'El producto no existe.');

        return $item;
    }

    private function canEdit(VaultItem $item, User $user): bool
    {
        return $item->owner_id === (int) $user->id
            || $item->accesses()->where('user_id', $user->id)->where('permission', 'edit')->exists();
    }
}
