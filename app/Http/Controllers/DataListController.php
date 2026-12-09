<?php

namespace App\Http\Controllers;

use App\Models\DataList;
use App\Models\DataListAccess;
use App\Models\DataRecord;
use App\Models\SalesLead;
use App\Models\User;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Bases de datos internas. Solo el dueño y las personas con quienes la comparte pueden
 * obtener los sobres cifrados; nadie más, ni el administrador, puede leerlos.
 *
 * Permisos: dueño (todo) · "edit" (agregar, editar y eliminar registros; editar campos) · "view" (leer y exportar).
 */
class DataListController extends Controller
{
    private const MAX_META = 60000;
    private const MAX_RECORD = 24000;
    private const BATCH = 500;

    public function page(): View
    {
        return view('listas.index', ['config' => [
            'keys_url' => route('cuenta.llaves'),
            'recipients_url' => route('items.recipients', ['modulo' => 'listas']),
            'auto_lock_minutes' => config('boveda.auto_lock_minutes'),
            'max_records' => DataList::MAX_RECORDS,
            'batch' => self::BATCH,
            'solicitudes_url' => route('solicitudes.index'),
            // Integración con la Academia: solo la responsable recibe e incorpora sus cambios
            'academia' => \App\Http\Controllers\AcademiaController::responsable()?->id === request()->user()->id ? [
                'pendientes_url' => route('academia.pendientes'),
                'procesados_url' => route('academia.procesados'),
            ] : null,
            'user_id' => request()->user()->id,
            'user_name' => request()->user()->name,
            'is_admin' => (bool) request()->user()->is_admin,
            'tipos_solicitud' => \App\Models\DataRequest::TIPOS,
            'canales_solicitud' => \App\Models\DataRequest::CANALES,
            'empresa' => [
                'nombre' => config('empresa.nombre'),
                'rut' => config('empresa.rut'),
                'direccion' => config('empresa.direccion'),
                'encargado' => config('empresa.encargado_datos'),
                'email' => config('empresa.email_datos'),
            ],
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $own = DataList::where('owner_id', $user->id)->with('accesses.user:id,name,email,public_key,status')->get()
            ->map(fn (DataList $l) => $this->listPayload($l) + [
                'owner_key' => $l->owner_key,
                'permission' => 'owner',
                'shares' => $l->accesses->map(fn (DataListAccess $a) => [
                    'user_id' => $a->user_id,
                    'name' => $a->user->name,
                    'email' => $a->user->email,
                    'active' => $a->user->isActive(),
                    'public_key' => $a->user->public_key,
                    'permission' => $a->permission,
                ])->values(),
            ]);

        $shared = DataListAccess::where('user_id', $user->id)->with('list.owner:id,name')->get()
            ->map(fn (DataListAccess $a) => $this->listPayload($a->list) + [
                'sealed_key' => $a->sealed_key,
                'permission' => $a->permission,
                'owner_name' => $a->list->owner->name,
            ]);

        return response()->json(['lists' => $own->concat($shared)->values()])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'uuid' => ['required', 'uuid', 'unique:data_lists,uuid'],
            'meta_ciphertext' => CryptoRules::envelope(self::MAX_META),
            'owner_key' => CryptoRules::envelope(200),
        ]);
        $list = DataList::create($data + ['owner_id' => $request->user()->id]);
        Audit::log('lista.creada', $request->user(), ['lista' => $list->uuid]);

        return response()->json(['uuid' => $list->uuid, 'revision' => 1], 201);
    }

    /** Actualiza la ficha de la lista (nombre, finalidad, campos). Control de versión optimista. */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $list = $this->find($uuid, 'edit');
        $data = $request->validate([
            'meta_ciphertext' => CryptoRules::envelope(self::MAX_META),
            'revision' => ['required', 'integer'],
        ]);
        $ok = DataList::where('id', $list->id)->where('revision', $data['revision'])
            ->update(['meta_ciphertext' => $data['meta_ciphertext'], 'revision' => $data['revision'] + 1, 'updated_at' => now()]);
        if (! $ok) {
            return response()->json(['message' => 'Otra persona modificó esta lista. Se recargó la versión más reciente.', 'conflict' => true], 409);
        }
        Audit::log('lista.editada', $request->user(), ['lista' => $uuid]);

        return response()->json(['revision' => $data['revision'] + 1]);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $list = $this->find($uuid, 'owner');
        $count = $list->record_count;
        abort_if($list->kind === 'leads' && $count > 0, 422, 'Esta es tu base Leads del módulo Ventas. Pide a un supervisor que reasigne o elimine los prospectos antes de borrarla.');
        $list->delete();
        Audit::log('lista.eliminada', $request->user(), ['lista' => $uuid, 'registros' => $count]);

        return response()->json(['ok' => true]);
    }

    /** Tras una transferencia, el nuevo dueño re-envuelve la llave con su bóveda. */
    public function normalizeKey(Request $request, string $uuid): JsonResponse
    {
        $list = $this->find($uuid, 'owner');
        $data = $request->validate(['owner_key' => CryptoRules::envelope(200)]);
        $list->forceFill(['owner_key' => $data['owner_key']])->save();

        return response()->json(['ok' => true]);
    }

    /* ───────── registros ───────── */

    public function records(Request $request, string $uuid): JsonResponse
    {
        $list = $this->find($uuid, 'view');
        $rows = DataRecord::where('data_list_id', $list->id)->orderBy('id')
            ->get(['uuid', 'ciphertext', 'updated_at'])
            ->map(fn ($r) => ['uuid' => $r->uuid, 'ciphertext' => $r->ciphertext, 'updated_at' => $r->updated_at?->toIso8601String()]);

        return response()->json(['records' => $rows])->header('Cache-Control', 'no-store');
    }

    /** Crea o actualiza registros en lote (formulario, pegado o importación). */
    public function upsertRecords(Request $request, string $uuid): JsonResponse
    {
        $list = $this->find($uuid, 'edit');
        $data = $request->validate([
            'records' => ['required', 'array', 'min:1', 'max:'.self::BATCH],
            'records.*.uuid' => ['required', 'uuid'],
            'records.*.ciphertext' => CryptoRules::envelope(self::MAX_RECORD),
            'origen' => ['nullable', Rule::in(['formulario', 'pegado', 'archivo', 'edicion', 'movimiento', 'derechos', 'academia'])],
            'solicitud' => ['nullable', 'string', 'max:20', 'exists:data_requests,folio'],
        ]);

        $uuids = array_column($data['records'], 'uuid');
        $existing = DataRecord::whereIn('uuid', $uuids)->get(['id', 'uuid', 'data_list_id'])->keyBy('uuid');
        if ($existing->contains(fn ($r) => $r->data_list_id !== $list->id)) {
            return response()->json(['message' => 'Uno de los registros pertenece a otra lista.'], 422);
        }
        $new = count($uuids) - $existing->count();
        if ($list->record_count + $new > DataList::MAX_RECORDS) {
            return response()->json(['message' => 'La lista superaría el máximo de '.number_format(DataList::MAX_RECORDS, 0, ',', '.').' registros. Crea otra lista para el resto.'], 422);
        }

        DB::transaction(function () use ($data, $existing, $list, $new) {
            $now = now();
            $insert = [];
            foreach ($data['records'] as $r) {
                if ($existing->has($r['uuid'])) {
                    DataRecord::where('id', $existing[$r['uuid']]->id)->update(['ciphertext' => $r['ciphertext'], 'updated_at' => $now]);
                } else {
                    $insert[] = ['uuid' => $r['uuid'], 'data_list_id' => $list->id, 'ciphertext' => $r['ciphertext'], 'created_at' => $now, 'updated_at' => $now];
                }
            }
            foreach (array_chunk($insert, 100) as $chunk) {
                DataRecord::insert($chunk);
            }
            $list->forceFill(['record_count' => $list->record_count + $new, 'updated_at' => $now])->save();
        });

        Audit::log('registros.guardados', $request->user(), [
            'lista' => $uuid, 'nuevos' => $new, 'actualizados' => $existing->count(), 'origen' => $data['origen'] ?? 'formulario',
        ] + (isset($data['solicitud']) ? ['folio' => $data['solicitud']] : []));

        return response()->json(['created' => $new, 'updated' => $existing->count(), 'total' => $list->record_count]);
    }

    public function deleteRecords(Request $request, string $uuid): JsonResponse
    {
        $list = $this->find($uuid, 'edit');
        $data = $request->validate([
            'uuids' => ['required', 'array', 'min:1', 'max:'.DataList::MAX_RECORDS],
            'uuids.*' => ['required', 'uuid'],
            'solicitud' => ['nullable', 'string', 'max:20', 'exists:data_requests,folio'],
        ]);
        $deleted = 0;
        DB::transaction(function () use ($data, $list, &$deleted) {
            foreach (array_chunk($data['uuids'], 500) as $chunk) {
                $deleted += DataRecord::where('data_list_id', $list->id)->whereIn('uuid', $chunk)->delete();
                // base Leads: el prospecto deja de existir también en el embudo de Ventas (p. ej. supresión del titular)
                SalesLead::where('data_list_id', $list->id)->whereIn('uuid', $chunk)->delete();
            }
            $list->forceFill(['record_count' => max(0, $list->record_count - $deleted), 'updated_at' => now()])->save();
        });
        Audit::log('registros.eliminados', $request->user(), ['lista' => $uuid, 'cantidad' => $deleted] + (isset($data['solicitud']) ? ['folio' => $data['solicitud']] : []));

        return response()->json(['deleted' => $deleted, 'total' => $list->record_count]);
    }

    /** La exportación ocurre en el navegador; aquí solo queda constancia de quién extrajo datos. */
    public function exported(Request $request, string $uuid): JsonResponse
    {
        $this->find($uuid, 'view');
        $data = $request->validate([
            'formato' => ['required', Rule::in(['csv', 'txt', 'pdf'])],
            'cantidad' => ['required', 'integer', 'min:0'],
            'solicitud' => ['nullable', 'string', 'max:20', 'exists:data_requests,folio'],
        ]);
        Audit::log('lista.exportada', $request->user(), ['lista' => $uuid, 'formato' => $data['formato'], 'registros' => $data['cantidad']]
            + (isset($data['solicitud']) ? ['folio' => $data['solicitud']] : []));

        return response()->json(['ok' => true]);
    }

    /* ───────── compartir ───────── */

    public function share(Request $request, string $uuid): JsonResponse
    {
        $list = $this->find($uuid, 'owner');
        $owner = $request->user();
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::notIn([$owner->id])],
            'sealed_key' => CryptoRules::rsa(),
            'permission' => ['required', Rule::in(['view', 'edit'])],
        ]);
        $recipient = User::active()->whereNotNull('public_key')->find($data['user_id']);
        abort_unless($recipient, 422, 'La persona no existe o su cuenta no está activa.');
        abort_unless($recipient->hasModule('listas'), 422, 'Esa persona no tiene asignado el módulo Bases de datos.');
        abort_if($list->kind === 'leads' && ! $recipient->isSalesSupervisor(), 422, 'Las bases Leads de Ventas solo se comparten con supervisores, y eso ocurre automáticamente.');

        DataListAccess::updateOrCreate(
            ['data_list_id' => $list->id, 'user_id' => $recipient->id],
            ['sealed_key' => $data['sealed_key'], 'permission' => $data['permission'], 'granted_by' => $owner->id],
        );
        Audit::log('lista.compartida', $owner, ['lista' => $uuid, 'con' => $recipient->id, 'permiso' => $data['permission']]);

        return response()->json(['ok' => true]);
    }

    /**
     * Quita el acceso. A diferencia de los productos, no se rota la llave (re-cifrar miles de registros
     * sería lento): el servidor deja de entregarle los datos de inmediato. Ver SEGURIDAD.md.
     */
    public function revoke(Request $request, string $uuid): JsonResponse
    {
        $list = $this->find($uuid, 'owner');
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        abort_if($list->kind === 'leads' && User::find($data['user_id'])?->isSalesSupervisor(), 422, 'Los supervisores de Ventas ven todas las bases Leads. Para quitar el acceso, cambia su rol en Asignar módulos.');
        DataListAccess::where('data_list_id', $list->id)->where('user_id', $data['user_id'])->delete();
        Audit::log('lista.acceso_revocado', $request->user(), ['lista' => $uuid, 'a' => (int) $data['user_id']]);

        return response()->json(['ok' => true]);
    }

    /* ───────── apoyo ───────── */

    private function listPayload(DataList $l): array
    {
        return [
            'uuid' => $l->uuid,
            'meta_ciphertext' => $l->meta_ciphertext,
            'revision' => $l->revision,
            'record_count' => $l->record_count,
            'kind' => $l->kind,
            'updated_at' => $l->updated_at?->toIso8601String(),
        ];
    }

    /** $need: view | edit | owner. Sin acceso se responde 404 para no revelar que existe. */
    private function find(string $uuid, string $need): DataList
    {
        $list = DataList::where('uuid', $uuid)->first();
        $user = request()->user();
        abort_unless($list, 404, 'La lista no existe.');

        if ($list->owner_id === (int) $user->id) {
            return $list;
        }
        $access = DataListAccess::where('data_list_id', $list->id)->where('user_id', $user->id)->first();
        abort_unless($access, 404, 'La lista no existe.');
        abort_if($need === 'owner', 403, 'Solo el dueño de la lista puede hacer esto.');
        abort_if($need === 'edit' && $access->permission !== 'edit', 403, 'Tienes acceso de solo lectura a esta lista.');

        return $list;
    }
}
