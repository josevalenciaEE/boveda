<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\TareaAsignada;
use App\Notifications\TareaEstadoCambiado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/** Subtareas y sincronización sin conexión (dispositivos de confianza, instantánea y lote de cambios). */
class SincronizacionTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;

    private User $beto;

    private User $carla;

    private string $env;

    private string $key;

    private string $sealed;

    private string $cal;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Admin', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Usuario', 'beto@empresa.cl', false, 'user');
        $this->carla = $this->activate('Carla Colega', 'carla@empresa.cl', false, 'user');
        $this->env = $this->fx['item']['create']['ciphertext'];
        $this->key = $this->fx['item']['create']['owner_key'];
        $this->sealed = $this->fx['item']['sealed_for_user'];
        $this->cal = (string) Str::uuid();
        $this->actingAs($this->ana)->postJson('/api/calendario', ['uuid' => $this->cal, 'meta_ciphertext' => $this->env, 'owner_key' => $this->key])->assertCreated();
    }

    private function body(array $extra = []): array
    {
        return $extra + [
            'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => null, 'all_day' => false, 'status' => 'pendiente',
            'ciphertext' => $this->env, 'calendar_key' => $this->key, 'assignees' => [],
        ];
    }

    private function task(User $as, array $extra = []): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($as)->postJson('/api/calendario/tareas', $this->body($extra) + ['uuid' => $uuid, 'calendar' => $this->cal])->assertCreated();

        return $uuid;
    }

    private function link(User $user): string
    {
        $token = $this->actingAs($user)->postJson('/api/calendario/dispositivos', ['name' => 'Android de prueba', 'code' => $this->otp($user, 1)])
            ->assertCreated()->json('token');
        $this->app['auth']->forgetGuards();   // la sincronización no usa la sesión

        return $token;
    }

    private function ops(string $token, array $ops)
    {
        return $this->withToken($token)->postJson('/api/sync/calendario', ['ops' => array_map(fn ($o) => $o + ['op_id' => (string) Str::uuid(), 'at' => now()->toIso8601String(), 'data' => []], $ops)]);
    }

    /* ───────── subtareas ───────── */

    public function test_subtasks_one_level_inherit_calendar_and_show_progress(): void
    {
        $parent = $this->task($this->ana);
        $sub = (string) Str::uuid();
        $this->actingAs($this->ana)->postJson('/api/calendario/tareas', $this->body(['assignees' => [$this->beto->id => $this->sealed]]) + ['uuid' => $sub, 'parent' => $parent])->assertCreated();
        Notification::assertSentTo($this->beto, TareaAsignada::class, fn ($n) => $n->subtask === true);

        $this->assertSame(Task::where('uuid', $parent)->value('id'), Task::where('uuid', $sub)->value('parent_id'));
        $this->assertSame(Task::where('uuid', $parent)->value('calendar_id'), Task::where('uuid', $sub)->value('calendar_id'));

        // un solo nivel
        $this->actingAs($this->ana)->postJson('/api/calendario/tareas', $this->body() + ['uuid' => (string) Str::uuid(), 'parent' => $sub])->assertStatus(422);

        $show = $this->actingAs($this->ana)->getJson("/api/calendario/tareas/{$parent}")->assertOk();
        $show->assertJsonPath('task.subtasks', ['total' => 1, 'open' => 1])->assertJsonPath('task.can.subtasks', true)->assertJsonCount(1, 'subtasks');
        $show->assertJsonPath('subtasks.0.parent', $parent);

        // el responsable de la subtarea la ve, sin ver la principal ni el avance
        $tasks = $this->actingAs($this->beto)->getJson('/api/calendario/tareas?desde='.urlencode(now()->subDay()->toIso8601String()).'&hasta='.urlencode(now()->addWeek()->toIso8601String()))->json('tasks');
        $this->assertCount(1, $tasks);
        $this->assertSame($parent, $tasks[0]['parent']);
        $this->assertNull($tasks[0]['subtasks']);
        $this->actingAs($this->beto)->getJson("/api/calendario/tareas/{$parent}")->assertNotFound();
        $this->assertSame(1, AuditLog::where('event', 'subtarea.creada')->count());
    }

    public function test_only_editors_create_subtasks_and_deleting_parent_removes_them_with_files(): void
    {
        $parent = $this->task($this->ana, ['assignees' => [$this->beto->id => $this->sealed]]);
        // Beto es responsable de la principal pero no tiene permiso de edición en la agenda
        $this->actingAs($this->beto)->postJson('/api/calendario/tareas', $this->body() + ['uuid' => (string) Str::uuid(), 'parent' => $parent])->assertForbidden();

        $sub = (string) Str::uuid();
        $this->actingAs($this->ana)->postJson('/api/calendario/tareas', $this->body() + ['uuid' => $sub, 'parent' => $parent])->assertCreated();
        $this->actingAs($this->ana)->post("/api/calendario/tareas/{$sub}/adjuntos", ['uuid' => (string) Str::uuid(), 'meta_ciphertext' => $this->env, 'archivo' => UploadedFile::fake()->create('a.bin', 3)], ['Accept' => 'application/json'])->assertCreated();
        $path = TaskAttachment::first()->path;

        $this->actingAs($this->ana)->deleteJson("/api/calendario/tareas/{$parent}")->assertOk();
        $this->assertSame(0, Task::count() + TaskAttachment::count());
        Storage::disk('local')->assertMissing($path);
    }

    /* ───────── dispositivos ───────── */

    public function test_linking_requires_2fa_and_device_can_be_revoked(): void
    {
        $this->actingAs($this->ana)->postJson('/api/calendario/dispositivos', ['name' => 'Teléfono', 'code' => '000000'])->assertStatus(422);
        $token = $this->link($this->ana);
        $this->assertSame(64, strlen($token));
        $device = TrustedDevice::first();
        $this->assertNotSame($token, $device->token_hash, 'solo se guarda la huella del token');
        $this->assertTrue($device->expires_at->between(now()->addDays(29), now()->addDays(31)));

        $this->withToken($token)->getJson('/api/sync/calendario')->assertOk();
        // withToken() queda puesto para las peticiones siguientes de la prueba: se quita explícitamente
        $this->withoutToken();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/sync/calendario')->assertUnauthorized();
        $this->withToken('otro-token')->getJson('/api/sync/calendario')->assertUnauthorized();

        $this->actingAs($this->ana)->get('/perfil')->assertSee('Android de prueba');
        $this->actingAs($this->carla)->delete("/perfil/dispositivos/{$device->uuid}")->assertNotFound();
        $this->actingAs($this->ana)->delete("/perfil/dispositivos/{$device->uuid}")->assertRedirect();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/sync/calendario')->assertUnauthorized();
        $this->assertSame(1, AuditLog::where('event', 'sync.dispositivo_revocado')->count());
    }

    public function test_expired_device_suspended_user_or_missing_module_cannot_sync(): void
    {
        $token = $this->link($this->beto);
        TrustedDevice::query()->update(['expires_at' => now()->subMinute()]);
        $this->withToken($token)->getJson('/api/sync/calendario')->assertUnauthorized();

        TrustedDevice::query()->update(['expires_at' => now()->addDay()]);
        $this->beto->forceFill(['modules' => ['claves']])->save();
        $this->withToken($token)->getJson('/api/sync/calendario')->assertUnauthorized();

        $this->beto->forceFill(['modules' => null, 'status' => User::STATUS_SUSPENDED])->save();
        $this->withToken($token)->getJson('/api/sync/calendario')->assertUnauthorized();
    }

    /* ───────── instantánea ───────── */

    public function test_snapshot_has_keys_calendars_and_next_seven_days_plus_overdue(): void
    {
        $soon = $this->task($this->ana, ['starts_at' => now()->addDays(3)->toIso8601String()]);
        $far = $this->task($this->ana, ['starts_at' => now()->addDays(20)->toIso8601String()]);
        $late = $this->task($this->ana, ['starts_at' => now()->subDays(10)->toIso8601String()]);
        $token = $this->link($this->ana);

        $snap = $this->withToken($token)->getJson('/api/sync/calendario')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $uuids = collect($snap->json('tasks'))->pluck('uuid');
        $this->assertTrue($uuids->contains($soon));
        $this->assertTrue($uuids->contains($late), 'atrasadas incluidas');
        $this->assertFalse($uuids->contains($far), 'fuera de los 7 días');
        $snap->assertJsonPath('own.uuid', $this->cal)->assertJsonPath('keys.public_key', $this->ana->public_key)->assertJsonPath('me.id', $this->ana->id);
        $this->assertContains('Beto Usuario', collect($snap->json('recipients'))->pluck('name'));
        $this->assertNotNull(TrustedDevice::first()->last_sync_at);
    }

    /* ───────── lote de cambios ───────── */

    public function test_offline_operations_are_applied_in_order_and_idempotent(): void
    {
        $token = $this->link($this->ana);
        $uuid = (string) Str::uuid();
        $create = ['op_id' => (string) Str::uuid(), 'type' => 'task.create', 'uuid' => $uuid, 'at' => now()->subHour()->toIso8601String(),
            'data' => $this->body(['assignees' => [$this->beto->id => $this->sealed]]) + ['calendar' => $this->cal]];
        $status = ['type' => 'task.status', 'uuid' => $uuid, 'at' => now()->subMinutes(30)->toIso8601String(), 'data' => ['status' => 'en_proceso']];

        $res = $this->ops($token, [$create, $status])->assertOk();
        $res->assertJsonPath('results.0.status', 'ok')->assertJsonPath('results.1.status', 'ok')->assertJsonPath('results.1.task.status', 'en_proceso');
        $this->assertSame('en_proceso', Task::where('uuid', $uuid)->value('status'));
        Notification::assertSentTo($this->beto, TareaEstadoCambiado::class, fn ($n) => $n->offlineAt !== null);
        $this->assertSame(1, AuditLog::where('event', 'tarea.creada')->where('meta->origen', 'sin conexión')->count());

        // reintento del mismo lote (por ejemplo, se cortó la señal antes de la respuesta): no se duplica nada
        $this->ops($token, [$create])->assertJsonPath('results.0.status', 'ok');
        $this->assertSame(1, Task::count());
        $this->assertSame(1, AuditLog::where('event', 'sync.realizada')->count());
    }

    public function test_conflicts_status_precedence_missing_and_permissions(): void
    {
        $uuid = $this->task($this->ana, ['assignees' => [$this->beto->id => $this->sealed]]);
        $token = $this->link($this->beto);

        // Ana cambió el estado hace 5 minutos; el cambio sin conexión de Beto es de hace 1 hora → se mantiene el de Ana
        $this->actingAs($this->ana)->postJson("/api/calendario/tareas/{$uuid}/estado", ['status' => 'en_espera'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->ops($token, [['type' => 'task.status', 'uuid' => $uuid, 'at' => now()->subHour()->toIso8601String(), 'data' => ['status' => 'finalizada']]])
            ->assertJsonPath('results.0.status', 'ok')->assertJsonPath('results.0.task.status', 'en_espera');
        $this->assertSame('en_espera', Task::where('uuid', $uuid)->value('status'));
        // un cambio posterior sí se aplica
        $this->ops($token, [['type' => 'task.status', 'uuid' => $uuid, 'data' => ['status' => 'finalizada']]]);
        $this->assertSame('finalizada', Task::where('uuid', $uuid)->value('status'));

        // Beto (responsable) no puede editar el contenido ni borrar
        $this->ops($token, [['type' => 'task.update', 'uuid' => $uuid, 'data' => $this->body() + ['revision' => 1]]])->assertJsonPath('results.0.status', 'forbidden');
        $this->ops($token, [['type' => 'task.delete', 'uuid' => $uuid]])->assertJsonPath('results.0.status', 'forbidden');

        // edición de Ana con una revisión antigua → conflicto con la versión del servidor
        $anaToken = $this->link($this->ana);
        $rev = Task::where('uuid', $uuid)->value('revision');
        $this->ops($anaToken, [['type' => 'task.update', 'uuid' => $uuid, 'data' => $this->body() + ['revision' => 1]]])
            ->assertJsonPath('results.0.status', 'conflict')->assertJsonPath('results.0.task.revision', $rev);
        $this->ops($anaToken, [['type' => 'task.update', 'uuid' => $uuid, 'data' => $this->body(['status' => 'en_proceso']) + ['revision' => $rev]]])
            ->assertJsonPath('results.0.status', 'ok');

        // tarea eliminada mientras tanto
        $this->ops($anaToken, [['type' => 'task.status', 'uuid' => (string) Str::uuid(), 'data' => ['status' => 'finalizada']]])->assertJsonPath('results.0.status', 'missing');
        $this->ops($anaToken, [['type' => 'inventado', 'uuid' => $uuid]])->assertStatus(422);
        // Carla no tiene relación con la tarea
        $carla = $this->link($this->carla);
        $this->ops($carla, [['type' => 'task.status', 'uuid' => $uuid, 'data' => ['status' => 'cancelada']]])->assertJsonPath('results.0.status', 'missing');
    }

    public function test_offline_attachment_upload_is_idempotent_and_downloadable(): void
    {
        $uuid = $this->task($this->ana, ['assignees' => [$this->beto->id => $this->sealed]]);
        $token = $this->link($this->beto);
        $att = (string) Str::uuid();
        $send = fn () => $this->withToken($token)->post("/api/sync/adjuntos/{$uuid}", [
            'uuid' => $att, 'meta_ciphertext' => $this->env, 'archivo' => UploadedFile::fake()->create('a.bin', 4),
        ], ['Accept' => 'application/json']);
        $send()->assertCreated();
        $send()->assertCreated();   // reintento
        $this->assertSame(1, TaskAttachment::count());
        $this->withToken($token)->get("/api/sync/adjuntos/{$att}")->assertOk()->assertHeader('Content-Type', 'application/octet-stream');

        $carla = $this->link($this->carla);
        $this->withToken($carla)->get("/api/sync/adjuntos/{$att}")->assertNotFound();
        $this->withToken($carla)->post("/api/sync/adjuntos/{$uuid}", ['uuid' => (string) Str::uuid(), 'meta_ciphertext' => $this->env, 'archivo' => UploadedFile::fake()->create('b.bin', 1)], ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_device_unlinks_itself(): void
    {
        $token = $this->link($this->ana);
        $this->withToken($token)->deleteJson('/api/sync/dispositivo')->assertOk();
        $this->assertSame(0, TrustedDevice::count());
        $this->withToken($token)->getJson('/api/sync/calendario')->assertUnauthorized();
    }
}
