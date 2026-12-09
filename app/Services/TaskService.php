<?php

namespace App\Services;

use App\Models\Calendar;
use App\Models\CalendarAccess;
use App\Models\Task;
use App\Models\TaskAssignee;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Notifications\TareaAsignada;
use App\Notifications\TareaEstadoCambiado;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Reglas de negocio de las tareas, compartidas por el calendario web y la sincronización sin conexión.
 *
 * Permisos sobre una tarea:
 *  - ver: dueño de la agenda, personas con acceso a la agenda, responsables
 *  - editar (contenido, fecha, responsables, subtareas, eliminar): dueño y personas con permiso "edit"
 *  - cambiar estado y subir adjuntos: lo anterior + responsables
 *
 * Subtareas: un solo nivel. Viven en la agenda de su tarea principal y tienen su propia llave.
 * $at = momento real del cambio (en el teléfono, si se hizo sin conexión).
 */
class TaskService
{
    public const MAX_TASK = 40000;

    public const OFFLINE = 'sin conexión';

    public function rules(): array
    {
        return [
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'all_day' => ['nullable', 'boolean'],
            'status' => ['required', Rule::in(array_keys(Task::STATUSES))],
            'ciphertext' => CryptoRules::envelope(self::MAX_TASK),
            'calendar_key' => CryptoRules::envelope(200),
            'assignees' => ['present', 'array', 'max:'.Task::MAX_ASSIGNEES],
            'assignees.*' => CryptoRules::rsa(),
        ];
    }

    public function createRules(): array
    {
        return $this->rules() + [
            'uuid' => ['required', 'uuid'],
            'calendar' => ['required_without:parent', 'nullable', 'uuid'],
            'parent' => ['nullable', 'uuid'],
        ];
    }

    /* ───────── permisos ───────── */

    /** @return Collection<int, string> calendar_id => owner|edit|view */
    public function permissions(User $user): Collection
    {
        $perms = CalendarAccess::where('user_id', $user->id)->pluck('permission', 'calendar_id');
        if ($own = Calendar::where('owner_id', $user->id)->value('id')) {
            $perms[$own] = 'owner';
        }

        return $perms;
    }

    /** @return Collection<int, string> task_id => llave sellada para este responsable */
    public function assignedKeys(User $user): Collection
    {
        return TaskAssignee::where('user_id', $user->id)->pluck('sealed_key', 'task_id');
    }

    /** @return array{view: bool, edit: bool, status: bool, calendar: ?string, assignee: bool} */
    public function access(Task $task, User $user): array
    {
        $calendar = $task->calendar->permissionFor($user);
        $assignee = TaskAssignee::where('task_id', $task->id)->where('user_id', $user->id)->exists();
        $edit = in_array($calendar, ['owner', 'edit'], true);

        return ['view' => $calendar !== null || $assignee, 'edit' => $edit, 'status' => $edit || $assignee, 'calendar' => $calendar, 'assignee' => $assignee];
    }

    public function findVisible(string $uuid, User $user): ?Task
    {
        $task = Task::where('uuid', $uuid)->with('calendar')->first();

        return $task && $this->access($task, $user)['view'] ? $task : null;
    }

    /** Tareas visibles que tocan el rango, más las abiertas vencidas (para "Atrasadas"). */
    public function visibleBetween(User $user, Carbon $from, Carbon $to, int $limit = 3000): Collection
    {
        $perms = $this->permissions($user);
        $assigned = $this->assignedKeys($user);
        $visible = fn ($q) => $q->whereIn('calendar_id', $perms->keys())->orWhereIn('id', $assigned->keys());

        $inRange = Task::where($visible)
            ->where('starts_at', '<', $to)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', $from))->orWhere('ends_at', '>=', $from))
            ->limit($limit)->get();
        $overdue = Task::where($visible)->whereNotIn('status', Task::CLOSED)
            ->whereRaw('COALESCE(ends_at, starts_at) < ?', [now()->utc()])
            ->limit(500)->get();

        return $inRange->concat($overdue)->unique('id')->values();
    }

    /** Payloads listos para el navegador (con avance de subtareas). */
    public function payloads(Collection $tasks, User $user): Collection
    {
        $tasks = new EloquentCollection($tasks->all());
        $tasks->load(['calendar:id,uuid,owner_id', 'calendar.owner:id,name', 'creator:id,name', 'assignees.user:id,name', 'attachments', 'parent:id,uuid']);
        $perms = $this->permissions($user);
        $assigned = $this->assignedKeys($user);
        $stats = $this->subtaskStats($tasks->whereNull('parent_id')->pluck('id'));

        return $tasks->map(fn (Task $t) => $this->payload($t, $perms, $assigned, $stats))->values();
    }

    /** @return Collection<int, array{total: int, open: int}> */
    private function subtaskStats(Collection $parentIds): Collection
    {
        if ($parentIds->isEmpty()) {
            return collect();
        }

        return Task::whereIn('parent_id', $parentIds)
            ->selectRaw('parent_id, COUNT(*) as total, SUM(CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END) as open', Task::CLOSED)
            ->groupBy('parent_id')->get()
            ->mapWithKeys(fn ($r) => [$r->parent_id => ['total' => (int) $r->total, 'open' => (int) $r->open]]);
    }

    public function payload(Task $t, Collection $perms, Collection $assigned, ?Collection $stats = null): array
    {
        $calPerm = $perms[$t->calendar_id] ?? null;
        $isAssignee = $assigned->has($t->id);
        $edit = in_array($calPerm, ['owner', 'edit'], true);

        return [
            'uuid' => $t->uuid,
            'calendar' => $t->calendar->uuid,
            'agenda_owner' => $t->calendar->owner->name,
            'parent' => $t->parent?->uuid,
            // avance de subtareas: solo para quien ve la agenda (un responsable externo no ve las demás)
            'subtasks' => ! $t->parent_id && $calPerm ? ($stats?->get($t->id) ?? ['total' => 0, 'open' => 0]) : null,
            'starts_at' => $t->starts_at->toIso8601String(),
            'ends_at' => $t->ends_at?->toIso8601String(),
            'all_day' => $t->all_day,
            'status' => $t->status,
            'status_changed_at' => $t->status_changed_at?->toIso8601String(),
            'overdue' => $t->isOverdue(),
            'revision' => $t->revision,
            'ciphertext' => $t->ciphertext,
            // con acceso a la agenda se abre con la llave de la agenda; si no, con la llave sellada del responsable
            'calendar_key' => $calPerm ? $t->calendar_key : null,
            'sealed_key' => $isAssignee ? $assigned[$t->id] : null,
            'created_by' => $t->creator ? ['id' => $t->creator->id, 'name' => $t->creator->name] : null,
            'assignees' => $t->assignees->map(fn (TaskAssignee $a) => ['user_id' => $a->user_id, 'name' => $a->user->name])->values(),
            'attachments' => $t->attachments->filter(fn ($a) => $a->expires_at->isFuture())->map(fn ($a) => $this->attachmentPayload($a))->values(),
            'can' => ['edit' => $edit, 'status' => $edit || $isAssignee, 'subtasks' => $edit && ! $t->parent_id],
            'via' => $calPerm ? 'agenda' : 'responsable',
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    public function attachmentPayload(TaskAttachment $a): array
    {
        return [
            'uuid' => $a->uuid, 'meta_ciphertext' => $a->meta_ciphertext, 'size' => $a->size,
            'expires_at' => $a->expires_at->toIso8601String(), 'uploaded_by' => $a->uploaded_by,
        ];
    }

    /* ───────── escritura ───────── */

    /** user_id => llave sellada, solo cuentas activas con el módulo Calendario. */
    public function validAssignees(array $assignees): array
    {
        $ids = array_map('intval', array_keys($assignees));
        $users = User::active()->whereNotNull('public_key')->whereIn('id', $ids)->get();
        abort_if($users->count() !== count($ids), 422, 'Uno de los responsables no existe o su cuenta no está activa.');
        $without = $users->reject(fn (User $u) => $u->hasModule('calendario'));
        abort_if($without->isNotEmpty(), 422, $without->first()?->name.' no tiene asignado el módulo Calendario.');

        return array_combine($ids, array_values($assignees)) ?: [];
    }

    /** Crea una tarea o subtarea. Lanza HttpException (403/422) si no corresponde. */
    public function create(User $user, array $data, ?Carbon $at = null, string $origin = 'web'): Task
    {
        abort_if(Task::where('uuid', $data['uuid'])->exists(), 422, 'La tarea ya existe.');
        $parent = null;
        if (! empty($data['parent'])) {
            $parent = Task::where('uuid', $data['parent'])->with('calendar')->first();
            abort_unless($parent && $this->access($parent, $user)['view'], 404, 'La tarea principal no existe.');
            abort_if($parent->parent_id !== null, 422, 'Las subtareas no pueden tener subtareas (solo un nivel).');
            $cal = $parent->calendar;
        } else {
            $cal = Calendar::where('uuid', $data['calendar'] ?? '')->first();
            abort_unless($cal, 404, 'La agenda no existe.');
        }
        abort_unless(in_array($cal->permissionFor($user), ['owner', 'edit'], true), 403, $parent ? 'No puedes agregar subtareas en esta agenda.' : 'No puedes agregar tareas en esta agenda.');
        $assignees = $this->validAssignees($data['assignees'] ?? []);

        $task = DB::transaction(function () use ($data, $cal, $parent, $user, $assignees, $at) {
            $task = Task::create([
                'uuid' => $data['uuid'], 'calendar_id' => $cal->id, 'parent_id' => $parent?->id, 'created_by' => $user->id,
                'starts_at' => Carbon::parse($data['starts_at'])->utc(),
                'ends_at' => isset($data['ends_at']) ? Carbon::parse($data['ends_at'])->utc() : null,
                'all_day' => (bool) ($data['all_day'] ?? false), 'status' => $data['status'],
                'ciphertext' => $data['ciphertext'], 'calendar_key' => $data['calendar_key'],
                'status_changed_by' => $user->id, 'status_changed_at' => $at ?? now(),
            ]);
            foreach ($assignees as $uid => $sealed) {
                TaskAssignee::create(['task_id' => $task->id, 'user_id' => $uid, 'sealed_key' => $sealed]);
            }

            return $task;
        });
        Audit::log($parent ? 'subtarea.creada' : 'tarea.creada', $user, array_filter([
            'tarea' => $task->uuid, 'principal' => $parent?->uuid, 'responsables' => count($assignees), 'origen' => $origin === 'web' ? null : $origin,
        ], fn ($v) => $v !== null));
        $this->notifyAssigned($task, array_keys($assignees), $user, $at);

        return $task;
    }

    /** Edición completa con control de versión. false = otra persona la cambió antes (conflicto). */
    public function update(User $user, Task $task, array $data, int $revision, ?Carbon $at = null, string $origin = 'web'): bool
    {
        abort_unless($this->access($task, $user)['edit'], 403, 'No puedes editar esta tarea.');
        $assignees = $this->validAssignees($data['assignees'] ?? []);
        $before = $task->assignees()->pluck('user_id')->all();
        $oldStatus = $task->status;

        $ok = DB::transaction(function () use ($task, $data, $assignees, $user, $oldStatus, $revision, $at) {
            $changed = Task::where('id', $task->id)->where('revision', $revision)->update([
                'starts_at' => Carbon::parse($data['starts_at'])->utc(),
                'ends_at' => isset($data['ends_at']) ? Carbon::parse($data['ends_at'])->utc() : null,
                'all_day' => (bool) ($data['all_day'] ?? false),
                'status' => $data['status'],
                'ciphertext' => $data['ciphertext'],
                'calendar_key' => $data['calendar_key'],
                'revision' => $revision + 1,
                'updated_at' => now(),
            ] + ($oldStatus !== $data['status'] ? ['status_changed_by' => $user->id, 'status_changed_at' => $at ?? now()] : []));
            if (! $changed) {
                return false;
            }
            TaskAssignee::where('task_id', $task->id)->whereNotIn('user_id', array_keys($assignees))->delete();
            foreach ($assignees as $uid => $sealed) {
                TaskAssignee::updateOrCreate(['task_id' => $task->id, 'user_id' => $uid], ['sealed_key' => $sealed]);
            }

            return true;
        });
        if (! $ok) {
            return false;
        }

        $task->refresh();
        $extra = $origin === 'web' ? [] : ['origen' => $origin];
        Audit::log('tarea.editada', $user, ['tarea' => $task->uuid, 'responsables' => count($assignees)] + $extra);
        $this->notifyAssigned($task, array_diff(array_keys($assignees), $before), $user, $at);
        if ($oldStatus !== $task->status) {
            Audit::log('tarea.estado', $user, ['tarea' => $task->uuid, 'de' => $oldStatus, 'estado' => $task->status] + $extra);
            $this->notifyStatus($task, $oldStatus, $user, $at);
        }

        return true;
    }

    /**
     * Cambio de estado. Con $onlyIfNewer (sincronización) gana el cambio hecho más tarde según la hora
     * real en que se hizo: si en el servidor ya hay uno posterior, no se aplica ('older').
     *
     * @return 'ok'|'same'|'older'
     */
    public function setStatus(User $user, Task $task, string $status, ?Carbon $at = null, string $origin = 'web', bool $onlyIfNewer = false): string
    {
        abort_unless($this->access($task, $user)['status'], 403, 'No puedes cambiar el estado de esta tarea.');
        abort_unless(array_key_exists($status, Task::STATUSES), 422, 'Estado no válido.');
        $old = $task->status;
        if ($old === $status) {
            return 'same';
        }
        if ($onlyIfNewer && $at && $task->status_changed_at && $task->status_changed_at->greaterThan($at)) {
            return 'older';
        }
        $task->forceFill([
            'status' => $status, 'status_changed_by' => $user->id, 'status_changed_at' => $at ?? now(), 'revision' => $task->revision + 1,
        ])->save();
        Audit::log('tarea.estado', $user, ['tarea' => $task->uuid, 'de' => $old, 'estado' => $status] + ($origin === 'web' ? [] : ['origen' => $origin]));
        $this->notifyStatus($task, $old, $user, $at);

        return 'ok';
    }

    public function delete(User $user, Task $task, string $origin = 'web'): void
    {
        abort_unless($this->access($task, $user)['edit'], 403, 'No puedes eliminar esta tarea.');
        DB::transaction(function () use ($task) {
            // borra también los archivos de la tarea y de sus subtareas
            TaskAttachment::whereIn('task_id', Task::where('parent_id', $task->id)->pluck('id')->push($task->id))->get()->each->delete();
            $task->delete();   // las subtareas se borran en cascada
        });
        Audit::log('tarea.eliminada', $user, ['tarea' => $task->uuid] + ($origin === 'web' ? [] : ['origen' => $origin]));
    }

    /** Guarda un adjunto ya cifrado. Idempotente por uuid (reintentos de sincronización). */
    public function attach(User $user, Task $task, UploadedFile $file, string $uuid, string $meta, string $origin = 'web'): TaskAttachment
    {
        abort_unless($this->access($task, $user)['status'], 403, 'No puedes adjuntar archivos a esta tarea.');
        if ($existing = TaskAttachment::where('uuid', $uuid)->first()) {
            abort_unless($existing->task_id === $task->id, 422, 'El adjunto pertenece a otra tarea.');

            return $existing;
        }
        if ($task->attachments()->count() >= config('boveda.adjuntos.max_por_tarea')) {
            throw new RuntimeException('La tarea ya tiene el máximo de '.config('boveda.adjuntos.max_por_tarea').' adjuntos.');
        }
        // fuera de la carpeta pública, con nombre propio y sin extensión ejecutable
        $path = $file->storeAs('adjuntos', $uuid.'.bin', 'local');
        $size = (int) $file->getSize();
        $att = TaskAttachment::create([
            'uuid' => $uuid, 'task_id' => $task->id, 'uploaded_by' => $user->id,
            'meta_ciphertext' => $meta, 'size' => $size, 'path' => $path,
            'expires_at' => now()->addDays(config('boveda.adjuntos.dias')),
        ]);
        Audit::log('adjunto.subido', $user, ['tarea' => $task->uuid, 'bytes' => $size] + ($origin === 'web' ? [] : ['origen' => $origin]));

        return $att;
    }

    /* ───────── avisos ───────── */

    public function when(Task $task): string
    {
        $tz = config('boveda.zona_horaria');

        return $task->all_day ? $task->starts_at->timezone($tz)->format('d-m-Y') : $task->starts_at->timezone($tz)->format('d-m-Y H:i');
    }

    /** Hora real de un cambio hecho sin conexión, para el correo ("registrado sin conexión a las 10:32"). */
    private function offlineLabel(?Carbon $at): ?string
    {
        return $at && $at->lt(now()->subMinutes(2)) ? $at->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i') : null;
    }

    /** Responsables nuevos (excepto quien asigna). */
    public function notifyAssigned(Task $task, array $userIds, User $actor, ?Carbon $at = null): void
    {
        $users = User::active()->whereIn('id', $userIds)->where('id', '!=', $actor->id)->get();
        if ($users->isNotEmpty()) {
            Notification::send($users, new TareaAsignada($actor->name, $task->calendar->owner->name, $this->when($task), $task->uuid, $task->parent_id !== null, $this->offlineLabel($at)));
        }
    }

    /** Todos los relacionados: dueño de la agenda, personas con acceso, creador y responsables (excepto quien cambió). */
    public function notifyStatus(Task $task, string $from, User $actor, ?Carbon $at = null): void
    {
        $cal = $task->calendar;
        $ids = collect([$cal->owner_id, $task->created_by])
            ->merge(CalendarAccess::where('calendar_id', $cal->id)->pluck('user_id'))
            ->merge(TaskAssignee::where('task_id', $task->id)->pluck('user_id'))
            ->filter()->unique()->reject(fn ($id) => (int) $id === (int) $actor->id);
        $users = User::active()->whereIn('id', $ids)->get()->filter(fn (User $u) => $u->hasModule('calendario'));
        if ($users->isNotEmpty()) {
            Notification::send($users, new TareaEstadoCambiado($actor->name, $cal->owner->name, $this->when($task), $from, $task->status, $task->uuid, $task->parent_id !== null, $this->offlineLabel($at)));
        }
    }
}
