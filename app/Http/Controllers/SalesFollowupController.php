<?php

namespace App\Http\Controllers;

use App\Mail\SeguimientoCliente;
use App\Models\SalesFollowup;
use App\Models\SalesLead;
use App\Models\SalesTemplate;
use App\Support\Audit;
use App\Support\Seguimientos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Ventas → Seguimientos: plantillas (texto base del equipo y versión propia de cada vendedor), cola del día
 * (ver, editar, cancelar, enviar ahora) y el nombre para el saludo de los prospectos existentes.
 */
class SalesFollowupController extends SalesController
{
    /** Plantillas de cada tipo: la de fábrica, la base del equipo y la propia de esta persona. */
    public function templates(Request $request): JsonResponse
    {
        $me = $request->user();
        $rows = SalesTemplate::where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $me->id))->get();
        $out = [];
        foreach (SalesTemplate::tipos() as $tipo => $def) {
            $base = $rows->first(fn ($r) => $r->tipo === $tipo && $r->user_id === null);
            $mia = $rows->first(fn ($r) => $r->tipo === $tipo && $r->user_id === $me->id);
            $out[] = [
                'tipo' => $tipo,
                'nombre' => $def['nombre'],
                'cuando' => $def['cuando'],
                'cola' => (bool) ($def['cola'] ?? true),
                'consentimiento' => (bool) ($def['consentimiento'] ?? false),
                'solo_base' => (bool) ($def['solo_base'] ?? false),
                'activo' => (bool) $base?->activo,
                'defecto' => ['asunto' => $def['asunto'], 'cuerpo' => $def['cuerpo']],
                'base' => ['asunto' => $base->asunto ?? $def['asunto'], 'cuerpo' => $base->cuerpo ?? $def['cuerpo'], 'editada' => $base && ($base->asunto !== $def['asunto'] || $base->cuerpo !== $def['cuerpo'])],
                'mia' => $mia && empty($def['solo_base']) ? ['asunto' => $mia->asunto, 'cuerpo' => $mia->cuerpo] : null,
            ];
        }

        return response()->json([
            'plantillas' => $out,
            'variables' => Seguimientos::VARIABLES,
            'hora' => sprintf('%02d:00', (int) config('ventas.seguimientos.hora', 11)),
            'remitente' => config('mail.from.address'),
        ]);
    }

    /** Guarda el texto base (supervisores; también lo activa o desactiva) o la versión propia. */
    public function saveTemplate(Request $request, string $tipo): JsonResponse
    {
        $me = $request->user();
        $def = SalesTemplate::tipos()[$tipo] ?? abort(404);
        $data = $request->validate([
            'alcance' => ['required', Rule::in(['base', 'mia'])],
            'asunto' => ['required', 'string', 'max:200'],
            'cuerpo' => ['required', 'string', 'max:5000'],
            'activo' => ['nullable', 'boolean'],
        ]);
        $this->checkTemplate($data['asunto'].' '.$data['cuerpo']);

        if ($data['alcance'] === 'base') {
            abort_unless($me->isSalesSupervisor(), 403, 'Solo los supervisores editan el texto base del equipo.');
            $row = SalesTemplate::base($tipo) ?? new SalesTemplate(['tipo' => $tipo, 'user_id' => null]);
            $row->fill(['asunto' => $data['asunto'], 'cuerpo' => $data['cuerpo'], 'editado_por' => $me->id]);
            if (array_key_exists('activo', $data) && $data['activo'] !== null) {
                $row->activo = (bool) $data['activo'];
            }
            $row->save();
            if (! $row->activo) {
                SalesFollowup::where('tipo', $tipo)->where('estado', 'pendiente')->update(['estado' => 'cancelado', 'motivo' => 'Este tipo de seguimiento se desactivó.', 'updated_at' => now()]);
            }
        } else {
            abort_if(! empty($def['solo_base']), 422, 'Este correo usa solo el texto base del equipo.');
            SalesTemplate::updateOrCreate(['tipo' => $tipo, 'user_id' => $me->id], ['asunto' => $data['asunto'], 'cuerpo' => $data['cuerpo'], 'editado_por' => $me->id]);
        }
        Audit::log('ventas.plantilla', $me, ['tipo' => $tipo, 'alcance' => $data['alcance']] + ($data['alcance'] === 'base' ? ['activo' => (bool) SalesTemplate::activo($tipo)] : []));

        return $this->templates($request);
    }

    /** Vuelve al texto base (borra la versión propia) o, en el base, al de fábrica (sin cambiar si está activo). */
    public function resetTemplate(Request $request, string $tipo): JsonResponse
    {
        $me = $request->user();
        $def = SalesTemplate::tipos()[$tipo] ?? abort(404);
        if ($request->query('alcance') === 'base') {
            abort_unless($me->isSalesSupervisor(), 403, 'Solo los supervisores editan el texto base del equipo.');
            SalesTemplate::base($tipo)?->forceFill(['asunto' => $def['asunto'], 'cuerpo' => $def['cuerpo'], 'editado_por' => $me->id])->save();
        } else {
            SalesTemplate::where('tipo', $tipo)->where('user_id', $me->id)->delete();
        }

        return $this->templates($request);
    }

    /** Envía el texto (sin guardar) al correo de quien lo pide, con datos de ejemplo. */
    public function testTemplate(Request $request, string $tipo): JsonResponse
    {
        $me = $request->user();
        abort_unless(isset(SalesTemplate::tipos()[$tipo]), 404);
        $data = $request->validate(['asunto' => ['required', 'string', 'max:200'], 'cuerpo' => ['required', 'string', 'max:5000']]);
        $vars = Seguimientos::sampleVars($me);
        Mail::to($me->email)->send(new SeguimientoCliente(
            '[Prueba] '.Seguimientos::render($data['asunto'], $vars), Seguimientos::render($data['cuerpo'], $vars),
            Seguimientos::remitente($tipo === 'acuse' ? null : $me), $me->email, $me->name, Seguimientos::bajaUrl($me->email),
        ));

        return response()->json(['ok' => true, 'para' => $me->email]);
    }

    /** Vista previa de un seguimiento de la cola, tal como saldrá. */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $f = $this->followup($request, $uuid);
        $c = Seguimientos::contenido($f);

        return response()->json([
            'seguimiento' => $f->payload(),
            'para' => Seguimientos::mask(Seguimientos::correo($f->lead)),
            'remitente' => Seguimientos::remitente($c['owner']).' <'.config('mail.from.address').'>',
            'responder_a' => $c['owner']?->email,
            'asunto' => $c['asunto'],
            'cuerpo' => $c['cuerpo'],
            'aviso' => $f->estado === 'pendiente' ? Seguimientos::validar($f) : null,
        ]);
    }

    public function edit(Request $request, string $uuid): JsonResponse
    {
        $f = $this->followup($request, $uuid);
        abort_unless($f->estado === 'pendiente', 422, 'Este correo ya no está en la cola.');
        $data = $request->validate(['asunto' => ['required', 'string', 'max:200'], 'cuerpo' => ['required', 'string', 'max:5000']]);
        $f->forceFill(['asunto' => $data['asunto'], 'cuerpo' => $data['cuerpo'], 'editado_por' => $request->user()->id])->save();

        return response()->json(['seguimiento' => $f->payload()]);
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $f = $this->followup($request, $uuid);
        abort_unless(in_array($f->estado, ['pendiente', 'error'], true), 422, 'Este correo ya no está en la cola.');
        $f->forceFill(['estado' => 'cancelado', 'motivo' => "Cancelado por {$me->name}."])->save();
        Audit::log('ventas.seguimiento_cancelado', $me, ['prospecto' => $f->lead->uuid, 'tipo' => $f->tipo]);

        return response()->json(['seguimiento' => $f->payload()]);
    }

    public function sendNow(Request $request, string $uuid): JsonResponse
    {
        $me = $request->user();
        $f = $this->followup($request, $uuid);
        abort_unless(in_array($f->estado, ['pendiente', 'error'], true), 422, 'Este correo ya no está en la cola.');
        if ($motivo = Seguimientos::validar($f)) {
            abort(422, $motivo);
        }
        abort_unless(Seguimientos::enviar($f, $me), 502, 'El servidor de correo no aceptó el envío. Inténtalo más tarde.');

        return response()->json(['seguimiento' => $f->fresh(['lead.list', 'quote'])->payload()]);
    }

    /** Nombre e institución para el saludo, que el navegador toma de las fichas descifradas (prospectos ya existentes). */
    public function greetings(Request $request): JsonResponse
    {
        $me = $request->user();
        $data = $request->validate([
            'saludos' => ['required', 'array', 'max:500'],
            'saludos.*.uuid' => ['required', 'uuid'],
            'saludos.*.nombre' => ['nullable', 'string', 'max:120'],
            'saludos.*.institucion' => ['nullable', 'string', 'max:160'],
        ]);
        $leads = SalesLead::whereIn('uuid', array_column($data['saludos'], 'uuid'))->where('contacto_canal', 'correo')->with('list')->get()->keyBy('uuid');
        $n = 0;
        foreach ($data['saludos'] as $s) {
            $lead = $leads[$s['uuid']] ?? null;
            if (! $lead || $lead->list->kind !== 'leads' || ! $this->canEdit($me, $lead->list)) {
                continue;
            }
            $clean = fn ($v) => ($v = trim(preg_replace('/\s+/u', ' ', (string) $v))) === '' ? null : $v;
            $lead->forceFill(['saludo_nombre' => $clean($s['nombre'] ?? null), 'saludo_institucion' => $clean($s['institucion'] ?? null)]);
            $lead->timestamps = false;   // no cuenta como movimiento del prospecto
            $lead->save();
            $n++;
        }

        return response()->json(['actualizados' => $n]);
    }

    private function followup(Request $request, string $uuid): SalesFollowup
    {
        $f = SalesFollowup::where('uuid', $uuid)->with(['lead.list', 'quote'])->first();
        abort_unless($f && $f->lead && $this->canEdit($request->user(), $f->lead->list), 404, 'El seguimiento no existe.');

        return $f;
    }

    /** Variables desconocidas o corchetes sin cerrar: mejor avisar antes que enviar "{nombr}" a un cliente. */
    private function checkTemplate(string $text): void
    {
        preg_match_all('/\{(\w+)\}/', $text, $m);
        $unknown = array_diff(array_unique($m[1]), Seguimientos::VARIABLES);
        abort_if($unknown !== [], 422, 'Variable desconocida: {'.implode('}, {', $unknown).'}. Usa: {'.implode('}, {', Seguimientos::VARIABLES).'}.');
        abort_if(substr_count($text, '[[') !== substr_count($text, ']]'), 422, 'Hay un [[ sin su ]] (o al revés).');
    }
}
