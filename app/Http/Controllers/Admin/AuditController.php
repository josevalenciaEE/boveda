<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\User;
use App\Services\SecurityMonitor;
use App\Services\SystemStats;
use App\Support\Audit;
use App\Support\AuditEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Auditoría (solo administradores): bitácora, estadísticas y seguridad. */
class AuditController extends Controller
{
    /* ───────── Bitácora ───────── */

    public function log(Request $request): View
    {
        $this->validateFilters($request);
        $logs = $this->filtered($request)->orderByDesc('id')->simplePaginate(50)->withQueryString();
        $names = $this->namesFor($logs->getCollection());

        return view('admin.auditoria.bitacora', [
            'logs' => $logs,
            'descriptions' => $logs->getCollection()->mapWithKeys(fn ($r) => [$r->id => $this->describe($r, $names)])->all(),
            'users' => User::orderBy('name')->get(['id', 'name']),
            'events' => AuditEvents::EVENTS,
            'categories' => AuditEvents::CATEGORIES,
            'f' => $request->only(['desde', 'hasta', 'usuario', 'categoria', 'evento', 'ip']),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->validateFilters($request);
        $query = $this->filtered($request)->orderBy('id');
        Audit::log('auditoria.exportada', null, ['filtros' => array_filter($request->only(['desde', 'hasta', 'usuario', 'categoria', 'evento', 'ip']))], $request->user());
        $tz = config('boveda.zona_horaria');
        $file = 'bitacora-'.now()->timezone($tz)->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query, $tz) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM para que Excel lea los acentos
            fputcsv($out, ['ID', 'Fecha', 'Categoría', 'Nivel', 'Acción', 'Evento', 'Usuario afectado', 'Realizado por', 'Registro', 'IP', 'Navegador', 'Ruta'], ';');
            $query->chunk(500, function ($rows) use ($out, $tz) {
                $names = $this->namesFor($rows);
                foreach ($rows as $r) {
                    fputcsv($out, [
                        $r->id,
                        $r->created_at->timezone($tz)->format('Y-m-d H:i:s'),
                        AuditEvents::CATEGORIES[AuditEvents::category($r->event)] ?? '',
                        AuditEvents::level($r->event),
                        AuditEvents::label($r->event),
                        $r->event,
                        $r->user_label ?? '',
                        $r->actor_label ?? '',
                        $this->describe($r, $names),
                        $r->ip_address ?? '',
                        AuditEvents::device($r->user_agent),
                        $r->route ?? '',
                    ], ';');
                }
            });
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /* ───────── Estadísticas ───────── */

    public function stats(SystemStats $stats): View
    {
        $server = $stats->server();
        $app = $stats->app();
        $activity = $stats->activity();

        return view('admin.auditoria.estadisticas', [
            'server' => $server,
            'app' => $app,
            'activity' => $activity,
            'daily' => $stats->dailyLogins(),
            'checks' => $stats->checks($app, $activity, $server),
        ]);
    }

    /* ───────── Seguridad ───────── */

    public function security(SecurityMonitor $monitor): View
    {
        return view('admin.auditoria.seguridad', [
            'alerts' => $monitor->alerts(),
            'day' => $monitor->counts(now()->subDay()),
            'week' => $monitor->counts(now()->subDays(7)),
            'ips' => $monitor->topFailingIps(),
            'events' => AuditLog::whereIn('event', AuditEvents::ofCategory('seguridad'))->orderByDesc('id')->limit(25)->get(),
            'incidents' => Incident::orderByRaw("CASE status WHEN 'abierto' THEN 0 WHEN 'en_curso' THEN 1 ELSE 2 END")->orderByDesc('detected_at')->get(),
        ]);
    }

    public function createIncident(Request $request): View
    {
        $incident = new Incident([
            'title' => $request->query('titulo'),
            'description' => $request->query('detalle'),
            'severity' => in_array($request->query('nivel'), array_keys(Incident::SEVERITIES), true) ? $request->query('nivel') : 'media',
            'source' => $request->query('origen'),
            'detected_at' => now(),
            'status' => 'abierto',
        ]);

        return view('admin.auditoria.incidente', ['incident' => $incident]);
    }

    public function storeIncident(Request $request): RedirectResponse
    {
        $data = $this->validateIncident($request);
        $me = $request->user();
        $incident = Incident::create($data + ['created_by' => $me->id, 'created_by_label' => $me->name.' <'.$me->email.'>']);
        Audit::log('incidente.registrado', null, ['incidente' => $incident->id, 'nivel' => $incident->severity], $me);

        return redirect()->route('admin.auditoria.seguridad')->with('ok', "Se registró el incidente #{$incident->id}.");
    }

    public function editIncident(Incident $incident): View
    {
        return view('admin.auditoria.incidente', ['incident' => $incident]);
    }

    public function updateIncident(Request $request, Incident $incident): RedirectResponse
    {
        $incident->update($this->validateIncident($request));
        Audit::log('incidente.actualizado', null, ['incidente' => $incident->id, 'estado' => $incident->status], $request->user());

        return redirect()->route('admin.auditoria.seguridad')->with('ok', "Se actualizó el incidente #{$incident->id}.");
    }

    /* ───────── apoyo ───────── */

    private function validateIncident(Request $request): array
    {
        $tz = config('boveda.zona_horaria');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:10000'],
            'severity' => ['required', 'in:'.implode(',', array_keys(Incident::SEVERITIES))],
            'status' => ['required', 'in:'.implode(',', array_keys(Incident::STATUSES))],
            'detected_at' => ['required', 'date'],
            'data_affected' => ['nullable', 'string', 'max:2000'],
            'subjects_affected' => ['nullable', 'integer', 'min:0'],
            'sensitive_data' => ['nullable', 'boolean'],
            'reasonable_risk' => ['nullable', 'boolean'],
            'agency_notified_at' => ['nullable', 'date'],
            'subjects_notified_at' => ['nullable', 'date'],
            'measures' => ['nullable', 'string', 'max:10000'],
            'source' => ['nullable', 'string', 'max:120'],
        ]);
        foreach (['detected_at', 'agency_notified_at', 'subjects_notified_at'] as $k) {
            $data[$k] = filled($data[$k] ?? null) ? Carbon::parse($data[$k], $tz)->utc() : null;
        }
        $data['sensitive_data'] = (bool) ($data['sensitive_data'] ?? false);
        $data['reasonable_risk'] = (bool) ($data['reasonable_risk'] ?? false);

        return $data;
    }

    private function validateFilters(Request $request): void
    {
        $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
            'usuario' => ['nullable', 'integer'],
            'categoria' => ['nullable', 'string', 'max:40'],
            'evento' => ['nullable', 'string', 'max:60'],
            'ip' => ['nullable', 'string', 'max:45'],
        ]);
    }

    private function filtered(Request $request): Builder
    {
        $tz = config('boveda.zona_horaria');
        $q = AuditLog::query();
        if ($d = $request->date('desde')) {
            $q->where('created_at', '>=', Carbon::parse($d->format('Y-m-d'), $tz)->startOfDay()->utc());
        }
        if ($d = $request->date('hasta')) {
            $q->where('created_at', '<=', Carbon::parse($d->format('Y-m-d'), $tz)->endOfDay()->utc());
        }
        if ($u = $request->integer('usuario')) {
            $q->where(fn ($w) => $w->where('user_id', $u)->orWhere('actor_id', $u));
        }
        if (($c = $request->string('categoria')->toString()) && isset(AuditEvents::CATEGORIES[$c])) {
            $q->whereIn('event', AuditEvents::ofCategory($c));
        }
        if (($e = $request->string('evento')->toString()) && isset(AuditEvents::EVENTS[$e])) {
            $q->where('event', $e);
        }
        if ($ip = $request->string('ip')->trim()->toString()) {
            $q->where('ip_address', 'like', $ip.'%');
        }

        return $q;
    }

    /** Nombres de personas mencionadas en los metadatos (p. ej. "compartido con"). */
    private function namesFor($rows): array
    {
        $ids = collect($rows)->flatMap(fn ($r) => array_filter([$r->meta['con'] ?? null, $r->meta['a'] ?? null]))->unique()->all();

        return $ids ? User::whereIn('id', $ids)->pluck('name', 'id')->all() : [];
    }

    /** Descripción legible de los metadatos de un evento. */
    public function describe(AuditLog $r, array $names): string
    {
        $m = $r->meta ?? [];
        $parts = [];
        if (isset($m['item'])) {
            $parts[] = 'Producto '.substr($m['item'], 0, 8);
        }
        if (isset($m['lista'])) {
            $parts[] = 'Lista '.substr($m['lista'], 0, 8);
        }
        if (! empty($m['agregados'])) {
            $parts[] = 'agregó: '.implode(', ', array_map(fn ($k) => config("modulos.$k.nombre", $k), $m['agregados']));
        }
        if (! empty($m['quitados'])) {
            $parts[] = 'quitó: '.implode(', ', array_map(fn ($k) => config("modulos.$k.nombre", $k), $m['quitados']));
        }
        if (array_key_exists('rol_a', $m)) {
            $rol = fn ($r) => $r ? ucfirst($r) : 'sin Ventas';
            $parts[] = 'rol en Ventas: '.$rol($m['rol_de'] ?? null).' → '.$rol($m['rol_a']);
        }
        if (isset($m['sitio'])) {
            $parts[] = 'sitio '.config("buzon.sitios.{$m['sitio']}.nombre", $m['sitio']);
        }
        if (isset($m['prospecto'])) {
            $parts[] = 'Prospecto '.substr($m['prospecto'], 0, 8);
        }
        if (isset($m['etapa_de'], $m['etapa_a'])) {
            $parts[] = config("ventas.etapas.{$m['etapa_de']}.nombre", $m['etapa_de']).' → '.config("ventas.etapas.{$m['etapa_a']}.nombre", $m['etapa_a']);
        }
        if (isset($m['via'])) {
            $parts[] = ($m['cantidad'] ?? 0).' prospecto(s)'.($m['via'] === 'organizacion' ? ' con la llave de la organización' : ' por supervisor');
        }
        if (isset($m['tarea'])) {
            $parts[] = 'Tarea '.substr($m['tarea'], 0, 8);
        }
        if (isset($m['principal'])) {
            $parts[] = 'subtarea de '.substr($m['principal'], 0, 8);
        }
        if (isset($m['dispositivo'])) {
            $parts[] = 'dispositivo: '.$m['dispositivo'];
        }
        if (isset($m['cambios'])) {
            $parts[] = $m['cambios'].' cambio(s)'.(! empty($m['conflictos']) ? ', '.$m['conflictos'].' conflicto(s)' : '');
        }
        if (($m['origen'] ?? null) === 'sin conexión') {
            $parts[] = 'registrado sin conexión';
        }
        if (isset($m['de'], $m['estado'])) {
            $parts[] = \App\Models\Task::statusLabel($m['de']).' → '.\App\Models\Task::statusLabel($m['estado']);
        } elseif (isset($m['estado'])) {
            $parts[] = 'estado '.\App\Models\Task::statusLabel($m['estado']);
        }
        if (isset($m['responsables'])) {
            $parts[] = $m['responsables'].' responsable(s)';
        }
        if (isset($m['bytes'])) {
            $parts[] = number_format($m['bytes'] / 1048576, 1, ',', '.').' MB';
        }
        if (isset($m['invitado'])) {
            $parts[] = 'invitado: '.$m['invitado'];
        }
        if (isset($m['tareas'])) {
            $parts[] = $m['tareas'].' tarea(s)';
        }
        if (isset($m['nuevos']) || isset($m['actualizados'])) {
            $parts[] = ($m['nuevos'] ?? 0).' nuevo(s), '.($m['actualizados'] ?? 0).' actualizado(s)'.(isset($m['origen']) ? ' vía '.$m['origen'] : '');
        }
        if (isset($m['cantidad']) && ! isset($m['via'])) {
            $parts[] = $m['cantidad'].' registro(s)';
        }
        if (isset($m['registros'])) {
            $parts[] = $m['registros'].' registro(s)';
        }
        if (isset($m['formato'])) {
            $parts[] = 'formato '.strtoupper($m['formato']);
        }
        if (isset($m['listas'])) {
            $parts[] = $m['listas'].' base(s) de datos';
        }
        if (isset($m['con'])) {
            $parts[] = 'con '.($names[$m['con']] ?? 'usuario #'.$m['con']).(isset($m['permiso']) ? ' ('.($m['permiso'] === 'edit' ? 'ver y editar' : 'solo ver').')' : '');
        }
        if (isset($m['a'])) {
            $parts[] = 'a '.($names[$m['a']] ?? 'usuario #'.$m['a']);
        }
        if (isset($m['productos'])) {
            $parts[] = $m['productos'].' producto(s)';
        }
        if (isset($m['paso'])) {
            $parts[] = 'paso: '.$m['paso'];
        }
        if (isset($m['campos'])) {
            $parts[] = 'campos: '.(implode(', ', (array) $m['campos']) ?: 'ninguno');
        }
        if (isset($m['tipo']) && is_array($seg = config("ventas.seguimientos.tipos.{$m['tipo']}"))) {
            $parts[] = $seg['nombre'].(isset($m['alcance']) ? ($m['alcance'] === 'base' ? ' (texto base'.(isset($m['activo']) ? ($m['activo'] ? ', activo' : ', inactivo') : '').')' : ' (versión propia)') : '');
        } elseif (isset($m['tipo'])) {
            $parts[] = 'enlace de '.$m['tipo'];
        }
        if (isset($m['titulo'])) {
            $parts[] = '«'.$m['titulo'].'»';
        }
        if (isset($m['folio'])) {
            $parts[] = (str_starts_with($m['folio'], 'SOL-') ? 'solicitud ' : 'cotización ').$m['folio'];
        }
        if (! empty($m['rectificados'])) {
            $parts[] = $m['rectificados'].' rectificado(s)';
        }
        if (! empty($m['eliminados'])) {
            $parts[] = $m['eliminados'].' eliminado(s)';
        }
        if (isset($m['busqueda'])) {
            $parts[] = 'búsqueda '.$m['busqueda'];
        }
        if (isset($m['dias'])) {
            $parts[] = $m['dias'].' día(s) por completar';
        }
        if (isset($m['ruta'])) {
            $parts[] = $m['ruta'];
        }
        if (isset($m['navegador'])) {
            $parts[] = $m['navegador'];
        }
        if (isset($m['incidente'])) {
            $parts[] = 'incidente #'.$m['incidente'];
        }
        if (isset($m['admin'])) {
            $parts[] = $m['admin'] ? 'como administrador' : 'como usuario';
        }

        return implode(' · ', $parts) ?: '—';
    }
}
