<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

class ModulosTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;

    private User $beto;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Admin', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Usuario', 'beto@empresa.cl', false, 'user');
    }

    private function assign(array $map)
    {
        return $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => $map]);
    }

    public function test_defaults_by_role(): void
    {
        $this->assertSame(['claves', 'calendario', 'listas'], $this->beto->moduleKeys());
        $this->assertSame(['claves', 'calendario', 'listas', 'usuarios', 'auditoria'], $this->ana->moduleKeys());
        $this->actingAs($this->beto)->get('/admin/modulos')->assertForbidden();
        $this->actingAs($this->ana)->get('/admin/modulos')->assertOk()->assertSee('Beto Usuario')->assertSee('solo administradores');
    }

    public function test_removing_a_module_hides_it_and_blocks_access(): void
    {
        $this->assign([$this->beto->id => ['claves', 'listas']])->assertRedirect('/admin/modulos');
        $beto = $this->beto->fresh();
        $this->assertFalse($beto->hasModule('calendario'));
        $this->assertSame(1, AuditLog::where('event', 'usuario.modulos')->count());

        $this->actingAs($beto)->get('/calendario')->assertForbidden();
        $this->actingAs($beto)->getJson('/api/calendario')->assertForbidden();
        $this->actingAs($beto)->get('/perfil')->assertOk()->assertDontSee('href="'.route('calendario').'"', false)->assertSee('Mis claves de aplicación');

        // no aparece para compartir agenda ni asignar tareas
        $names = collect($this->actingAs($this->ana)->getJson('/api/boveda/destinatarios?modulo=calendario')->json('recipients'))->pluck('name');
        $this->assertNotContains('Beto Usuario', $names);
        $this->assertContains('Beto Usuario', collect($this->actingAs($this->ana)->getJson('/api/boveda/destinatarios?modulo=claves')->json('recipients'))->pluck('name'));

        $cal = (string) Str::uuid();
        $env = $this->fx['item']['create']['ciphertext'];
        $this->actingAs($this->ana)->postJson('/api/calendario', ['uuid' => $cal, 'meta_ciphertext' => $env, 'owner_key' => $this->fx['item']['create']['owner_key']])->assertCreated();
        $this->actingAs($this->ana)->postJson("/api/calendario/{$cal}/compartir", ['user_id' => $beto->id, 'sealed_key' => $this->fx['item']['sealed_for_user'], 'permission' => 'view'])->assertStatus(422);
        $this->actingAs($this->ana)->postJson('/api/calendario/tareas', [
            'uuid' => (string) Str::uuid(), 'calendar' => $cal, 'starts_at' => now()->toIso8601String(), 'status' => 'pendiente',
            'ciphertext' => $env, 'calendar_key' => $this->fx['item']['create']['owner_key'], 'assignees' => [$beto->id => $this->fx['item']['sealed_for_user']],
        ])->assertStatus(422);
    }

    public function test_home_is_first_assigned_module_or_profile(): void
    {
        $this->assign([$this->beto->id => ['calendario']]);
        $this->actingAs($this->beto->fresh())->get('/')->assertRedirect(route('calendario'));
        $this->actingAs($this->beto->fresh())->get('/boveda')->assertForbidden();
        // Mi perfil sigue pudiendo leer sus sobres para transferir la bóveda
        $this->actingAs($this->beto->fresh())->getJson('/api/boveda/items')->assertOk();

        $this->assign([$this->beto->id => ['']]);
        $this->assertSame([], $this->beto->fresh()->moduleKeys());
        $this->actingAs($this->beto->fresh())->get('/inicio')->assertRedirect(route('perfil'));
    }

    public function test_admin_modules_only_for_admins_and_admin_never_loses_module_assignment(): void
    {
        $this->assign([$this->beto->id => ['claves', 'usuarios', 'auditoria', 'inventado']]);
        $this->assertSame(['claves'], $this->beto->fresh()->moduleKeys());
        $this->actingAs($this->beto->fresh())->get('/admin/usuarios')->assertForbidden();

        $this->assign([$this->ana->id => ['claves']]);
        $ana = $this->ana->fresh();
        $this->actingAs($ana)->get('/admin/usuarios')->assertForbidden();
        $this->actingAs($ana)->get('/admin/auditoria')->assertForbidden();
        $this->actingAs($ana)->get('/admin/modulos')->assertOk();   // siempre puede volver a asignarse módulos
    }

    public function test_promoting_to_admin_adds_admin_modules(): void
    {
        $this->assign([$this->beto->id => ['claves']]);
        $this->actingAs($this->ana)->put("/admin/usuarios/{$this->beto->id}", ['name' => 'Beto Usuario', 'email' => 'beto@empresa.cl', 'is_admin' => 1])->assertRedirect();
        $this->assertSame(['claves', 'usuarios', 'auditoria'], $this->beto->fresh()->moduleKeys());
    }

    public function test_test_accounts_command_creates_and_removes_accounts(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $p = $this->fx['user']['payload'];
        Process::fake(['*' => Process::result(json_encode([['payload' => $p, 'recoveryKey' => 'AAAA'], ['payload' => $p, 'recoveryKey' => 'BBBB']]))]);

        $this->artisan('usuarios:prueba', ['--cantidad' => 2, '--dominio' => 'pruebas.cl'])->assertSuccessful();
        Process::assertRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'crear-usuarios-prueba.mjs'));
        $u = User::findByEmail('prueba1@pruebas.cl');
        $this->assertNotNull($u);
        $this->assertTrue($u->isActive() && $u->hasTwoFactor());
        $this->assertSame($u->two_factor_secret, User::findByEmail('prueba2@pruebas.cl')->two_factor_secret, 'un solo Google Authenticator para todas');
        $this->assertSame(['claves', 'calendario', 'listas'], $u->moduleKeys());

        // inicia sesión con la contraseña común (el navegador envía el authKey derivado)
        $this->postJson('/login', ['email' => 'prueba1@pruebas.cl', 'auth_key' => $p['auth_key']])->assertOk()->assertJson(['next' => 'two_factor']);

        $this->artisan('usuarios:prueba', ['--eliminar' => true])->expectsConfirmation('¿Eliminar estas cuentas y todos sus datos (claves, agendas, tareas, bases de datos)?', 'yes')->assertSuccessful();
        $this->assertNull(User::findByEmail('prueba1@pruebas.cl'));
        $this->assertNotNull(User::findByEmail('beto@empresa.cl'));
    }
}
