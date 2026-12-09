<?php

namespace Tests\Feature;

use App\Models\ItemAccess;
use App\Models\User;
use App\Models\VaultItem;
use App\Notifications\ContrasenaCambiada;
use App\Notifications\CuentaEliminada;
use App\Notifications\TransferenciaRealizada;
use App\Notifications\TransferenciaRecibida;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

class PerfilTest extends TestCase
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

    private function anaKey(): string
    {
        return $this->fx['admin']['payload']['auth_key'];
    }

    private function betoKey(): string
    {
        return $this->fx['user']['payload']['auth_key'];
    }

    public function test_profile_page_and_name_change(): void
    {
        $this->actingAs($this->beto)->get('/perfil')->assertOk()
            ->assertSee('Datos personales')->assertSee('Transferir mi bóveda')->assertSee('ELIMINAR')->assertSee('beto@empresa.cl');

        $this->actingAs($this->beto)->put('/perfil/nombre', ['name' => 'Roberto Usuario'])->assertSessionHas('ok');
        $this->assertSame('Roberto Usuario', $this->beto->fresh()->name);
        $this->actingAs($this->beto)->put('/perfil/nombre', ['name' => ''])->assertSessionHasErrors('name');
    }

    public function test_change_master_password(): void
    {
        $new = $this->fx['recovery']['payload'];

        $this->actingAs($this->beto)->postJson('/perfil/contrasena', ['current_auth_key' => $this->anaKey()] + $new)
            ->assertStatus(422)->assertJson(['message' => 'La contraseña maestra actual no es correcta.']);

        $this->actingAs($this->beto)->postJson('/perfil/contrasena', ['current_auth_key' => $this->betoKey()] + $new)->assertOk();

        $beto = $this->beto->fresh();
        $this->assertTrue(Hash::check($this->fx['recovery']['new_auth_key'], $beto->auth_hash));
        $this->assertSame($new['protected_vault_key'], $beto->protected_vault_key);
        $this->assertSame($new['recovery_vault_key'], $beto->recovery_vault_key);
        Notification::assertSentTo($beto, ContrasenaCambiada::class);
    }

    public function test_wrong_current_password_is_rate_limited(): void
    {
        foreach (range(1, 5) as $_) {
            $this->actingAs($this->beto)->deleteJson('/perfil', ['current_auth_key' => $this->anaKey(), 'confirmacion' => 'ELIMINAR'])->assertStatus(422);
        }
        $this->actingAs($this->beto)->deleteJson('/perfil', ['current_auth_key' => $this->betoKey(), 'confirmacion' => 'ELIMINAR'])->assertStatus(429);
        $this->assertNotNull(User::find($this->beto->id));
    }

    public function test_transfer_vault_to_another_user(): void
    {
        $item = $this->fx['item'];
        $uuid = $item['create']['uuid'];
        $this->actingAs($this->ana)->postJson('/api/boveda/items', $item['create'])->assertCreated();
        $this->actingAs($this->ana)->postJson("/api/boveda/items/{$uuid}/compartir", [
            'user_id' => $this->beto->id, 'sealed_key' => $item['sealed_for_user'], 'permission' => 'view',
        ])->assertOk();

        // la lista debe incluir exactamente todos los productos propios
        $this->actingAs($this->ana)->postJson('/perfil/transferir', [
            'current_auth_key' => $this->anaKey(), 'recipient_id' => $this->beto->id,
            'items' => ['00000000-0000-4000-8000-000000000000' => $item['sealed_for_user']], 'lists' => [],
        ])->assertStatus(409);

        $this->actingAs($this->ana)->postJson('/perfil/transferir', [
            'current_auth_key' => $this->anaKey(), 'recipient_id' => $this->beto->id,
            'items' => [$uuid => $item['sealed_for_user']], 'lists' => [],
        ])->assertOk()->assertJson(['count' => 1, 'lists' => 0, 'recipient' => 'Beto Usuario']);

        $vi = VaultItem::first();
        $this->assertSame($this->beto->id, $vi->owner_id);
        $this->assertSame($item['sealed_for_user'], $vi->owner_key);
        $this->assertSame(0, ItemAccess::count());
        Notification::assertSentTo($this->beto, TransferenciaRecibida::class);
        Notification::assertSentTo($this->ana, TransferenciaRealizada::class);

        // Ana ya no lo ve; Beto lo ve como dueño y normaliza la llave
        $this->actingAs($this->ana)->getJson('/api/boveda/items')->assertJsonCount(0, 'items');
        $this->actingAs($this->beto)->getJson('/api/boveda/items')->assertJsonPath('items.0.permission', 'owner');
        $this->actingAs($this->beto)->putJson("/api/boveda/items/{$uuid}/llave", ['owner_key' => $item['create']['owner_key']])->assertOk();
        $this->actingAs($this->ana)->putJson("/api/boveda/items/{$uuid}/llave", ['owner_key' => $item['create']['owner_key']])->assertNotFound();
    }

    public function test_cannot_transfer_to_self_or_suspended_user(): void
    {
        $item = $this->fx['item'];
        $this->actingAs($this->ana)->postJson('/api/boveda/items', $item['create'])->assertCreated();
        $payload = ['current_auth_key' => $this->anaKey(), 'items' => [$item['create']['uuid'] => $item['sealed_for_user']], 'lists' => []];

        $this->actingAs($this->ana)->postJson('/perfil/transferir', $payload + ['recipient_id' => $this->ana->id])->assertStatus(422);
        $this->beto->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->actingAs($this->ana)->postJson('/perfil/transferir', $payload + ['recipient_id' => $this->beto->id])->assertStatus(422);
        $this->assertSame($this->ana->id, VaultItem::first()->owner_id);
    }

    public function test_user_deletes_own_account(): void
    {
        $this->actingAs($this->beto)->deleteJson('/perfil', ['current_auth_key' => $this->betoKey(), 'confirmacion' => 'eliminar'])->assertStatus(422);

        $this->actingAs($this->beto)->deleteJson('/perfil', ['current_auth_key' => $this->betoKey(), 'confirmacion' => 'ELIMINAR'])
            ->assertOk()->assertJson(['redirect' => route('login', ['cuenta' => 'eliminada'])]);

        $this->assertNull(User::find($this->beto->id));
        $this->assertGuest();
        Notification::assertSentOnDemand(CuentaEliminada::class, fn ($n, $c, AnonymousNotifiable $to) => $to->routes['mail'] === 'beto@empresa.cl' && $n->porAdmin === false);
        $this->get('/login?cuenta=eliminada')->assertSee('Tu cuenta fue eliminada');
    }

    public function test_last_admin_cannot_delete_own_account(): void
    {
        $this->actingAs($this->ana)->get('/perfil')->assertOk()->assertSee('único administrador activo');
        $this->actingAs($this->ana)->deleteJson('/perfil', ['current_auth_key' => $this->anaKey(), 'confirmacion' => 'ELIMINAR'])->assertStatus(409);
        $this->assertNotNull(User::find($this->ana->id));
    }
}
