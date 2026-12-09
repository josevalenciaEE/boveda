<?php

namespace App\Http\Controllers;

use App\Models\Calendar;
use App\Models\CalendarAccess;
use App\Models\SyncOperation;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\TaskService;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Sincronización sin conexión del Calendario (autenticada con el token del dispositivo).
 *
 *  GET  /api/sync/calendario          → instantánea: llaves protegidas, agendas, personas y tareas
 *                                        de ayer a 7 días más (con sus adjuntos) + atrasadas
 *  POST /api/sync/calendario          → lote de cambios hechos sin conexión, en orden e idempotentes
 *  POST /api/sync/adjuntos/{tarea}    → adjunto cifrado creado sin conexión
 *  GET  /api/sync/adjuntos/{uuid}     → descarga de un adjunto cifrado
 *  DELETE /api/sync/dispositivo       → el teléfono se desvincula a sí mismo
 *
 * Reglas de conflicto: estado → gana el cambio hecho más tarde (hora real); contenido → si otra persona
 * cambió la tarea, se devuelve "conflict" con la versión del servidor y el teléfono fusiona (él puede descifrar).
 */
class SyncController extends Controller
{
    public const DAYS_AHEAD = 7;

    private const TYPES = ['task.create', 'task.update', 'task.status', 'task.delete', 'attachment.delete'];

    public function snapshot(Request $request, TaskService $svc): JsonResponse
    {
        $user = $request->user();
        $device = $this->device($request);
        $tz = config('boveda.zona_horaria');
        $from = now($tz)->startOfDay()->subDay()->utc();
        $to = now($tz)->startOfDay()->addDays(self::DAYS_AHEAD + 1)->utc();

        $own = Calendar::where('owner_id', $user->id)->first();
        $shared = CalendarAccess::where('user_id', $user->id)->with('calendar.owner:id,name')->get();
        $recipients = User::active()->where('id', '!=', $user->id)->whereNotNull('public_key')->orderBy('name')
            ->get(['id', 'name', 'email', 'public_key', 'is_admin', 'modules'])
            ->filter(fn (User $u) => $u->hasModule('calendario'))
            ->map(fn (User $u) => ['user_id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'public_key' => $u->public_key])->values();

        $device->forceFill(['last_sync_at' => now()])->save();

        return response()->json([
            'server_time' => now()->toIso8601String(),
            'window' => ['desde' => $from->toIso8601String(), 'hasta' => $to->toIso8601String()],
            'me' => ['id' => $user->id, 'name' => $user->name],
            'keys' => $user->keyMaterial(),
            'own' => $own ? ['uuid' => $own->uuid, 'meta_ciphertext' => $own->meta_ciphertext, 'owner_key' => $own->owner_key, 'revision' => $own->revision] : null,
            'shared' => $shared->map(fn (CalendarAccess $a) => [
                'uuid' => $a->calendar->uuid, 'meta_ciphertext' => $a->calendar->meta_ciphertext, 'revision' => $a->calendar->revision,
                'sealed_key' => $a->sealed_key, 'permission' => $a->permission, 'owner_name' => $a->calendar->owner->name,
            ])->values(),
            'recipients' => $recipients,
            'tasks' => $svc->payloads($svc->visibleBetween($user, $from, $to, 1500), $user),
            'device' => ['uuid' => $device->uuid, 'name' => $device->name, 'expires_at' => $device->expires_at->toIso8601String()],
        ])->header('Cache-Control', 'no-store');
    }

    public function ops(Request $request, TaskService $svc): JsonResponse
    {
        $user = $request->user();
        $device = $this->device($request);
        $data = $request->validate([
            'ops' => ['required', 'array', 'max:200'],
            'ops.*.op_id' => ['required', 'uuid'],
            'ops.*.type' => ['required', Rule::in(self::TYPES)],
            'ops.*.uuid' => ['required', 'uuid'],
            'ops.*.at' => ['required', 'date'],
            'ops.*.data' => ['present', 'array'],
        ]);

        $results = [];
        $applied = 0;
        $conflicts = 0;
        foreach ($data['ops'] as $op) {
            $done = SyncOperation::where('trusted_device_id', $device->id)->where('op_id', $op['op_id'])->first();
            if ($done) {
                $results[] = $done->result;   // reintento: mismo resultado, no se aplica dos veces
                continue;
            }
            $result = ['op_id' => $op['op_id']] + $this->apply($svc, $user, $op);
            SyncOperation::create(['trusted_device_id' => $device->id, 'op_id' => $op['op_id'], 'result' => $result, 'created_at' => now()]);
            $results[] = $result;
            $result['status'] === 'ok' ? $applied++ : ($result['status'] === 'conflict' ? $conflicts++ : null);
        }
        if ($applied || $conflicts) {
            Audit::log('sync.realizada', $user, ['dispositivo' => $device->name, 'cambios' => $applied, 'conflictos' => $conflicts]);
        }
        $device->forceFill(['last_sync_at' => now()])->save();

        return response()->json(['results' => $results]);
    }

    /** @return array{status: string, message?: string, task?: array} */
    private function apply(TaskService $svc, User $user, array $op): array
    {
        $at = Carbon::parse($op['at'])->utc();
        if ($at->isFuture()) {
            $at = now();   // reloj del teléfono adelantado
        }
        $origin = TaskService::OFFLINE;

        try {
            switch ($op['type']) {
                case 'task.create':
                    if ($existing = Task::where('uuid', $op['uuid'])->first()) {
                        return $existing->created_by === $user->id ? $this->ok($svc, $user, $existing) : ['status' => 'invalid', 'message' => 'Ya existe una tarea con ese identificador.'];
                    }
                    $d = $this->validated($op['data'] + ['uuid' => $op['uuid']], $svc->createRules());
                    $task = $svc->create($user, $d, $at, $origin);

                    return $this->ok($svc, $user, $task);

                case 'task.update':
                    $task = $svc->findVisible($op['uuid'], $user);
                    if (! $task) {
                        return ['status' => 'missing', 'message' => 'La tarea ya no existe o ya no tienes acceso.'];
                    }
                    $d = $this->validated($op['data'], $svc->rules() + ['revision' => ['required', 'integer']]);
                    if (! $svc->update($user, $task, $d, (int) $d['revision'], $at, $origin)) {
                        return ['status' => 'conflict', 'message' => 'Otra persona cambió esta tarea mientras estabas sin conexión.', 'task' => $this->payload($svc, $user, $task->fresh())];
                    }

                    return $this->ok($svc, $user, $task);

                case 'task.status':
                    $task = $svc->findVisible($op['uuid'], $user);
                    if (! $task) {
                        return ['status' => 'missing', 'message' => 'La tarea ya no existe o ya no tienes acceso.'];
                    }
                    $d = $this->validated($op['data'], ['status' => ['required', Rule::in(array_keys(Task::STATUSES))]]);
                    $r = $svc->setStatus($user, $task, $d['status'], $at, $origin, onlyIfNewer: true);

                    return $this->ok($svc, $user, $task) + ($r === 'older' ? ['message' => 'Otra persona cambió el estado después; se mantuvo el más reciente.'] : []);

                case 'task.delete':
                    $task = $svc->findVisible($op['uuid'], $user);
                    if ($task) {
                        $svc->delete($user, $task, $origin);
                    }

                    return ['status' => 'ok'];

                case 'attachment.delete':
                    $att = TaskAttachment::where('uuid', $op['uuid'])->with('task.calendar')->first();
                    if ($att) {
                        $access = $svc->access($att->task, $user);
                        abort_unless($access['edit'] || ($access['status'] && $att->uploaded_by === $user->id), 403, 'No puedes eliminar este adjunto.');
                        $att->delete();
                        Audit::log('adjunto.eliminado', $user, ['tarea' => $att->task->uuid, 'origen' => $origin]);
                    }

                    return ['status' => 'ok'];
            }
        } catch (ValidationException $e) {
            return ['status' => 'invalid', 'message' => collect($e->errors())->flatten()->first() ?? 'Datos inválidos.'];
        } catch (HttpExceptionInterface $e) {
            return ['status' => match ($e->getStatusCode()) { 403 => 'forbidden', 404 => 'missing', default => 'invalid' }, 'message' => $e->getMessage() ?: 'No se pudo aplicar el cambio.'];
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'error', 'message' => 'Error del servidor al aplicar el cambio.'];
        }

        return ['status' => 'invalid', 'message' => 'Tipo de cambio no reconocido.'];
    }

    public function upload(Request $request, string $taskUuid, TaskService $svc): JsonResponse
    {
        $user = $request->user();
        $maxKb = config('boveda.adjuntos.max_mb') * 1024 + 1;
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'meta_ciphertext' => CryptoRules::envelope(2000),
            'archivo' => ['required', 'file', 'max:'.$maxKb],
        ]);
        $task = $svc->findVisible($taskUuid, $user);
        abort_unless($task, 404, 'La tarea ya no existe o ya no tienes acceso.');
        try {
            $att = $svc->attach($user, $task, $request->file('archivo'), $data['uuid'], $data['meta_ciphertext'], TaskService::OFFLINE);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($svc->attachmentPayload($att), 201);
    }

    public function download(Request $request, string $uuid, TaskService $svc): StreamedResponse
    {
        $att = TaskAttachment::where('uuid', $uuid)->with('task.calendar')->firstOrFail();
        abort_unless($svc->access($att->task, $request->user())['view'], 404);

        return CalendarController::streamAttachment($att);
    }

    public function unlink(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $device->delete();
        Audit::log('sync.dispositivo_revocado', $request->user(), ['dispositivo' => $device->name]);

        return response()->json(['ok' => true]);
    }

    /* ───────── apoyo ───────── */

    private function device(Request $request): TrustedDevice
    {
        return $request->attributes->get('device');
    }

    private function validated(array $data, array $rules): array
    {
        return Validator::make($data, $rules)->validate();
    }

    private function payload(TaskService $svc, User $user, Task $task): array
    {
        return $svc->payloads(collect([$task]), $user)->first();
    }

    private function ok(TaskService $svc, User $user, Task $task): array
    {
        return ['status' => 'ok', 'task' => $this->payload($svc, $user, $task->fresh(['calendar']))];
    }
}
