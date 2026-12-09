<?php

namespace Tests\Feature;

use App\Models\ItemAccess;
use App\Models\User;
use App\Models\VaultItem;
use App\Notifications\CuentaEliminada;
use App\Notifications\CuentaReactivada;
use App\Notifications\CuentaSuspendida;
use App\Notifications\InvitacionCuenta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

class AdminUsuariosTest extends TestCase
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

    public function test_only_admins_reach_the_panel(): void
    {
        $this->actingAs($this->beto)->get('/admin/usuarios')->assertForbidden();
        $this->actingAs($this->ana)->get('/admin/usuarios')->assertOk()->assertSee('Beto Usuario')->assertSee('beto@empresa.cl');
        $this->actingAs($this->ana)->get('/boveda')->assertOk()->assertSee('Usuarios');
        $this->actingAs($this->beto)->get('/boveda')->assertOk()->assertDontSee('href="'.route('admin.usuarios').'"', false);
    }

    public function test_admin_creates_profile_and_invitation_email_is_sent(): void
    {
        $this->actingAs($this->ana)->post('/admin/usuarios', ['name' => 'Carla Nueva', 'email' => 'carla@empresa.cl'])
            ->assertRedirect()->assertSessionHas('ok');

        $carla = User::findByEmail('carla@empresa.cl');
        $this->assertSame(User::STATUS_INVITED, $carla->status);
        $this->assertFalse($carla->is_admin);
        Notification::assertSentTo($carla, InvitacionCuenta::class);

        // reenviar invitación
        $this->actingAs($this->ana)->post("/admin/usuarios/{$carla->id}/reenviar")->assertSessionHas('ok');
        Notification::assertSentToTimes($carla, InvitacionCuenta::class, 2);

        // no se puede invitar a alguien activo
        $this->actingAs($this->ana)->post('/admin/usuarios', ['name' => 'X', 'email' => 'beto@empresa.cl'])->assertSessionHasErrors('email');
    }

    public function test_admin_edits_profile(): void
    {
        $this->actingAs($this->ana)->get("/admin/usuarios/{$this->beto->id}/editar")->assertOk()->assertSee('beto@empresa.cl');
        $this->actingAs($this->ana)->put("/admin/usuarios/{$this->beto->id}", ['name' => 'Roberto U.', 'email' => 'roberto@empresa.cl', 'is_admin' => '1'])
            ->assertRedirect(route('admin.usuarios'));

        $beto = $this->beto->fresh();
        $this->assertSame('Roberto U.', $beto->name);
        $this->assertSame('roberto@empresa.cl', $beto->email);
        $this->assertTrue($beto->is_admin);
        $this->assertNotNull(User::findByEmail('roberto@empresa.cl'));
        $this->assertNull(User::findByEmail('beto@empresa.cl'));

        // correo repetido
        $this->actingAs($this->ana)->put("/admin/usuarios/{$this->beto->id}", ['name' => 'R', 'email' => 'ana@empresa.cl'])->assertSessionHasErrors('email');
    }

    public function test_admin_cannot_remove_own_admin_role_or_last_admin(): void
    {
        $this->actingAs($this->ana)->put("/admin/usuarios/{$this->ana->id}", ['name' => 'Ana', 'email' => 'ana@empresa.cl'])->assertSessionHasErrors('is_admin');
        $this->assertTrue($this->ana->fresh()->is_admin);
    }

    public function test_suspend_and_reactivate(): void
    {
        $this->actingAs($this->ana)->post("/admin/usuarios/{$this->beto->id}/suspender")->assertSessionHas('ok');
        $this->assertSame(User::STATUS_SUSPENDED, $this->beto->fresh()->status);
        Notification::assertSentTo($this->beto, CuentaSuspendida::class);

        // suspendido no puede iniciar sesión
        $this->postJson('/login', ['email' => 'beto@empresa.cl', 'auth_key' => $this->fx['user']['payload']['auth_key']])->assertForbidden();

        $this->actingAs($this->ana)->post("/admin/usuarios/{$this->beto->id}/reactivar")->assertSessionHas('ok');
        $this->assertSame(User::STATUS_ACTIVE, $this->beto->fresh()->status);
        Notification::assertSentTo($this->beto, CuentaReactivada::class);

        // no puede suspenderse a sí mismo
        $this->actingAs($this->ana)->post("/admin/usuarios/{$this->ana->id}/suspender")->assertSessionHasErrors('general');
        $this->assertTrue($this->ana->fresh()->isActive());
    }

    public function test_delete_profile_removes_items_and_notifies(): void
    {
        $this->actingAs($this->beto)->postJson('/api/boveda/items', $this->fx['item']['create'])->assertCreated();
        $this->actingAs($this->ana)->delete("/admin/usuarios/{$this->beto->id}")->assertRedirect(route('admin.usuarios'));

        $this->assertNull(User::find($this->beto->id));
        $this->assertSame(0, VaultItem::count());
        Notification::assertSentOnDemand(CuentaEliminada::class, fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'beto@empresa.cl');

        $this->actingAs($this->ana)->delete("/admin/usuarios/{$this->ana->id}")->assertSessionHasErrors('general');
    }

    public function test_only_organization_key_holder_cannot_be_deleted(): void
    {
        $carla = $this->activate('Carla Admin', 'carla@empresa.cl', true, 'user');
        $this->actingAs($carla)->delete("/admin/usuarios/{$this->ana->id}")->assertSessionHasErrors('general');
        $this->assertNotNull(User::find($this->ana->id));
    }
}
