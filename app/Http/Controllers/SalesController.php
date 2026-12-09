<?php

namespace App\Http\Controllers;

use App\Models\DataList;
use App\Models\DataListAccess;
use App\Models\DataRecord;
use App\Models\OrganizationKey;
use App\Models\SalesInbox;
use App\Models\SalesLead;
use App\Models\User;
use App\Notifications\AvisoProspecto;
use App\Notifications\ProspectosReasignados;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Módulo Ventas. Cada vendedor tiene una base "Leads" (data_lists.kind = leads) cifrada en su navegador y
 * sellada para todos los supervisores y para la llave de la organización. Aquí solo se guardan los
 * metadatos operativos (sales_leads) y se mueven sobres cifrados: el servidor no lee nombres ni notas.
 *
 *  - Vendedor: ve y edita sus prospectos.
 *  - Supervisor: ve y edita los de todos, crea prospectos para cualquiera y reasigna.
 *  - Administrador custodio de la llave de la organización: reasigna aunque no sea supervisor (D3).
 */
class SalesController extends Controller
{
    protected const MAX_META = 60000;
    protected const MAX_RECORD = 24000;

    public function page(Request $request): View
    {
        $me = $request->user();

        return view('ventas.index', ['config' => [
            'keys_url' => route('cuenta.llaves'),
            'state_url' => route('ventas.state'),
            'calendar_url' => $me->hasModule('calendario') ? route('calendario.state') : null,
            'auto_lock_minutes' => config('boveda.auto_lock_minutes'),
            'user_id' => $me->id,
            'user_name' => $me->name,
            'rol' => $me->salesRole(),
            'custodio' => $me->is_admin && $me->holdsOrganizationKey(),
            'etapas' => config('ventas.etapas'),
            'temperaturas' => config('ventas.temperaturas'),
            'origenes' => config('ventas.origenes'),
            'motivos_perdida' => config('ventas.motivos_perdida'),
            'canales_contacto' => config('ventas.canales_contacto'),
            'monedas' => config('ventas.monedas'),
            'moneda_defecto' => config('ventas.moneda_defecto'),
            'paises' => config('ventas.paises'),
            'seguimiento_dias' => config('ventas.seguimiento_dias'),
            'nombre_base' => config('ventas.nombre_base'),
            'campos' => config('ventas.campos'),
            'impuestos' => config('ventas.impuestos'),
            'cotizacion' => config('ventas.cotizacion'),
            'max_reasignacion' => config('ventas.max_reasignacion'),
            'seguimientos' => [
                'tipos' => array_map(fn ($t) => $t['nombre'], config('ventas.seguimientos.tipos', [])),
                'hora' => sprintf('%02d:00', (int) config('ventas.seguimientos.hora', 11)),
            ],
            'empresa' => config('empresa.nombre'),
        ]]);
    }

    /** Estado del módulo para esta persona: bases que puede abrir, prospectos, equipo y sellos pendientes. */
    public function state(Request $request): JsonResponse
    {
        $me = $request->user();
        $team = $this->team();
        $lists = $this->visibleLists($me)->load(['owner:id,name', 'accesses']);
        $supervisors = $team->where('rol', 'supervisor')->where('active', true)->whereNotNull('public_key');

        $bases = $lists->map(function (DataList $l) use ($me) {
            $access = $l->accesses->firstWhere('user_id', $me->id);

            return [
                'uuid' => $l->uuid,
                'owner_id' => $l->owner_id,
                'owner_name' => $l->owner->name,
                'meta_ciphertext' => $l->meta_ciphertext,
                'revision' => $l->revision,
                'record_count' => $l->record_count,
                'permission' => $l->owner_id === $me->id ? 'owner' : ($access ? $access->permission : null),
                'owner_key' => $l->owner_id === $me->id ? $l->owner_key : null,
                'sealed_key' => $access?->sealed_key,
                'org_sealed' => $l->org_key !== null,
            ];
        })->values();

        // Sellos pendientes que este navegador puede completar: supervisores nuevos sin acceso a una base que yo sí abro
        $pending = [];
        foreach ($lists as $l) {
            $canOpen = $l->owner_id === $me->id || $l->accesses->contains('user_id', $me->id);
            if (! $canOpen) {
                continue;
            }
            $missing = $supervisors->reject(fn ($s) => $s['id'] === $l->owner_id || $l->accesses->contains('user_id', $s['id']));
            foreach ($missing as $s) {
                $pending[] = ['base' => $l->uuid, 'user_id' => $s['id'], 'public_key' => $s['public_key']];
            }
            if ($l->org_key === null && ($org = OrganizationKey::current())) {
                $pending[] = ['base' => $l->uuid, 'org' => true, 'public_key' => $org->public_key];
            }
        }

        return response()->json([
            'rol' => $me->salesRole(),
            'mi_base' => $lists->firstWhere('owner_id', $me->id)?->uuid,
            'bases' => $bases,
            'leads' => SalesLead::whereIn('data_list_id', $lists->pluck('id'))->with('list:id,uuid,owner_id')->get()->map->payload()->values(),
            'equipo' => $team->values(),
            'supervisores' => $supervisors->map(fn ($s) => ['id' => $s['id'], 'public_key' => $s['public_key']])->values(),
            'org_public_key' => OrganizationKey::current()?->public_key,
            'pendientes' => $pending,
            'bandeja' => $me->isSalesSupervisor() ? $this->inboxFor($me, $supervisors) : null,
            'seguimientos' => \App\Models\SalesFollowup::whereHas('lead', fn ($q) => $q->whereIn('data_list_id', $lists->pluck('id')))
                ->where(fn ($q) => $q->where('estado', 'pendiente')->orWhere('updated_at', '>=', now()->subDays(60)))
                ->with(['lead.list:id,owner_id', 'quote:id,uuid,folio'])->orderByDesc('programado_para')->limit(500)->get()->map->payload()->values(),
            'seguimientos_activos' => \App\Models\SalesTemplate::whereNull('user_id')->where('activo', true)->pluck('tipo')->values(),
            'avisos' => ['resumen' => (bool) ($me->sales_digest ?? true), 'inmediatos' => (bool) ($me->sales_alerts ?? true)],
            // Lista de exclusión (Ley 21.719): quien pidió supresión u oposición no debe volver a cargarse como prospecto
            'exclusiones' => \App\Models\DataRequest::whereIn('tipo', \App\Models\DataRequest::EXCLUYEN)->get()
                ->map(fn ($r) => ['folio' => $r->folio, 'tipo' => $r->tipo, 'titular' => $r->titular])->values(),
        ])->header('Cache-Control', 'no-store');
    }

    /** Primera entrada al módulo: el navegador crea la base "Leads" ya sellada para supervisores y organización. */
    public function createBase(Request $request): JsonResponse
    {
        $me = $request->user();
        if ($existing = DataList::where('owner_id', $me->id)->where('kind', 'leads')->first()) {
            return response()->json(['uuid' => $existing->uuid, 'message' => 'Ya tienes una base Leads.'], 409);
        }
        $org = OrganizationKey::current();
        $data = $request->validate([
            'uuid' => ['required', 'uuid', 'unique:data_lists,uuid'],
            'meta_ciphertext' => CryptoRules::envelope(self::MAX_META),
            'owner_key' => CryptoRules::envelope(200),
            'org_key' => $org ? CryptoRules::rsa() : ['nullable'],
            'accesos' => ['present', 'array'],
            'accesos.*' => CryptoRules::rsa(),
        ]);

        $expected = $this->team()->where('rol', 'supervisor')->where('active', true)->whereNotNull('public_key')
            ->pluck('id')->reject(fn ($id) => $id === $me->id)->sort()->values()->all();
        $sent = collect(array_keys($data['accesos']))->map(fn ($id) => (int) $id)->sort()->values()->all();
        if ($expected !== $sent) {
            return response()->json(['message' => 'Cambió la lista de supervisores mientras se creaba la base. Vuelve a intentarlo.', 'retry' => true], 409);
        }

        $list = DB::transaction(function () use ($data, $me, $org) {
            $list = DataList::create([
                'uuid' => $data['uuid'], 'owner_id' => $me->id, 'meta_ciphertext' => $data['meta_ciphertext'], 'owner_key' => $data['owner_key'],
            ]);
            $list->forceFill(['kind' => 'leads', 'org_key' => $org ? $data['org_key'] : null])->save();
            foreach ($data['accesos'] as $userId => $sealed) {
                DataListAccess::create(['data_list_id' => $list->id, 'user_id' => (int) $userId, 'sealed_key' => $sealed, 'permission' => 'edit', 'granted_by' => $me->id]);
            }

            return $list;
        });
        Audit::log('ventas.base_creada', $me, ['lista' => $list->uuid, 'supervisores' => count($data['accesos'])]);

        return response()->json(['uuid' => $list->uuid], 201);
    }

    /** Completa sellos pendientes: supervisores nombrados después de crear la base, o la llave de la organización. */
    public function seal(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $list = $this->leadsList($uuid);
        abort_unless($this->canOpen($me, $list), 404, 'La base no existe.');
        $data = $request->validate([
            'accesos' => ['present', 'array'],
            'accesos.*' => CryptoRules::rsa(),
            'org_key' => ['nullable', ...array_slice(CryptoRules::rsa(), 1)],
        ]);

        $supervisors = $this->team()->where('rol', 'supervisor')->where('active', true)->whereNotNull('public_key')->pluck('id');
        $added = 0;
        foreach ($data['accesos'] as $userId => $sealed) {
            $userId = (int) $userId;
            abort_unless($supervisors->contains($userId) && $userId !== $list->owner_id, 422, 'Solo se comparte con supervisores de Ventas.');
            $created = DataListAccess::firstOrCreate(
                ['data_list_id' => $list->id, 'user_id' => $userId],
                ['sealed_key' => $sealed, 'permission' => 'edit', 'granted_by' => $me->id],
            );
            $added += (int) $created->wasRecentlyCreated;
        }
        if (! empty($data['org_key']) && $list->org_key === null) {
            $list->forceFill(['org_key' => $data['org_key']])->save();
        }
        if ($added || ! empty($data['org_key'])) {
            Audit::log('ventas.base_compartida', $me, ['lista' => $list->uuid, 'supervisores' => $added, 'organizacion' => ! empty($data['org_key'])]);
        }

        return response()->json(['ok' => true, 'agregados' => $added]);
    }

    /** Fichas cifradas de una base Leads (el vendedor no necesita el módulo Bases de datos para trabajar). */
    public function records(Request $request, string $uuid): JsonResponse
    {
        $list = $this->leadsList($uuid);
        abort_unless($this->canEdit($request->user(), $list), 404, 'La base no existe.');
        $rows = DataRecord::where('data_list_id', $list->id)->orderBy('id')->get(['uuid', 'ciphertext', 'updated_at'])
            ->map(fn ($r) => ['uuid' => $r->uuid, 'ciphertext' => $r->ciphertext, 'updated_at' => $r->updated_at?->toIso8601String()]);

        return response()->json(['records' => $rows])->header('Cache-Control', 'no-store');
    }

    /** Actualiza la ficha de la base (p. ej. campos nuevos agregados en config/ventas.php). */
    public function updateBase(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $list = $this->leadsList($uuid);
        abort_unless($this->canEdit($me, $list), 404, 'La base no existe.');
        $data = $request->validate(['meta_ciphertext' => CryptoRules::envelope(self::MAX_META), 'revision' => ['required', 'integer']]);
        $ok = DataList::where('id', $list->id)->where('revision', $data['revision'])
            ->update(['meta_ciphertext' => $data['meta_ciphertext'], 'revision' => $data['revision'] + 1, 'updated_at' => now()]);
        if (! $ok) {
            return response()->json(['message' => 'Otra persona modificó la base. Recarga la página.', 'conflict' => true], 409);
        }
        Audit::log('lista.editada', $me, ['lista' => $uuid]);

        return response()->json(['revision' => $data['revision'] + 1]);
    }

    /* ───────── buzón: bandeja de entrada del supervisor ───────── */

    /** Entradas del buzón con la llave sellada para este supervisor, y sellos que su navegador puede completar. */
    private function inboxFor(User $me, Collection $supervisors): array
    {
        $entries = SalesInbox::orderBy('id')->get();
        $pending = [];
        foreach ($entries as $e) {
            if (! isset($e->llaves[(string) $me->id])) {
                continue;
            }
            foreach ($supervisors as $s) {
                if (! isset($e->llaves[(string) $s['id']])) {
                    $pending[] = ['uuid' => $e->uuid, 'user_id' => $s['id'], 'public_key' => $s['public_key']];
                }
            }
        }

        return [
            'entradas' => $entries->map(fn (SalesInbox $e) => $e->payloadFor($me->id))->values(),
            'pendientes' => $pending,
        ];
    }

    /** Sella entradas del buzón para supervisores nombrados después de que llegaron. */
    public function inboxSeal(Request $request): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isSalesSupervisor(), 403, 'Solo los supervisores gestionan la bandeja.');
        $data = $request->validate(['llaves' => ['required', 'array', 'max:500'], 'llaves.*' => ['array'], 'llaves.*.*' => CryptoRules::rsa()]);
        $sups = $this->team()->where('rol', 'supervisor')->where('active', true)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $added = 0;
        foreach (SalesInbox::whereIn('uuid', array_keys($data['llaves']))->get() as $e) {
            $keys = $e->llaves;
            abort_unless(isset($keys[(string) $me->id]), 403, 'No tienes la llave de una de las entradas.');
            foreach ($data['llaves'][$e->uuid] as $id => $sealed) {
                abort_unless(in_array((string) $id, $sups, true), 422, 'Solo se comparte con supervisores de Ventas.');
                if (! isset($keys[(string) $id])) {
                    $keys[(string) $id] = $sealed;
                    $added++;
                }
            }
            $e->forceFill(['llaves' => $keys])->save();
        }

        return response()->json(['agregados' => $added]);
    }

    /**
     * Asigna una entrada: el navegador del supervisor la descifró y la volvió a cifrar como ficha de la base Leads
     * de destino. El canal elegido, su dato y el consentimiento pasan tal cual desde el buzón. La entrada se borra.
     */
    public function inboxAssign(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isSalesSupervisor(), 403, 'Solo los supervisores asignan prospectos de la bandeja.');
        $entry = SalesInbox::where('uuid', $uuid)->firstOrFail();
        $this->normalize($request);
        $data = $request->validate($this->metaRules() + [
            'base' => ['required', 'uuid'],
            'ciphertext' => CryptoRules::envelope(self::MAX_RECORD),
        ]);
        $list = $this->leadsList($data['base']);
        abort_unless($this->canEdit($me, $list), 403, 'No tienes la llave de esa base.');
        abort_if($list->record_count >= DataList::MAX_RECORDS, 422, 'La base Leads llegó al máximo de registros.');
        abort_if(DataRecord::where('uuid', $uuid)->exists(), 422, 'Esta entrada ya fue asignada.');

        $lead = DB::transaction(function () use ($data, $list, $entry, $me, $uuid) {
            DataRecord::create(['uuid' => $uuid, 'data_list_id' => $list->id, 'ciphertext' => $data['ciphertext']]);
            $list->forceFill(['record_count' => $list->record_count + 1, 'updated_at' => now()])->save();
            $lead = new SalesLead(['uuid' => $uuid, 'data_list_id' => $list->id, 'creado_por' => $me->id, 'origen' => 'web', 'etapa' => 'nuevo']);
            unset($data['contacto']);
            $this->applyMeta($lead, $data);
            $lead->pais ??= $entry->pais;
            $lead->forceFill([
                'contacto_canal' => $entry->contacto_canal, 'contacto_dato' => $entry->contacto_dato,
                'consentimiento_at' => $entry->consentimiento_at, 'consentimiento_version' => $entry->consentimiento_version,
            ])->save();
            $entry->delete();

            return $lead;
        });

        Audit::log('buzon.asignado', $me, ['prospecto' => $uuid, 'lista' => $list->uuid, 'sitio' => $entry->sitio, 'para' => $list->owner_id]);
        if ($list->owner_id !== $me->id) {
            $this->alert(User::find($list->owner_id), new AvisoProspecto('creado', $me->name, $lead->resumen(), $lead->enlace()));
        }

        return response()->json(['lead' => $lead->load('list:id,uuid,owner_id')->payload()], 201);
    }

    /** Descarta una entrada (spam, duplicado, fuera de público): se borra sin dejar copia. */
    public function inboxDiscard(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isSalesSupervisor(), 403, 'Solo los supervisores gestionan la bandeja.');
        $entry = SalesInbox::where('uuid', $uuid)->firstOrFail();
        $entry->delete();
        Audit::log('buzon.descartado', $me, ['sitio' => $entry->sitio]);

        return response()->json(['ok' => true]);
    }

    /** Avisos por correo de esta persona: resumen diario (07:30) y avisos inmediatos. */
    public function preferences(Request $request): JsonResponse
    {
        $data = $request->validate(['resumen' => ['required', 'boolean'], 'inmediatos' => ['required', 'boolean']]);
        $request->user()->forceFill(['sales_digest' => $data['resumen'], 'sales_alerts' => $data['inmediatos']])->save();

        return response()->json(['avisos' => $data]);
    }

    /* ───────── prospectos ───────── */

    /**
     * Crea un prospecto en una base Leads (la propia o, si es supervisor, la de otra persona).
     * Sin ciphertext "adopta" un registro que ya existe en la base (p. ej. importado desde Bases de datos).
     */
    public function store(Request $request): JsonResponse
    {
        $me = $request->user();
        $this->normalize($request);
        $data = $request->validate($this->metaRules() + [
            'uuid' => ['required', 'uuid', 'unique:sales_leads,uuid'],
            'base' => ['required', 'uuid'],
            'ciphertext' => ['nullable', ...array_slice(CryptoRules::envelope(self::MAX_RECORD), 1)],
        ]);
        $list = $this->leadsList($data['base']);
        abort_unless($this->canEdit($me, $list), 403, 'No puedes agregar prospectos a esta base.');

        $record = DataRecord::where('uuid', $data['uuid'])->first();
        abort_if($record && $record->data_list_id !== $list->id, 422, 'El registro pertenece a otra base.');
        abort_if(! $record && empty($data['ciphertext']), 422, 'Falta la ficha cifrada del prospecto.');
        abort_if(! $record && $list->record_count >= DataList::MAX_RECORDS, 422, 'La base Leads llegó al máximo de registros.');

        $lead = DB::transaction(function () use ($data, $list, $record, $me) {
            if (! empty($data['ciphertext'])) {
                if ($record) {
                    $record->forceFill(['ciphertext' => $data['ciphertext']])->save();
                } else {
                    DataRecord::create(['uuid' => $data['uuid'], 'data_list_id' => $list->id, 'ciphertext' => $data['ciphertext']]);
                    $list->forceFill(['record_count' => $list->record_count + 1, 'updated_at' => now()])->save();
                }
            }
            $lead = new SalesLead(['uuid' => $data['uuid'], 'data_list_id' => $list->id, 'creado_por' => $me->id,
                'origen' => $data['origen'] ?? ($record ? 'importacion' : 'manual'), 'etapa' => $data['etapa'] ?? 'nuevo']);
            $this->applyMeta($lead, $data);
            $lead->save();

            return $lead;
        });

        Audit::log('ventas.prospecto_creado', $me, ['lista' => $list->uuid, 'prospecto' => $lead->uuid, 'origen' => $lead->origen]
            + ($list->owner_id !== $me->id ? ['para' => $list->owner_id] : []));
        if ($list->owner_id !== $me->id) {
            $this->alert(User::find($list->owner_id), new AvisoProspecto('creado', $me->name, $lead->resumen(), $lead->enlace()));
        }

        return response()->json(['lead' => $lead->load('list:id,uuid,owner_id')->payload()], 201);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $lead = SalesLead::where('uuid', $uuid)->with('list')->firstOrFail();
        abort_unless($lead->list->kind === 'leads' && $this->canEdit($me, $lead->list), 404, 'El prospecto no existe.');
        $this->normalize($request);
        $data = $request->validate($this->metaRules() + [
            'ciphertext' => ['nullable', ...array_slice(CryptoRules::envelope(self::MAX_RECORD), 1)],
            'updated_at' => ['nullable', 'date'],
        ]);
        // control de versión optimista: otra persona (vendedor o supervisor) pudo editarlo
        if (! empty($data['updated_at']) && $lead->updated_at && $lead->updated_at->gt(\Illuminate\Support\Carbon::parse($data['updated_at'])->addSecond())) {
            return response()->json(['message' => 'Otra persona modificó este prospecto. Se recargó la versión más reciente.', 'conflict' => true], 409);
        }

        $before = $lead->etapa;
        DB::transaction(function () use ($data, $lead) {
            if (! empty($data['ciphertext'])) {
                DataRecord::where('uuid', $lead->uuid)->where('data_list_id', $lead->data_list_id)->update(['ciphertext' => $data['ciphertext'], 'updated_at' => now()]);
            }
            $this->applyMeta($lead, $data);
            $lead->updated_at = now();
            $lead->save();
        });

        if ($lead->etapa !== $before) {
            Audit::log('ventas.etapa', $me, ['prospecto' => $lead->uuid, 'etapa_de' => $before, 'etapa_a' => $lead->etapa]);
            $this->stageAlerts($me, $lead);
        }

        return response()->json(['lead' => $lead->fresh('list')->payload()]);
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $lead = SalesLead::where('uuid', $uuid)->with('list')->firstOrFail();
        abort_unless($lead->list->kind === 'leads' && $this->canEdit($me, $lead->list), 404, 'El prospecto no existe.');
        $list = $lead->list;
        DB::transaction(function () use ($lead, $list) {
            $deleted = DataRecord::where('uuid', $lead->uuid)->where('data_list_id', $list->id)->delete();
            $lead->delete();
            $list->forceFill(['record_count' => max(0, $list->record_count - $deleted), 'updated_at' => now()])->save();
        });
        Audit::log('ventas.prospecto_eliminado', $me, ['lista' => $list->uuid, 'prospecto' => $uuid]);

        return response()->json(['ok' => true]);
    }

    /**
     * Reasignación: el navegador descifró cada ficha con la llave de la base de origen y la volvió a cifrar con la
     * de destino. Lo hace un supervisor (tiene ambas llaves) o un administrador custodio con la llave de la organización.
     */
    public function reassign(Request $request): JsonResponse
    {
        $me = $request->user();
        $data = $request->validate([
            'destino' => ['required', 'uuid'],
            'via' => ['required', Rule::in(['supervisor', 'organizacion'])],
            'prospectos' => ['required', 'array', 'min:1', 'max:'.config('ventas.max_reasignacion')],
            'prospectos.*.uuid' => ['required', 'uuid', 'distinct'],
            'prospectos.*.ciphertext' => CryptoRules::envelope(self::MAX_RECORD),
            // datos cifrados de las cotizaciones de esos prospectos, vueltos a cifrar para la base de destino
            'cotizaciones' => ['nullable', 'array'],
            'cotizaciones.*.uuid' => ['required', 'uuid', 'distinct'],
            'cotizaciones.*.ciphertext' => CryptoRules::envelope(30000),
        ]);
        $porOrg = $data['via'] === 'organizacion';
        if ($porOrg) {
            abort_unless($me->is_admin && $me->holdsOrganizationKey(), 403, 'Solo un administrador custodio de la llave de la organización puede reasignar por esta vía.');
        } else {
            abort_unless($me->isSalesSupervisor(), 403, 'Solo los supervisores pueden reasignar prospectos.');
        }

        $dest = $this->leadsList($data['destino']);
        $destOwner = User::find($dest->owner_id);
        abort_unless($destOwner?->isActive() && $destOwner->hasModule('ventas'), 422, 'La persona de destino no está activa en Ventas.');
        abort_unless($porOrg ? $dest->org_key !== null : $this->canEdit($me, $dest), 403, 'No tienes la llave de la base de destino.');

        $uuids = array_column($data['prospectos'], 'uuid');
        // registros de una base Leads que aún no tenían datos de Ventas (p. ej. importados): se crean al moverlos
        $known = SalesLead::whereIn('uuid', $uuids)->pluck('uuid')->all();
        $leadsLists = DataList::where('kind', 'leads')->pluck('id');
        foreach (DataRecord::whereIn('uuid', array_diff($uuids, $known))->whereIn('data_list_id', $leadsLists)->get(['uuid', 'data_list_id']) as $r) {
            $src = DataList::find($r->data_list_id);
            abort_unless($porOrg ? $src->org_key !== null : $this->canEdit($me, $src), 403, 'No tienes la llave de una de las bases de origen.');
            SalesLead::create(['uuid' => $r->uuid, 'data_list_id' => $r->data_list_id, 'origen' => 'importacion', 'etapa' => 'nuevo', 'creado_por' => $me->id]);
        }
        $leads = SalesLead::whereIn('uuid', $uuids)->with('list')->get()->keyBy('uuid');
        abort_unless($leads->count() === count($data['prospectos']), 422, 'Uno de los prospectos ya no existe. Recarga la página.');
        foreach ($leads as $lead) {
            abort_unless($lead->list->kind === 'leads', 422, 'Uno de los registros no es un prospecto.');
            abort_unless($porOrg ? $lead->list->org_key !== null : $this->canEdit($me, $lead->list), 403, 'No tienes la llave de una de las bases de origen.');
        }
        $moving = $leads->filter(fn ($l) => $l->data_list_id !== $dest->id);
        abort_if($dest->record_count + $moving->count() > DataList::MAX_RECORDS, 422, 'La base de destino superaría el máximo de registros.');

        // toda cotización con datos cifrados de un prospecto que cambia de base debe venir re-cifrada
        $quoteCt = collect($data['cotizaciones'] ?? [])->pluck('ciphertext', 'uuid');
        $needed = \App\Models\SalesQuote::whereIn('sales_lead_id', $moving->pluck('id'))->whereNotNull('ciphertext')->pluck('uuid');
        abort_if($needed->diff($quoteCt->keys())->isNotEmpty(), 422, 'Faltan cotizaciones por volver a cifrar. Recarga la página e inténtalo de nuevo.');

        $fromOwners = $moving->map(fn ($l) => $l->list->owner_id)->countBy();
        DB::transaction(function () use ($data, $leads, $dest, $needed, $quoteCt) {
            foreach ($needed as $q) {
                \App\Models\SalesQuote::where('uuid', $q)->update(['ciphertext' => $quoteCt[$q], 'updated_at' => now()]);
            }
            $byList = [];
            foreach ($data['prospectos'] as $p) {
                $lead = $leads[$p['uuid']];
                if ($lead->data_list_id === $dest->id) {
                    continue;
                }
                $byList[$lead->data_list_id] = ($byList[$lead->data_list_id] ?? 0) + 1;
                DataRecord::where('uuid', $p['uuid'])->update(['data_list_id' => $dest->id, 'ciphertext' => $p['ciphertext'], 'updated_at' => now()]);
                // la tarea de seguimiento estaba en el Calendario de la persona anterior
                $lead->forceFill(['data_list_id' => $dest->id, 'tarea_uuid' => null])->save();
            }
            foreach ($byList as $listId => $n) {
                DataList::where('id', $listId)->update(['record_count' => DB::raw('CASE WHEN record_count >= '.$n.' THEN record_count - '.$n.' ELSE 0 END'), 'updated_at' => now()]);
            }
            $dest->forceFill(['record_count' => $dest->record_count + array_sum($byList), 'updated_at' => now()])->save();
        });

        $total = $moving->count();
        if ($total) {
            Audit::log('ventas.reasignados', $destOwner, [
                'cantidad' => $total, 'via' => $data['via'], 'desde' => $fromOwners->keys()->values()->all(), 'lista' => $dest->uuid,
            ], $me);
            $this->notifyReassignment($me, $destOwner, $fromOwners, $total, $porOrg);
        }

        return response()->json(['reasignados' => $total]);
    }

    /* ───────── llave de la organización ───────── */

    /** Para el administrador custodio: su copia protegida de la llave privada de la organización y las bases selladas. */
    public function organization(Request $request): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->is_admin && $me->holdsOrganizationKey(), 403, 'Solo los administradores custodios de la llave de la organización.');
        $org = OrganizationKey::current();
        $holder = $org->holders()->where('user_id', $me->id)->first();
        $lists = DataList::where('kind', 'leads')->with('owner:id,name,status')->orderBy('id')->get();

        return response()->json([
            'protected_private_key' => $holder->protected_private_key,
            'bases' => $lists->map(fn (DataList $l) => [
                'uuid' => $l->uuid,
                'owner_id' => $l->owner_id,
                'owner_name' => $l->owner->name,
                'owner_active' => $l->owner->status === User::STATUS_ACTIVE,
                'org_key' => $l->org_key,
                'meta_ciphertext' => $l->meta_ciphertext,
                'record_count' => $l->record_count,
            ])->values(),
            'leads' => SalesLead::with('list:id,uuid,owner_id')->get()->map->payload()->values(),
        ])->header('Cache-Control', 'no-store');
    }

    /** Registros cifrados de una base, para reasignarlos con la llave de la organización. Queda en Auditoría. */
    public function organizationRecords(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->is_admin && $me->holdsOrganizationKey(), 403, 'Solo los administradores custodios de la llave de la organización.');
        $list = $this->leadsList($uuid);
        abort_unless($list->org_key !== null, 422, 'Esta base aún no está sellada para la organización.');
        $rows = DataRecord::where('data_list_id', $list->id)->orderBy('id')->get(['uuid', 'ciphertext'])
            ->map(fn ($r) => ['uuid' => $r->uuid, 'ciphertext' => $r->ciphertext]);
        $quotes = \App\Models\SalesQuote::whereHas('lead', fn ($q) => $q->where('data_list_id', $list->id))->whereNotNull('ciphertext')->with('lead:id,uuid')->get()
            ->map(fn ($q) => ['uuid' => $q->uuid, 'prospecto' => $q->lead->uuid, 'ciphertext' => $q->ciphertext]);
        Audit::log('ventas.organizacion_abierta', User::find($list->owner_id), ['lista' => $list->uuid, 'registros' => $rows->count()], $me);

        return response()->json(['records' => $rows, 'cotizaciones' => $quotes->values()])->header('Cache-Control', 'no-store');
    }

    /* ───────── apoyo ───────── */

    /** Personas con el módulo Ventas (activas o suspendidas), con su rol. */
    protected function team(): Collection
    {
        return User::whereIn('status', [User::STATUS_ACTIVE, User::STATUS_SUSPENDED])->orderBy('name')->get()
            ->filter(fn (User $u) => $u->hasModule('ventas'))
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'rol' => $u->salesRole(),
                'active' => $u->isActive(),
                'public_key' => $u->public_key,
            ])->values();
    }

    /** @return Collection<int, DataList> */
    protected function visibleLists(User $me): Collection
    {
        return DataList::where('kind', 'leads')
            ->when(! $me->isSalesSupervisor(), fn ($q) => $q->where('owner_id', $me->id))
            ->orderBy('id')->get();
    }

    protected function leadsList(string $uuid): DataList
    {
        $list = DataList::where('uuid', $uuid)->where('kind', 'leads')->first();
        abort_unless($list, 404, 'La base no existe.');

        return $list;
    }

    protected function canOpen(User $me, DataList $list): bool
    {
        return $list->owner_id === $me->id
            || DataListAccess::where('data_list_id', $list->id)->where('user_id', $me->id)->exists()
            || ($me->is_admin && $me->holdsOrganizationKey() && $list->org_key !== null);
    }

    /** Editar = dueño de la base, o supervisor con la llave sellada (permiso edit). */
    protected function canEdit(User $me, DataList $list): bool
    {
        if ($list->owner_id === $me->id) {
            return true;
        }

        return $me->isSalesSupervisor()
            && DataListAccess::where('data_list_id', $list->id)->where('user_id', $me->id)->where('permission', 'edit')->exists();
    }

    /** País en mayúsculas (CL, PE…) antes de validar contra config/ventas.php. */
    private function normalize(Request $request): void
    {
        if (is_string($request->input('pais'))) {
            $request->merge(['pais' => strtoupper(trim($request->input('pais')))]);
        }
    }

    private function metaRules(): array
    {
        return [
            'origen' => ['nullable', Rule::in(array_keys(config('ventas.origenes')))],
            'etapa' => ['nullable', Rule::in(array_keys(config('ventas.etapas')))],
            'puntaje' => ['nullable', 'integer', 'min:0', 'max:100'],
            'temperatura' => ['nullable', Rule::in(array_keys(config('ventas.temperaturas')))],
            'pais' => ['nullable', 'string', 'size:2', Rule::in(array_keys(config('ventas.paises')))],
            'monto_estimado' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'moneda' => ['nullable', 'required_with:monto_estimado', Rule::in(config('ventas.monedas'))],
            'motivo_perdida' => ['nullable', Rule::in(array_keys(config('ventas.motivos_perdida')))],
            'ultimo_contacto_at' => ['nullable', 'date'],
            'proximo_seguimiento_at' => ['nullable', 'date'],
            'tarea_uuid' => ['nullable', 'uuid'],
            'contacto' => ['nullable', 'array'],
            'contacto.canal' => ['required_with:contacto', Rule::in(array_keys(config('ventas.canales_contacto')))],
            'contacto.dato' => ['nullable', 'string', 'max:160'],
            'contacto.consentimiento' => ['nullable', 'boolean'],
            'contacto.reactivar' => ['nullable', 'boolean'],
            // nombre e institución para el saludo de los correos automáticos (legibles para el servidor, cifrados con APP_KEY)
            'saludo' => ['nullable', 'array'],
            'saludo.nombre' => ['nullable', 'string', 'max:120'],
            'saludo.institucion' => ['nullable', 'string', 'max:160'],
            'seguimiento_pausado' => ['nullable', 'boolean'],
        ];
    }

    private function applyMeta(SalesLead $lead, array $data): void
    {
        foreach (SalesLead::META as $k) {
            // el origen se fija al crear; la etapa nunca queda vacía
            if (array_key_exists($k, $data) && $k !== 'origen' && ! ($k === 'etapa' && $data[$k] === null)) {
                $lead->{$k} = $data[$k];
            }
        }
        if ($lead->monto_estimado === null) {
            $lead->moneda = null;
        }
        if ($lead->etapa !== 'perdido') {
            $lead->motivo_perdida = null;
        }
        // primer contacto (tiempo de respuesta en los reportes): la primera vez que se registra un contacto o sale de "nuevo"
        if (! $lead->primer_contacto_at && ($lead->ultimo_contacto_at || ($lead->etapa && $lead->etapa !== 'nuevo'))) {
            $lead->primer_contacto_at = $lead->ultimo_contacto_at && $lead->ultimo_contacto_at->lte(now()) ? $lead->ultimo_contacto_at : now();
        }
        // fecha de cierre: al entrar a una etapa cerrada; se limpia si se reabre
        if (SalesLead::etapaCerrada($lead->etapa)) {
            $lead->cerrado_at ??= now();
        } else {
            $lead->cerrado_at = null;
        }

        if (! empty($data['contacto'])) {
            $this->applyContact($lead, $data['contacto']);
        }
        if (array_key_exists('saludo', $data) && is_array($data['saludo']) && $lead->contacto_canal === 'correo') {
            $clean = fn ($v) => ($v = trim(preg_replace('/\s+/u', ' ', (string) $v))) === '' ? null : $v;
            $lead->forceFill(['saludo_nombre' => $clean($data['saludo']['nombre'] ?? null), 'saludo_institucion' => $clean($data['saludo']['institucion'] ?? null)]);
        }
        if (array_key_exists('seguimiento_pausado', $data) && $data['seguimiento_pausado'] !== null) {
            $lead->seguimiento_pausado = (bool) $data['seguimiento_pausado'];
            if ($lead->seguimiento_pausado && $lead->exists) {
                \App\Models\SalesFollowup::where('sales_lead_id', $lead->id)->where('estado', 'pendiente')
                    ->update(['estado' => 'cancelado', 'motivo' => 'Seguimientos pausados en la ficha.', 'updated_at' => now()]);
            }
        }
    }

    /** Canal elegido por el cliente (D4): solo ese dato, cifrado con APP_KEY, y la constancia del consentimiento. */
    private function applyContact(SalesLead $lead, array $c): void
    {
        $canal = $c['canal'];
        if ($canal === 'no_contactar') {
            $lead->forceFill(['contacto_canal' => 'no_contactar', 'contacto_dato' => null, 'consentimiento_at' => null, 'consentimiento_version' => null,
                'saludo_nombre' => null, 'saludo_institucion' => null]);

            return;
        }
        $dato = trim((string) ($c['dato'] ?? ''));
        $valid = $canal === 'correo' ? filter_var($dato, FILTER_VALIDATE_EMAIL) : preg_match('/^\+?[\d\s().-]{6,20}$/', $dato);
        abort_unless($valid, 422, $canal === 'correo' ? 'El correo de contacto no es válido.' : 'El número de contacto no es válido.');
        abort_unless(! empty($c['consentimiento']), 422, 'Falta el consentimiento del cliente para ser contactado por ese canal.');

        $changed = $lead->contacto_canal !== $canal || $lead->contacto_dato !== $dato;
        $lead->forceFill(['contacto_canal' => $canal, 'contacto_dato' => $canal === 'correo' ? mb_strtolower($dato) : $dato]);
        if ($canal !== 'correo') {
            $lead->forceFill(['saludo_nombre' => null, 'saludo_institucion' => null]);
        } elseif ($changed && \App\Models\SalesSuppression::bloqueado($dato)) {
            // la persona se dio de baja de los correos: solo se levanta si volvió a aceptar (queda en Auditoría)
            if (empty($c['reactivar'])) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => 'Esta persona se dio de baja de los correos automáticos. Solo vuelve a recibirlos si aceptó de nuevo que le escriban.',
                    'baja' => true,
                ], 422));
            }
            \App\Models\SalesSuppression::where('huella', \App\Models\SalesSuppression::huella($dato))->delete();
            Audit::log('ventas.baja_revertida', request()->user(), ['prospecto' => $lead->uuid]);
        }
        if ($changed || ! $lead->consentimiento_at) {
            $lead->forceFill(['consentimiento_at' => now(), 'consentimiento_version' => config('ventas.consentimiento_version')]);
        }
    }

    /** Avisos inmediatos de un cambio de etapa: al dueño si lo hizo otra persona; a los supervisores si se cerró. */
    protected function stageAlerts(User $me, SalesLead $lead): void
    {
        $owner = User::find($lead->list->owner_id);
        $etapa = config("ventas.etapas.{$lead->etapa}.nombre", $lead->etapa);
        if ($owner && $owner->id !== $me->id) {
            $this->alert($owner, new AvisoProspecto('etapa', $me->name, $lead->resumen(), $lead->enlace(), $etapa));
        }
        if (SalesLead::etapaCerrada($lead->etapa)) {
            foreach (User::active()->get()->filter(fn (User $u) => $u->isSalesSupervisor() && $u->id !== $me->id && $u->id !== $owner?->id) as $sup) {
                $this->alert($sup, new AvisoProspecto('cerrado', $me->name, $lead->resumen(), $lead->enlace(), $etapa, $owner?->name));
            }
        }
    }

    /** Envía un aviso inmediato si la persona está activa, tiene Ventas y no los desactivó. */
    protected function alert(?User $to, AvisoProspecto $notification): void
    {
        if ($to && $to->isActive() && $to->hasModule('ventas') && ($to->sales_alerts ?? true)) {
            $to->notify($notification);
        }
    }

    private function notifyReassignment(User $actor, User $to, Collection $fromOwners, int $total, bool $porOrg): void
    {
        if ($to->id !== $actor->id) {
            $to->notify(new ProspectosReasignados($total, 'recibe', $actor->name, $porOrg));
        }
        foreach (User::whereIn('id', $fromOwners->keys())->get() as $from) {
            if ($from->id !== $actor->id && $from->id !== $to->id && $from->isActive()) {
                $from->notify(new ProspectosReasignados($fromOwners[$from->id], 'entrega', $actor->name, $porOrg));
            }
        }
        if ($porOrg) {
            $notified = $fromOwners->keys()->push($to->id, $actor->id)->all();
            $sups = User::active()->get()->filter(fn (User $u) => $u->isSalesSupervisor() && ! in_array($u->id, $notified, true));
            Notification::send($sups, new ProspectosReasignados($total, 'supervisor', $actor->name, true));
        }
    }
}
