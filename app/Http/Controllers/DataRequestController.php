<?php

namespace App\Http\Controllers;

use App\Models\DataList;
use App\Models\DataListAccess;
use App\Models\DataRequest;
use App\Models\DataRequestReview;
use App\Models\User;
use App\Notifications\SolicitudDatosRegistrada;
use App\Notifications\SolicitudDatosRevisada;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Solicitudes de derechos del titular (Ley 21.719) sobre las bases de datos internas.
 *
 * El servidor no puede buscar en las bases (van cifradas). Por eso una solicitud se reparte: cada persona con el
 * módulo Bases de datos revisa en su navegador las bases a las que tiene acceso, aplica la acción (rectificar,
 * suprimir, exportar) y deja aquí un resumen con conteos. El anexo con los datos del titular se cifra en su
 * navegador solo para los administradores y se borra al cerrar la solicitud.
 * Registrar, prorrogar, emitir el certificado y cerrar: solo administradores.
 */
class DataRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $me = $request->user();
        // "hoy" en Chile, como fecha sin hora (igual que recibida_el y vence_el)
        $hoy = Carbon::parse(now(config('boveda.zona_horaria'))->format('Y-m-d'));

        $mias = DataRequestReview::with('request')->where('user_id', $me->id)
            ->whereHas('request', fn ($q) => $q->where('estado', 'abierta'))
            ->get()->sortBy(fn ($r) => $r->request->vence_el)->values()
            ->map(fn (DataRequestReview $r) => $this->payload($r->request, $hoy) + [
                'mi_estado' => $r->estado,
                'mi_resumen' => $r->resumen,
                'revisado_el' => $r->revisado_el?->toIso8601String(),
            ]);

        // Lista de exclusión: personas que pidieron supresión u oposición (para no volver a cargarlas al importar)
        $exclusiones = DataRequest::whereIn('tipo', DataRequest::EXCLUYEN)->get()
            ->map(fn (DataRequest $s) => ['folio' => $s->folio, 'tipo' => $s->tipo, 'titular' => $s->titular]);

        $data = [
            'admin' => (bool) $me->is_admin,
            'mias' => $mias,
            'exclusiones' => $exclusiones,
            // llaves públicas de los administradores: el anexo se cifra solo para ellos
            'admins' => User::active()->where('is_admin', true)->whereNotNull('public_key')->get(['id', 'name', 'public_key'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'public_key' => $u->public_key])->values(),
        ];

        if ($me->is_admin) {
            $data['todas'] = DataRequest::with(['reviews.user:id,name', 'creador:id,name', 'cerrador:id,name'])
                ->orderByRaw("estado = 'abierta' desc")->orderByDesc('recibida_el')->orderByDesc('id')->limit(200)->get()
                ->map(fn (DataRequest $s) => $this->payload($s, $hoy) + [
                    'estado' => $s->estado,
                    'notas' => $s->notas,
                    'respuesta' => $s->respuesta,
                    'motivo_prorroga' => $s->motivo_prorroga,
                    'creada_por' => $s->creador?->name,
                    'cerrada_por' => $s->cerrador?->name,
                    'cerrada_el' => $s->cerrada_el?->toIso8601String(),
                    'revisiones' => $s->reviews->map(fn (DataRequestReview $r) => [
                        'user_id' => $r->user_id,
                        'nombre' => $r->user?->name ?? 'Cuenta eliminada',
                        'estado' => $r->estado,
                        'resumen' => $r->resumen,
                        'notas' => $r->notas,
                        'revisado_el' => $r->revisado_el?->toIso8601String(),
                        'tiene_anexo' => $r->anexo !== null,
                    ])->values(),
                ]);
        }

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $data = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(DataRequest::TIPOS))],
            'nombre' => ['nullable', 'string', 'max:120'],
            'correo' => ['nullable', 'email', 'max:190'],
            'rut' => ['nullable', 'string', 'max:20'],
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\s.\-]+$/'],
            'canal' => ['required', Rule::in(array_keys(DataRequest::CANALES))],
            'recibida_el' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(config('boveda.zona_horaria'))->format('Y-m-d')],
            'notas' => ['nullable', 'string', 'max:2000'],
        ]);
        if (! array_filter([$data['correo'] ?? null, $data['rut'] ?? null, $data['telefono'] ?? null])) {
            throw ValidationException::withMessages(['correo' => 'Indica al menos un correo, RUT o teléfono del titular: el nombre solo no basta para encontrarlo con seguridad.']);
        }

        $recibida = Carbon::parse($data['recibida_el']);
        // Bloqueo temporal: 2 días hábiles (art. 8 ter); el resto: plazo de respuesta en días corridos (art. 11)
        $vence = $data['tipo'] === 'bloqueo' ? $recibida->copy()->addWeekdays(2) : $recibida->copy()->addDays(config('boveda.solicitudes.plazo_dias'));

        $solicitud = DB::transaction(function () use ($data, $admin, $recibida, $vence) {
            $s = DataRequest::create([
                'folio' => DataRequest::nuevoFolio(),
                'tipo' => $data['tipo'],
                'titular' => array_filter([
                    'nombre' => $data['nombre'] ?? null,
                    'correo' => isset($data['correo']) ? mb_strtolower(trim($data['correo'])) : null,
                    'rut' => $data['rut'] ?? null,
                    'telefono' => $data['telefono'] ?? null,
                ]),
                'canal' => $data['canal'],
                'recibida_el' => $recibida->format('Y-m-d'),
                'vence_el' => $vence->format('Y-m-d'),
                'notas' => $data['notas'] ?? null,
                'creada_por' => $admin->id,
            ]);

            // Revisa cada persona con el módulo Bases de datos; quien no tiene ninguna base queda resuelto de inmediato
            $conBases = DataList::pluck('owner_id')->merge(DataListAccess::pluck('user_id'))->unique()->flip();
            foreach (User::active()->get()->filter(fn (User $u) => $u->hasModule('listas')) as $u) {
                $tiene = $conBases->has($u->id);
                $s->reviews()->create([
                    'user_id' => $u->id,
                    'estado' => $tiene ? 'pendiente' : 'sin_bases',
                    'revisado_el' => $tiene ? null : now(),
                ]);
            }

            return $s;
        });

        $pendientes = $solicitud->reviews()->where('estado', 'pendiente')->with('user')->get();
        foreach ($pendientes as $r) {
            $r->user->notify(new SolicitudDatosRegistrada($solicitud->folio, $solicitud->tipoLabel(), $solicitud->vence_el->format('d/m/Y')));
        }
        Audit::log('solicitud.registrada', $admin, ['folio' => $solicitud->folio, 'tipo' => $solicitud->tipo, 'revisores' => $pendientes->count()]);

        return response()->json(['folio' => $solicitud->folio, 'revisores' => $pendientes->count()], 201);
    }

    /** Resultado de la revisión de una persona en sus propias bases (conteos + anexo cifrado para administradores). */
    public function review(Request $request, string $folio): JsonResponse
    {
        $me = $request->user();
        $solicitud = $this->abierta($folio);
        $review = DataRequestReview::where('data_request_id', $solicitud->id)->where('user_id', $me->id)->first();
        abort_unless($review, 403, 'Esta solicitud no está asignada a tu cuenta.');

        $adminIds = User::active()->where('is_admin', true)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $data = $request->validate([
            'estado' => ['required', Rule::in(['sin_coincidencias', 'procesado'])],
            'resumen' => ['required', 'array'],
            'resumen.bases_revisadas' => ['required', 'integer', 'min:0', 'max:100000'],
            'resumen.coincidencias' => ['required', 'integer', 'min:0', 'max:10000000'],
            'resumen.rectificados' => ['required', 'integer', 'min:0', 'max:10000000'],
            'resumen.eliminados' => ['required', 'integer', 'min:0', 'max:10000000'],
            'resumen.exportados' => ['required', 'integer', 'min:0', 'max:10000000'],
            'resumen.solo_lectura' => ['required', 'integer', 'min:0', 'max:10000000'],
            'anexo' => array_merge(['nullable'], array_slice(CryptoRules::envelope(3_000_000), 1)),
            'anexo_llaves' => ['nullable', 'required_with:anexo', 'array'],
            'anexo_llaves.*' => CryptoRules::rsa(),
            'notas' => ['nullable', 'string', 'max:1000'],
        ]);
        if (isset($data['anexo_llaves']) && array_diff(array_map('strval', array_keys($data['anexo_llaves'])), $adminIds)) {
            throw ValidationException::withMessages(['anexo_llaves' => 'El anexo solo puede cifrarse para administradores.']);
        }

        $antes = $solicitud->reviews()->where('estado', 'pendiente')->count();
        $review->update([
            'estado' => $data['estado'],
            'resumen' => array_intersect_key($data['resumen'], array_flip(['bases_revisadas', 'coincidencias', 'rectificados', 'eliminados', 'exportados', 'solo_lectura'])),
            'anexo' => $data['anexo'] ?? null,
            'anexo_llaves' => $data['anexo_llaves'] ?? null,
            'notas' => $data['notas'] ?? null,
            'revisado_el' => now(),
        ]);
        Audit::log('solicitud.revisada', $me, ['folio' => $folio, 'estado' => $data['estado']] + array_intersect_key($data['resumen'], array_flip(['rectificados', 'eliminados', 'exportados'])));

        // Al completarse la última revisión, se avisa a los administradores
        if ($antes > 0 && $solicitud->reviews()->where('estado', 'pendiente')->count() === 0) {
            foreach (User::active()->where('is_admin', true)->get() as $admin) {
                $admin->notify(new SolicitudDatosRevisada($folio, $solicitud->tipoLabel()));
            }
        }

        return response()->json(['ok' => true]);
    }

    public function extend(Request $request, string $folio): JsonResponse
    {
        $admin = $this->admin($request);
        $solicitud = $this->abierta($folio);
        abort_if($solicitud->prorrogada, 422, 'El plazo ya se prorrogó una vez (la ley permite una sola prórroga).');
        abort_if($solicitud->tipo === 'bloqueo', 422, 'El bloqueo temporal no admite prórroga.');
        $data = $request->validate(['motivo' => ['required', 'string', 'min:10', 'max:1000']]);

        $solicitud->update([
            'prorrogada' => true,
            'motivo_prorroga' => $data['motivo'],
            'vence_el' => $solicitud->vence_el->copy()->addDays(config('boveda.solicitudes.prorroga_dias'))->format('Y-m-d'),
        ]);
        Audit::log('solicitud.prorrogada', $admin, ['folio' => $folio]);

        return response()->json(['vence_el' => $solicitud->vence_el->format('Y-m-d')]);
    }

    /** Anexos cifrados de cada revisión, con la llave sellada para este administrador. */
    public function annexes(Request $request, string $folio): JsonResponse
    {
        $admin = $this->admin($request);
        $solicitud = DataRequest::where('folio', $folio)->firstOrFail();

        $anexos = $solicitud->reviews()->with('user:id,name')->get()
            ->filter(fn (DataRequestReview $r) => $r->anexo !== null)
            ->map(fn (DataRequestReview $r) => [
                'user_id' => $r->user_id,
                'nombre' => $r->user?->name,
                'anexo' => $r->anexo,
                'llave' => $r->anexo_llaves[(string) $admin->id] ?? $r->anexo_llaves[$admin->id] ?? null,
            ])->values();

        return response()->json(['anexos' => $anexos])->header('Cache-Control', 'no-store');
    }

    /** El certificado se arma en el navegador; aquí queda constancia de su emisión. */
    public function certificate(Request $request, string $folio): JsonResponse
    {
        $admin = $this->admin($request);
        DataRequest::where('folio', $folio)->firstOrFail();
        Audit::log('solicitud.certificado', $admin, ['folio' => $folio]);

        return response()->json(['ok' => true]);
    }

    public function close(Request $request, string $folio): JsonResponse
    {
        $admin = $this->admin($request);
        $solicitud = $this->abierta($folio);
        $data = $request->validate(['respuesta' => ['required', 'string', 'min:10', 'max:3000']]);

        DB::transaction(function () use ($solicitud, $data, $admin) {
            $solicitud->update(['estado' => 'cerrada', 'respuesta' => $data['respuesta'], 'cerrada_por' => $admin->id, 'cerrada_el' => now()]);
            // la copia de los datos del titular ya no se necesita: se elimina del servidor
            $solicitud->reviews()->update(['anexo' => null, 'anexo_llaves' => null]);
        });
        Audit::log('solicitud.cerrada', $admin, ['folio' => $solicitud->folio, 'pendientes' => $solicitud->reviews()->where('estado', 'pendiente')->count()]);

        return response()->json(['ok' => true]);
    }

    /* ───────── apoyo ───────── */

    private function payload(DataRequest $s, Carbon $hoy): array
    {
        return [
            'folio' => $s->folio,
            'tipo' => $s->tipo,
            'tipo_label' => $s->tipoLabel(),
            'titular' => $s->titular,
            'canal' => $s->canal,
            'recibida_el' => $s->recibida_el->format('Y-m-d'),
            'vence_el' => $s->vence_el->format('Y-m-d'),
            'dias_restantes' => (int) $hoy->diffInDays($s->vence_el->copy()->startOfDay(), false),
            'prorrogada' => $s->prorrogada,
        ];
    }

    private function admin(Request $request): User
    {
        abort_unless($request->user()->is_admin, 403, 'Solo los administradores gestionan solicitudes de derechos.');

        return $request->user();
    }

    private function abierta(string $folio): DataRequest
    {
        $s = DataRequest::where('folio', $folio)->first();
        abort_unless($s, 404, 'La solicitud no existe.');
        abort_if($s->estado !== 'abierta', 422, 'La solicitud ya está cerrada.');

        return $s;
    }
}
