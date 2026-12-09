<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Calendar;
use App\Models\CalendarAccess;
use App\Models\CalendarInvitation;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Notifications\CalendarioCompartido;
use App\Notifications\InvitacionCalendarioResuelta;
use App\Notifications\InvitacionCalendarioSolicitada;
use App\Notifications\InvitacionCuenta;
use App\Notifications\ResumenTareas;
use App\Notifications\TareaAsignada;
use App\Notifications\TareaEstadoCambiado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/**
 * Calendario: el servidor maneja sobres cifrados (aquí, sobres del fixture) y en claro solo fechas,
 * estado y responsables. Se verifica quién ve, edita, cambia estado, adjunta y a quién se avisa.
 */
class CalendarioTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;

    private User $beto;

    private User $carla;

    private string $env;

    private string $key;

    private string $sealed;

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
    }

    private function calendar(User $owner): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($owner)->postJson('/api/calendario', ['uuid' => $uuid, 'meta_ciphertext' => $this->env, 'owner_key' => $this->key])->assertCreated();

        return $uuid;
    }

    private function task(User $as, string $calendar, array $assignees = [], array $extra = []): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($as)->postJson('/api/calendario/tareas', $extra + [
            'uuid' => $uuid, 'calendar' => $calendar, 'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => null,
            'all_day' => false, 'status' => 'pendiente', 'ciphertext' => $this->env, 'calendar_key' => $this->key,
            'assignees' => collect($assignees)->mapWithKeys(fn (User $u) => [$u->id => $this->sealed])->all(),
        ])->assertCreated();

        return $uuid;
    }

    private function range(): string
    {
        return '?desde='.urlencode(now()->subMonth()->toIso8601String()).'&hasta='.urlencode(now()->addMonth()->toIso8601String());
    }

    private function share(string $cal, User $with, string $permission): void
    {
        $this->actingAs($this->ana)->postJson("/api/calendario/{$cal}/compartir", ['user_id' => $with->id, 'sealed_key' => $this->sealed, 'permission' => $permission])->assertOk();
    }

    public function test_page_and_single_calendar_per_user(): void
    {
        $this->get('/calendario')->assertRedirect('/login');
        $this->actingAs($this->beto)->get('/calendario')->assertOk()->assertSee('Nueva tarea');
        $this->actingAs($this->beto)->getJson('/api/calendario')->assertOk()->assertJson(['own' => null, 'shared' => []]);
        $this->calendar($this->beto);
        $this->actingAs($this->beto)->postJson('/api/calendario', ['uuid' => (string) Str::uuid(), 'meta_ciphertext' => $this->env, 'owner_key' => $this->key])->assertStatus(409);
        // sin agenda todavía: el servidor rechaza contenido que no viene cifrado
        $this->actingAs($this->carla)->postJson('/api/calendario', ['uuid' => (string) Str::uuid(), 'meta_ciphertext' => 'texto plano', 'owner_key' => $this->key])->assertStatus(422);
        $this->assertSame(0, Calendar::where('owner_id', $this->carla->id)->count());
    }

    public function test_assignee_without_calendar_access_sees_task_and_changes_status(): void
    {
        $cal = $this->calendar($this->ana);
        $uuid = $this->task($this->ana, $cal, [$this->beto]);
        Notification::assertSentTo($this->beto, TareaAsignada::class);
        Notification::assertNotSentTo($this->ana, TareaAsignada::class);

        $tasks = $this->actingAs($this->beto)->getJson('/api/calendario/tareas'.$this->range())->assertOk()->json('tasks');
        $this->assertCount(1, $tasks);
        $this->assertNull($tasks[0]['calendar_key'], 'sin acceso a la agenda no recibe la llave de la agenda');
        $this->assertSame($this->sealed, $tasks[0]['sealed_key']);
        $this->assertSame('responsable', $tasks[0]['via']);
        $this->assertSame(['edit' => false, 'status' => true, 'subtasks' => false], $tasks[0]['can']);

        // Beto no ve la agenda de Ana ni otras tareas suyas
        $this->task($this->ana, $cal);
        $this->actingAs($this->beto)->getJson('/api/calendario/tareas'.$this->range())->assertJsonCount(1, 'tasks');
        $this->actingAs($this->beto)->getJson('/api/calendario')->assertJson(['shared' => []]);

        $this->actingAs($this->beto)->postJson("/api/calendario/tareas/{$uuid}/estado", ['status' => 'en_proceso'])->assertOk()->assertJson(['status' => 'en_proceso']);
        $this->actingAs($this->beto)->postJson("/api/calendario/tareas/{$uuid}/estado", ['status' => 'borrador'])->assertStatus(422);
        Notification::assertSentTo($this->ana, TareaEstadoCambiado::class, fn ($n) => $n->from === 'pendiente' && $n->to === 'en_proceso');
        Notification::assertNotSentTo($this->beto, TareaEstadoCambiado::class);

        $this->actingAs($this->beto)->putJson("/api/calendario/tareas/{$uuid}", [
            'starts_at' => now()->toIso8601String(), 'status' => 'pendiente', 'ciphertext' => $this->env, 'calendar_key' => $this->key, 'assignees' => [], 'revision' => 2,
        ])->assertForbidden();
        $this->actingAs($this->beto)->deleteJson("/api/calendario/tareas/{$uuid}")->assertForbidden();

        // Carla no tiene relación con la tarea
        $this->actingAs($this->carla)->getJson("/api/calendario/tareas/{$uuid}")->assertNotFound();
        $this->actingAs($this->carla)->postJson("/api/calendario/tareas/{$uuid}/estado", ['status' => 'finalizada'])->assertNotFound();
    }

    public function test_status_change_notifies_everyone_related_except_actor(): void
    {
        $cal = $this->calendar($this->ana);
        $this->share($cal, $this->carla, 'view');
        Notification::assertSentTo($this->carla, CalendarioCompartido::class);
        $uuid = $this->task($this->ana, $cal, [$this->beto]);

        $this->actingAs($this->ana)->postJson("/api/calendario/tareas/{$uuid}/estado", ['status' => 'finalizada'])->assertOk();
        Notification::assertSentTo([$this->beto, $this->carla], TareaEstadoCambiado::class);
        Notification::assertNotSentTo($this->ana, TareaEstadoCambiado::class);
        $this->assertSame(1, AuditLog::where('event', 'tarea.estado')->count());
    }

    public function test_view_and_edit_permissions_on_shared_calendar(): void
    {
        $cal = $this->calendar($this->ana);
        $uuid = $this->task($this->ana, $cal);
        $this->share($cal, $this->carla, 'view');

        $tasks = $this->actingAs($this->carla)->getJson('/api/calendario/tareas'.$this->range())->json('tasks');
        $this->assertSame($this->key, $tasks[0]['calendar_key']);
        $this->assertSame(['edit' => false, 'status' => false, 'subtasks' => false], $tasks[0]['can']);
        $this->actingAs($this->carla)->postJson("/api/calendario/tareas/{$uuid}/estado", ['status' => 'finalizada'])->assertForbidden();
        $this->actingAs($this->carla)->postJson('/api/calendario/tareas', [
            'uuid' => (string) Str::uuid(), 'calendar' => $cal, 'starts_at' => now()->toIso8601String(), 'status' => 'pendiente',
            'ciphertext' => $this->env, 'calendar_key' => $this->key, 'assignees' => [],
        ])->assertForbidden();

        $this->share($cal, $this->carla, 'edit');
        $this->task($this->carla, $cal, [$this->beto]);
        $this->actingAs($this->carla)->putJson("/api/calendario/tareas/{$uuid}", [
            'starts_at' => now()->toIso8601String(), 'status' => 'en_espera', 'ciphertext' => $this->env, 'calendar_key' => $this->key, 'assignees' => [], 'revision' => 1,
        ])->assertOk()->assertJson(['revision' => 2]);
        $this->actingAs($this->ana)->putJson("/api/calendario/tareas/{$uuid}", [
            'starts_at' => now()->toIso8601String(), 'status' => 'pendiente', 'ciphertext' => $this->env, 'calendar_key' => $this->key, 'assignees' => [], 'revision' => 1,
        ])->assertStatus(409)->assertJson(['conflict' => true]);
        $this->actingAs($this->carla)->putJson("/api/calendario/{$cal}", ['meta_ciphertext' => $this->env, 'revision' => 1])->assertNotFound();

        $this->actingAs($this->ana)->postJson("/api/calendario/{$cal}/revocar", ['user_id' => $this->carla->id])->assertOk();
        $this->actingAs($this->carla)->getJson("/api/calendario/tareas/{$uuid}")->assertNotFound();
    }

    public function test_assignees_must_be_active_accounts_and_dates_valid(): void
    {
        $cal = $this->calendar($this->ana);
        $this->beto->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $base = ['uuid' => (string) Str::uuid(), 'calendar' => $cal, 'starts_at' => now()->toIso8601String(), 'status' => 'pendiente', 'ciphertext' => $this->env, 'calendar_key' => $this->key];
        $this->actingAs($this->ana)->postJson('/api/calendario/tareas', $base + ['assignees' => [$this->beto->id => $this->sealed]])->assertStatus(422);
        $this->actingAs($this->ana)->postJson('/api/calendario/tareas', $base + ['assignees' => [], 'ends_at' => now()->subDay()->toIso8601String()])->assertStatus(422);
        $this->actingAs($this->ana)->getJson('/api/calendario/tareas?desde=2020-01-01&hasta=2026-01-01')->assertStatus(422);
    }

    public function test_attachments_are_limited_downloadable_by_related_people_and_pruned(): void
    {
        $cal = $this->calendar($this->ana);
        $uuid = $this->task($this->ana, $cal, [$this->beto]);
        $up = fn (User $u, int $kb) => $this->actingAs($u)->post("/api/calendario/tareas/{$uuid}/adjuntos", [
            'uuid' => (string) Str::uuid(), 'meta_ciphertext' => $this->env, 'archivo' => UploadedFile::fake()->create('adjunto.bin', $kb),
        ], ['Accept' => 'application/json']);

        $att = $up($this->beto, 200)->assertCreated()->json('uuid');
        $up($this->ana, config('boveda.adjuntos.max_mb') * 1024 + 50)->assertStatus(422);   // demasiado grande
        $this->actingAs($this->carla)->post("/api/calendario/tareas/{$uuid}/adjuntos", ['uuid' => (string) Str::uuid(), 'meta_ciphertext' => $this->env, 'archivo' => UploadedFile::fake()->create('x.bin', 1)], ['Accept' => 'application/json'])->assertNotFound();

        $row = TaskAttachment::first();
        Storage::disk('local')->assertExists($row->path);
        $this->assertStringEndsWith('.bin', $row->path);
        $this->actingAs($this->ana)->get("/api/calendario/adjuntos/{$att}")->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->carla)->get("/api/calendario/adjuntos/{$att}")->assertNotFound();

        for ($i = 0; $i < config('boveda.adjuntos.max_por_tarea') - 1; $i++) {
            $up($this->ana, 1)->assertCreated();
        }
        $up($this->ana, 1)->assertStatus(422);   // máximo por tarea

        // vence a los 14 días: boveda:podar borra fila y archivo
        $this->travel(config('boveda.adjuntos.dias') + 1)->days();
        $this->actingAs($this->ana)->get("/api/calendario/adjuntos/{$att}")->assertStatus(410);
        $this->artisan('boveda:podar')->assertSuccessful();
        $this->assertSame(0, TaskAttachment::count());
        Storage::disk('local')->assertMissing($row->path);
    }

    public function test_deleting_task_removes_its_files(): void
    {
        $cal = $this->calendar($this->ana);
        $uuid = $this->task($this->ana, $cal);
        $this->actingAs($this->ana)->post("/api/calendario/tareas/{$uuid}/adjuntos", ['uuid' => (string) Str::uuid(), 'meta_ciphertext' => $this->env, 'archivo' => UploadedFile::fake()->create('a.bin', 5)], ['Accept' => 'application/json'])->assertCreated();
        $path = TaskAttachment::first()->path;
        $this->actingAs($this->ana)->deleteJson("/api/calendario/tareas/{$uuid}")->assertOk();
        $this->assertSame(0, Task::count() + TaskAttachment::count());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_external_invitation_requires_admin_approval_then_owner_completes_access(): void
    {
        $cal = $this->calendar($this->beto);
        $this->actingAs($this->beto)->postJson("/api/calendario/{$cal}/invitar", ['name' => 'Carla', 'email' => 'carla@empresa.cl', 'permission' => 'view'])->assertStatus(422); // ya tiene cuenta
        $this->actingAs($this->beto)->postJson("/api/calendario/{$cal}/invitar", ['name' => 'Diego Externo', 'email' => 'Diego@Externo.cl', 'permission' => 'edit'])->assertCreated();
        $this->actingAs($this->beto)->postJson("/api/calendario/{$cal}/invitar", ['name' => 'Diego', 'email' => 'diego@externo.cl', 'permission' => 'view'])->assertStatus(422); // duplicada
        Notification::assertSentTo($this->ana, InvitacionCalendarioSolicitada::class);
        $this->assertNull(User::findByEmail('diego@externo.cl'), 'no se crea la cuenta sin aprobación');

        $inv = CalendarInvitation::first();
        $this->assertStringNotContainsString('diego', (string) DB::table('calendar_invitations')->value('email'), 'correo cifrado en la base');
        $this->actingAs($this->beto)->post("/admin/usuarios/solicitudes/{$inv->id}/aprobar")->assertForbidden();
        $this->actingAs($this->ana)->get('/admin/usuarios')->assertSee('Diego Externo');
        $this->actingAs($this->ana)->post("/admin/usuarios/solicitudes/{$inv->id}/aprobar")->assertRedirect();

        $diego = User::findByEmail('diego@externo.cl');
        $this->assertSame(User::STATUS_INVITED, $diego->status);
        Notification::assertSentTo($diego, InvitacionCuenta::class);
        Notification::assertSentTo($this->beto, InvitacionCalendarioResuelta::class, fn ($n) => $n->approved);
        $this->assertSame(CalendarInvitation::APPROVED, $inv->fresh()->status);

        // aún no activa su cuenta: no se puede completar
        $this->actingAs($this->beto)->getJson('/api/calendario')->assertJsonPath('invitations.0.ready', false);
        $this->actingAs($this->beto)->postJson("/api/calendario/invitaciones/{$inv->id}/completar", ['sealed_key' => $this->sealed])->assertStatus(409);

        // activa su cuenta → el navegador de Beto sella la llave y completa el acceso
        $diego->forceFill(['status' => User::STATUS_ACTIVE, 'public_key' => $this->fx['user']['payload']['public_key']])->save();
        $this->actingAs($this->beto)->getJson('/api/calendario')->assertJsonPath('invitations.0.ready', true);
        $this->actingAs($this->carla)->postJson("/api/calendario/invitaciones/{$inv->id}/completar", ['sealed_key' => $this->sealed])->assertNotFound();
        $this->actingAs($this->beto)->postJson("/api/calendario/invitaciones/{$inv->id}/completar", ['sealed_key' => $this->sealed])->assertOk();
        $this->assertSame('edit', CalendarAccess::where('user_id', $diego->id)->value('permission'));
        $this->assertSame(CalendarInvitation::COMPLETED, $inv->fresh()->status);
    }

    public function test_admin_can_reject_invitation(): void
    {
        $cal = $this->calendar($this->beto);
        $this->actingAs($this->beto)->postJson("/api/calendario/{$cal}/invitar", ['name' => 'Eva', 'email' => 'eva@x.cl', 'permission' => 'view'])->assertCreated();
        $inv = CalendarInvitation::first();
        $this->actingAs($this->ana)->post("/admin/usuarios/solicitudes/{$inv->id}/rechazar")->assertRedirect();
        $this->assertSame(CalendarInvitation::REJECTED, $inv->fresh()->status);
        $this->assertNull(User::findByEmail('eva@x.cl'));
        Notification::assertSentTo($this->beto, InvitacionCalendarioResuelta::class, fn ($n) => ! $n->approved);
    }

    public function test_daily_digest_only_for_users_who_enable_it(): void
    {
        $cal = $this->calendar($this->ana);
        $tz = config('boveda.zona_horaria');
        $this->task($this->ana, $cal, [$this->beto], ['starts_at' => now($tz)->setTime(15, 0)->toIso8601String()]);
        $this->task($this->ana, $cal, [], ['starts_at' => now()->subDays(3)->toIso8601String()]);

        $this->actingAs($this->beto)->putJson('/api/calendario/preferencias', ['digest' => true])->assertOk();
        $this->artisan('boveda:resumen-calendario')->assertSuccessful();
        Notification::assertSentTo($this->beto, ResumenTareas::class, fn ($n) => $n->todayTimes === ['15:00'] && $n->overdue === 0);
        Notification::assertNotSentTo($this->ana, ResumenTareas::class);
    }

    public function test_deleting_account_removes_calendar(): void
    {
        $cal = $this->calendar($this->beto);
        $this->task($this->beto, $cal, [$this->carla]);
        $this->beto->delete();
        $this->assertSame(0, Calendar::count() + Task::count());
        $this->actingAs($this->carla)->getJson('/api/calendario/tareas'.$this->range())->assertJsonCount(0, 'tasks');
    }
}
