<?php

namespace Tests\Feature;

use App\Models\AcademiaInbox;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/** Integración con la Academia Efecto Educativo (1.10.0): los cambios se cifran al recibirlos para la responsable. */
class AcademiaTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private const TOKEN = 'bvd_academia_0123456789abcdef0123456789abcdef';

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Gerencia', 'ana@empresa.cl', true, 'admin');
        $this->actingAs($this->ana)->put('/admin/modulos', [
            'modulos' => [$this->ana->id => ['claves', 'listas', 'usuarios', 'auditoria']],
        ])->assertRedirect();
        $this->app['auth']->forgetGuards();
        config(['academia.token' => hash('sha256', self::TOKEN), 'academia.responsable' => 'ana@empresa.cl']);
    }

    private function cambios(): array
    {
        return ['items' => [
            ['clave' => 'docente:12', 'tipo' => 'docentes', 'actualizado' => '2026-12-09 10:00:00',
                'valores' => ['nombre' => 'Marta Soto', 'correo' => 'marta@losandes.cl', 'empresa' => 'Colegio Los Andes', 'c_cursos_terminados' => 2]],
            ['clave' => 'curso:12:operatoria', 'tipo' => 'cursos', 'valores' => ['nombre' => 'Marta Soto', 'c_curso' => 'Operatoria', 'c_avance' => '100%']],
            ['clave' => 'docente:40', 'tipo' => 'docentes', 'eliminado' => true],
        ]];
    }

    public function test_connection_key_is_required(): void
    {
        $this->getJson('/api/academia')->assertUnauthorized();
        $this->withToken('incorrecta')->getJson('/api/academia')->assertUnauthorized();
        $this->withToken(self::TOKEN)->getJson('/api/academia')->assertOk()->assertJsonPath('responsable', true)->assertJsonPath('pendientes', 0);
        $this->withToken('incorrecta')->postJson('/api/academia', $this->cambios())->assertUnauthorized();
        config(['academia.token' => '']);
        $this->withToken(self::TOKEN)->getJson('/api/academia')->assertUnauthorized();   // sin llave configurada no entra nadie
        $this->assertSame(0, AcademiaInbox::count());
    }

    public function test_changes_are_encrypted_on_arrival_for_the_responsable_and_the_organization(): void
    {
        $this->withToken(self::TOKEN)->postJson('/api/academia', $this->cambios())->assertCreated()->assertJsonPath('recibidos', 3);
        $this->assertSame(3, AcademiaInbox::count());
        $e = AcademiaInbox::where('clave', 'docente:12')->first();
        $this->assertSame('docentes', $e->tipo);
        $this->assertStringStartsWith('v1.', $e->ciphertext);
        $this->assertEqualsCanonicalizing([(string) $this->ana->id, 'org'], array_keys($e->llaves));
        foreach (DB::table('academia_inbox')->get() as $row) {
            foreach (['Marta', 'Los Andes', 'losandes', 'Operatoria'] as $t) {
                $this->assertStringNotContainsString($t, json_encode($row), "«{$t}» no queda legible");
            }
        }
        $this->assertTrue(AuditLog::where('event', 'academia.recibido')->exists());

        // una versión nueva del mismo registro reemplaza la que esperaba
        $this->withToken(self::TOKEN)->postJson('/api/academia', ['items' => [['clave' => 'docente:12', 'tipo' => 'docentes', 'valores' => ['nombre' => 'Marta Soto R.']]]])->assertCreated();
        $this->assertSame(3, AcademiaInbox::count());
        $this->assertNotSame($e->uuid, AcademiaInbox::where('clave', 'docente:12')->value('uuid'));
    }

    public function test_invalid_changes_are_rejected(): void
    {
        $mal = fn (array $item) => $this->withToken(self::TOKEN)->postJson('/api/academia', ['items' => [$item]]);
        $mal(['clave' => 'docente:1', 'tipo' => 'otro', 'valores' => ['nombre' => 'x']])->assertStatus(422);
        $mal(['clave' => 'con espacios', 'tipo' => 'docentes', 'valores' => ['nombre' => 'x']])->assertStatus(422);
        $mal(['clave' => 'docente:1', 'tipo' => 'docentes'])->assertStatus(422);                       // ni valores ni eliminación
        $mal(['clave' => 'docente:1', 'tipo' => 'docentes', 'valores' => ['Nombre Raro' => 'x']])->assertStatus(422);
        $mal(['clave' => 'docente:1', 'tipo' => 'docentes', 'valores' => ['nombre' => ['a', 'b']]])->assertStatus(422);
        $this->assertSame(0, AcademiaInbox::count());

        // sin responsable válida no hay a quién cifrarlo
        config(['academia.responsable' => 'nadie@empresa.cl']);
        $mal(['clave' => 'docente:1', 'tipo' => 'docentes', 'valores' => ['nombre' => 'x']])->assertStatus(503);
    }

    public function test_only_the_responsable_gets_pending_changes_and_marks_them_processed(): void
    {
        $this->withToken(self::TOKEN)->postJson('/api/academia', $this->cambios())->assertCreated();
        $beto = $this->activate('Beto Ventas', 'beto@empresa.cl', false, 'user');
        $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => [
            $this->ana->id => ['claves', 'listas', 'usuarios', 'auditoria'], $beto->id => ['claves', 'listas'],
        ]]);
        $this->actingAs($beto->fresh())->getJson('/api/academia/pendientes')->assertForbidden();
        $this->actingAs($beto->fresh())->get('/bases-de-datos')->assertOk()->assertDontSee('academia/pendientes');

        $r = $this->actingAs($this->ana->fresh())->getJson('/api/academia/pendientes')->assertOk()->assertJsonPath('total', 3)->json();
        $this->assertCount(3, $r['items']);
        $this->assertSame(AcademiaInbox::where('clave', 'docente:12')->first()->llaves[(string) $this->ana->id], collect($r['items'])->firstWhere('tipo', 'docentes')['llave']);
        $this->actingAs($this->ana->fresh())->get('/bases-de-datos')->assertOk()->assertSee('academia\/pendientes', false);

        $uuids = array_column($r['items'], 'uuid');
        $this->actingAs($this->ana->fresh())->postJson('/api/academia/procesados', ['uuids' => array_slice($uuids, 0, 2), 'creados' => 1, 'actualizados' => 0, 'eliminados' => 1])
            ->assertOk()->assertJsonPath('borrados', 2)->assertJsonPath('quedan', 1);
        $this->assertTrue(AuditLog::where('event', 'academia.incorporado')->exists());
    }

    public function test_unprocessed_changes_are_pruned_after_the_configured_days(): void
    {
        $this->withToken(self::TOKEN)->postJson('/api/academia', $this->cambios())->assertCreated();
        AcademiaInbox::query()->update(['created_at' => now()->subDays(config('academia.conservar_dias') + 1)]);
        $this->artisan('boveda:podar')->assertSuccessful();
        $this->assertSame(0, AcademiaInbox::count());
    }
}
