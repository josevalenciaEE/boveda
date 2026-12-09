<?php

namespace App\Http\Controllers;

use App\Models\Calendar;
use App\Models\CalendarAccess;
use App\Models\CalendarInvitation;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Notifications\CalendarioCompartido;
use App\Notifications\InvitacionCalendarioSolicitada;
use App\Services\TaskService;
use App\Support\Audit;
use App\Support\CryptoRules;
use App\Support\EmailIndex;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Calendario. Cada persona tiene una agenda; la comparte (ver / editar) con quien quiera.
 * Las tareas se cifran con su propia llave, envuelta con la llave de la agenda y sellada para
 * cada responsable: así un responsable ve la tarea aunque no tenga acceso a la agenda.
 *
 * Permisos sobre una tarea:
 *  - ver: dueño de la agenda, personas con acceso a la agenda, responsables
 *  - editar (contenido, fecha, responsables, eliminar): dueño y personas con permiso "edit"
 *  - cambiar estado y subir adjuntos: lo anterior + responsables
 */
class CalendarController extends Controller
{
    private const MAX_META = 20000;
    private const MAX_RANGE_DAYS = 400;

    public function page(Request $request): View
    {
        return view('calendario.index', ['config' => [
            'keys_url' => route('cuenta.llaves'),
            'recipients_url' => route('items.recipients', ['modulo' => 'calendario']),
            'auto_lock_minutes' => config('boveda.auto_lock_minutes'),
            'me' => $request->user()->id,
            'me_name' => $request->user()->name,
            'rendered_at' => now()->timestamp,   // si la página viene de la copia sin conexión, será antigua
            'statuses' => Task::STATUSES,
            'adjuntos' => [
                'dias' => config('boveda.adjuntos.dias'),
                'max_mb' => config('boveda.adjuntos.max_mb'),
                'max_por_tarea' => config('boveda.adjuntos.max_por_tarea'),
                'extensiones' => config('boveda.adjuntos.extensiones'),
            ],
        ]]);
    }

    /* ───────── agendas ───────── */

    public function state(Request $request): JsonResponse
    {
        $user = $request->user();
        $own = Calendar::where('owner_id', $user->id)->with('accesses.user:id,name,email,public_key,status')->first();

        $shared = CalendarAccess::where('user_id', $user->id)->with('calendar.owner:id,name')->get()
            ->map(fn (CalendarAccess $a) => [
                'uuid' => $a->calendar->uuid,
                'meta_ciphertext' => $a->calendar->meta_ciphertext,
                'revision' => $a->calendar->revision,
                'sealed_key' => $a->sealed_key,
                'permission' => $a->permission,
                'owner_name' => $a->calendar->owner->name,
            ])->values();

        $invitations = $own ? CalendarInvitation::where('calendar_id', $own->id)
            ->whereIn('status', [CalendarInvitation::PENDING, CalendarInvitation::APPROVED, CalendarInvitation::REJECTED])
            ->with('user:id,status,public_key')->latest()->get()
            ->map(fn (CalendarInvitation $i) => [
                'id' => $i->id,
                'name' => $i->name,
                'email' => $i->email,
                'permission' => $i->permission,
                'status' => $i->status,
                // aprobada y ya activada: el navegador del dueño sella la llave y completa el acceso
                'ready' => $i->status === CalendarInvitation::APPROVED && $i->user?->isActive() && (bool) $i->user->public_key,
                'user_id' => $i->user_id,
                'public_key' => $i->status === CalendarInvitation::APPROVED && $i->user?->isActive() ? $i->user->public_key : null,
            ])->values() : [];

        return response()->json([
            'own' => $own ? [
                'uuid' => $own->uuid,
                'meta_ciphertext' => $own->meta_ciphertext,
                'owner_key' => $own->owner_key,
                'revision' => $own->revision,
                'shares' => $own->accesses->map(fn (CalendarAccess $a) => [
                    'user_id' => $a->user_id,
                    'name' => $a->user->name,
                    'email' => $a->user->email,
                    'active' => $a->user->isActive(),
                    'permission' => $a->permission,
                ])->values(),
            ] : null,
            'shared' => $shared,
            'invitations' => $invitations,
            'digest' => (bool) $user->calendar_digest,
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (Calendar::where('owner_id', $user->id)->exists()) {
            return response()->json(['message' => 'Ya tienes una agenda.'], 409);
        }
        $data = $request->validate([
            'uuid' => ['required', 'uuid', 'unique:calendars,uuid'],
            'meta_ciphertext' => CryptoRules::envelope(self::MAX_META),
            'owner_key' => CryptoRules::envelope(200),
        ]);
        Calendar::create($data + ['owner_id' => $user->id]);
        Audit::log('calendario.creado', $user);

        return response()->json(['uuid' => $data['uuid'], 'revision' => 1], 201);
    }

    /** Nombre y etiquetas: solo el dueño. */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $cal = $this->ownCalendar($request, $uuid);
        $data = $request->validate([
            'meta_ciphertext' => CryptoRules::envelope(self::MAX_META),
            'revision' => ['required', 'integer'],
        ]);
        $ok = Calendar::where('id', $cal->id)->where('revision', $data['revision'])
            ->update(['meta_ciphertext' => $data['meta_ciphertext'], 'revision' => $data['revision'] + 1, 'updated_at' => now()]);
        if (! $ok) {
            return response()->json(['message' => 'La agenda cambió en otra pestaña. Recarga la página.', 'conflict' => true], 409);
        }
        Audit::log('calendario.editado', $request->user());

        return response()->json(['revision' => $data['revision'] + 1]);
    }

    public function share(Request $request, string $uuid): JsonResponse
    {
        $cal = $this->ownCalendar($request, $uuid);
        $owner = $request->user();
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::notIn([$owner->id])],
            'sealed_key' => CryptoRules::rsa(),
            'permission' => ['required', Rule::in(['view', 'edit'])],
        ]);
        $recipient = User::active()->whereNotNull('public_key')->find($data['user_id']);
        abort_unless($recipient, 422, 'La persona no existe o su cuenta no está activa.');
        abort_unless($recipient->hasModule('calendario'), 422, 'Esa persona no tiene asignado el módulo Calendario.');

        $existed = CalendarAccess::where('calendar_id', $cal->id)->where('user_id', $recipient->id)->exists();
        CalendarAccess::updateOrCreate(
            ['calendar_id' => $cal->id, 'user_id' => $recipient->id],
            ['sealed_key' => $data['sealed_key'], 'permission' => $data['permission'], 'granted_by' => $owner->id],
        );
        Audit::log('calendario.compartido', $owner, ['con' => $recipient->id, 'permiso' => $data['permission']]);
        if (! $existed) {
            $recipient->notify(new CalendarioCompartido($owner->name, $data['permission']));
        }

        return response()->json(['ok' => true]);
    }

    public function revoke(Request $request, string $uuid): JsonResponse
    {
        $cal = $this->ownCalendar($request, $uuid);
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        CalendarAccess::where('calendar_id', $cal->id)->where('user_id', $data['user_id'])->delete();
        Audit::log('calendario.acceso_revocado', $request->user(), ['a' => (int) $data['user_id']]);

        return response()->json(['ok' => true]);
    }

    /** Persona sin cuenta: queda pendiente hasta que un administrador apruebe crearle la cuenta. */
    public function invite(Request $request, string $uuid): JsonResponse
    {
        $cal = $this->ownCalendar($request, $uuid);
        $owner = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'permission' => ['required', Rule::in(['view', 'edit'])],
        ]);
        $email = mb_strtolower(trim($data['email']));

        $existing = User::findByEmail($email);
        if ($existing && $existing->status !== User::STATUS_INVITED) {
            return response()->json(['message' => 'Esa persona ya tiene cuenta: elígela en la lista de personas.', 'errors' => ['email' => ['Ya tiene cuenta en la plataforma.']]], 422);
        }
        $dup = CalendarInvitation::where('calendar_id', $cal->id)->where('email_hash', EmailIndex::hash($email))
            ->whereIn('status', [CalendarInvitation::PENDING, CalendarInvitation::APPROVED])->exists();
        if ($dup) {
            return response()->json(['message' => 'Ya hay una invitación en curso para ese correo.'], 422);
        }

        $inv = CalendarInvitation::create([
            'calendar_id' => $cal->id, 'requested_by' => $owner->id, 'name' => trim($data['name']),
            'email' => $email, 'permission' => $data['permission'], 'status' => CalendarInvitation::PENDING,
        ]);
        Audit::log('calendario.invitacion_solicitada', $owner, ['invitado' => $inv->name]);
        Notification::send(User::active()->where('is_admin', true)->get(), new InvitacionCalendarioSolicitada($owner->name, $inv->name, $email));

        return response()->json(['id' => $inv->id], 201);
    }

    public function cancelInvitation(Request $request, CalendarInvitation $invitation): JsonResponse
    {
        $this->ownInvitation($request, $invitation);
        $invitation->delete();
        Audit::log('calendario.invitacion_cancelada', $request->user(), ['invitado' => $invitation->name]);

        return response()->json(['ok' => true]);
    }

    /** Tras la activación del invitado, el navegador del dueño entrega la llave sellada. */
    public function completeInvitation(Request $request, CalendarInvitation $invitation): JsonResponse
    {
        $cal = $this->ownInvitation($request, $invitation);
        $data = $request->validate(['sealed_key' => CryptoRules::rsa()]);
        $user = $invitation->user;
        abort_unless($invitation->status === CalendarInvitation::APPROVED && $user?->isActive() && $user->public_key, 409, 'La persona aún no activa su cuenta.');
        abort_unless($user->hasModule('calendario'), 409, 'Esa persona no tiene asignado el módulo Calendario.');

        CalendarAccess::updateOrCreate(
            ['calendar_id' => $cal->id, 'user_id' => $user->id],
            ['sealed_key' => $data['sealed_key'], 'permission' => $invitation->permission, 'granted_by' => $request->user()->id],
        );
        $invitation->forceFill(['status' => CalendarInvitation::COMPLETED])->save();
        Audit::log('calendario.compartido', $request->user(), ['con' => $user->id, 'permiso' => $invitation->permission]);
        $user->notify(new CalendarioCompartido($request->user()->name, $invitation->permission));

        return response()->json(['ok' => true]);
    }

    public function digest(Request $request): JsonResponse
    {
        $data = $request->validate(['digest' => ['required', 'boolean']]);
        $request->user()->forceFill(['calendar_digest' => $data['digest']])->save();

        return response()->json(['digest' => $data['digest']]);
    }

    public function exported(Request $request): JsonResponse
    {
        $data = $request->validate([
            'formato' => ['required', Rule::in(['csv', 'txt', 'pdf'])],
            'cantidad' => ['required', 'integer', 'min:0'],
        ]);
        Audit::log('calendario.exportado', $request->user(), ['formato' => $data['formato'], 'tareas' => $data['cantidad']]);

        return response()->json(['ok' => true]);
    }

    /* ───────── tareas ───────── */

    /** Tareas visibles en un rango, más las abiertas y vencidas (para "Atrasadas"). */
    public function tasks(Request $request, TaskService $svc): JsonResponse
    {
        $data = $request->validate(['desde' => ['required', 'date'], 'hasta' => ['required', 'date', 'after:desde']]);
        $from = Carbon::parse($data['desde'])->utc();
        $to = Carbon::parse($data['hasta'])->utc();
        abort_if($from->diffInDays($to) > self::MAX_RANGE_DAYS, 422, 'El rango de fechas es demasiado amplio.');

        return response()->json([
            'tasks' => $svc->payloads($svc->visibleBetween($request->user(), $from, $to), $request->user()),
        ])->header('Cache-Control', 'no-store');
    }

    /** Una tarea puntual (enlaces de los correos), con sus subtareas visibles. */
    public function showTask(Request $request, string $uuid, TaskService $svc): JsonResponse
    {
        $user = $request->user();
        $task = $this->findTask($uuid, $svc);
        $children = Task::where('parent_id', $task->id)->with('calendar')->orderBy('starts_at')->get()
            ->filter(fn (Task $c) => $svc->access($c, $user)['view'])->values();

        return response()->json([
            'task' => $svc->payloads(collect([$task]), $user)->first(),
            'subtasks' => $svc->payloads($children, $user),
        ])->header('Cache-Control', 'no-store');
    }

    public function storeTask(Request $request, TaskService $svc): JsonResponse
    {
        $data = $request->validate(array_merge($svc->createRules(), ['uuid' => ['required', 'uuid', 'unique:tasks,uuid']]));
        $task = $svc->create($request->user(), $data);

        return response()->json(['uuid' => $task->uuid, 'revision' => 1], 201);
    }

    public function updateTask(Request $request, string $uuid, TaskService $svc): JsonResponse
    {
        $task = $this->findTask($uuid, $svc);
        abort_unless($svc->access($task, $request->user())['edit'], 403, 'No puedes editar esta tarea.');
        $data = $request->validate($svc->rules() + ['revision' => ['required', 'integer']]);
        if (! $svc->update($request->user(), $task, $data, (int) $data['revision'])) {
            return response()->json(['message' => 'Otra persona modificó esta tarea. Se recargó la versión más reciente.', 'conflict' => true], 409);
        }

        return response()->json(['revision' => $task->fresh()->revision]);
    }

    /** Cambio rápido de estado: también lo pueden hacer los responsables. */
    public function setStatus(Request $request, string $uuid, TaskService $svc): JsonResponse
    {
        $task = $this->findTask($uuid, $svc);
        abort_unless($svc->access($task, $request->user())['status'], 403, 'No puedes cambiar el estado de esta tarea.');
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(Task::STATUSES))]]);
        $svc->setStatus($request->user(), $task, $data['status']);
        $task->refresh();

        return response()->json(['revision' => $task->revision, 'status' => $task->status]);
    }

    public function destroyTask(Request $request, string $uuid, TaskService $svc): JsonResponse
    {
        $svc->delete($request->user(), $this->findTask($uuid, $svc));

        return response()->json(['ok' => true]);
    }

    /* ───────── adjuntos ───────── */

    public function upload(Request $request, string $uuid, TaskService $svc): JsonResponse
    {
        $user = $request->user();
        $task = $this->findTask($uuid, $svc);
        abort_unless($svc->access($task, $user)['status'], 403, 'No puedes adjuntar archivos a esta tarea.');
        $maxKb = config('boveda.adjuntos.max_mb') * 1024 + 1;   // +1 KB por el IV y la etiqueta del cifrado
        $data = $request->validate([
            'uuid' => ['required', 'uuid', 'unique:task_attachments,uuid'],
            'meta_ciphertext' => CryptoRules::envelope(2000),
            'archivo' => ['required', 'file', 'max:'.$maxKb],
        ]);
        try {
            $att = $svc->attach($user, $task, $request->file('archivo'), $data['uuid'], $data['meta_ciphertext']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($svc->attachmentPayload($att), 201);
    }

    public function download(Request $request, string $uuid, TaskService $svc): StreamedResponse
    {
        $att = TaskAttachment::where('uuid', $uuid)->with('task.calendar')->firstOrFail();
        abort_unless($svc->access($att->task, $request->user())['view'], 404);

        return $this->streamAttachment($att);
    }

    /** Respuesta segura: siempre binario, sin interpretar, sin caché. */
    public static function streamAttachment(TaskAttachment $att): StreamedResponse
    {
        abort_unless($att->expires_at->isFuture() && Storage::disk('local')->exists($att->path), 410, 'El adjunto venció y fue eliminado.');

        return Storage::disk('local')->download($att->path, 'adjunto-cifrado.bin', [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function destroyAttachment(Request $request, string $uuid, TaskService $svc): JsonResponse
    {
        $user = $request->user();
        $att = TaskAttachment::where('uuid', $uuid)->with('task.calendar')->firstOrFail();
        $access = $svc->access($att->task, $user);
        abort_unless($access['edit'] || ($access['status'] && $att->uploaded_by === $user->id), 403, 'No puedes eliminar este adjunto.');
        $att->delete();
        Audit::log('adjunto.eliminado', $user, ['tarea' => $att->task->uuid]);

        return response()->json(['ok' => true]);
    }

    /* ───────── apoyo ───────── */

    private function findTask(string $uuid, TaskService $svc): Task
    {
        $task = $svc->findVisible($uuid, request()->user());
        abort_unless($task, 404, 'La tarea no existe.');

        return $task;
    }

    private function ownCalendar(Request $request, string $uuid): Calendar
    {
        $cal = Calendar::where('uuid', $uuid)->first();
        abort_unless($cal && $cal->owner_id === (int) $request->user()->id, 404, 'La agenda no existe.');

        return $cal;
    }

    private function ownInvitation(Request $request, CalendarInvitation $invitation): Calendar
    {
        $cal = $invitation->calendar;
        abort_unless($cal && $cal->owner_id === (int) $request->user()->id, 404);

        return $cal;
    }
}
