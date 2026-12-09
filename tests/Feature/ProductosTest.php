<?php

namespace Tests\Feature;

use App\Models\ItemAccess;
use App\Models\User;
use App\Models\VaultItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

class ProductosTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;

    private User $beto;

    private User $carla;

    private array $item;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Admin', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Usuario', 'beto@empresa.cl', false, 'user');
        $this->carla = $this->activate('Carla Ajena', 'carla@empresa.cl', false, 'user');
        $this->item = $this->fx['item'];
    }

    private function create(): string
    {
        $this->actingAs($this->ana)->postJson('/api/boveda/items', $this->item['create'])->assertCreated();

        return $this->item['create']['uuid'];
    }

    private function share(string $uuid, string $permission): void
    {
        $this->actingAs($this->ana)->postJson("/api/boveda/items/{$uuid}/compartir", [
            'user_id' => $this->beto->id, 'sealed_key' => $this->item['sealed_for_user'], 'permission' => $permission,
        ])->assertOk();
    }

    public function test_owner_creates_and_lists_encrypted_item(): void
    {
        $uuid = $this->create();
        $items = $this->actingAs($this->ana)->getJson('/api/boveda/items')->assertOk()->json('items');

        $this->assertCount(1, $items);
        $this->assertSame($uuid, $items[0]['uuid']);
        $this->assertSame('owner', $items[0]['permission']);
        $this->assertStringNotContainsString('Zoom', VaultItem::first()->ciphertext);
        $this->assertStringNotContainsString('secreto-1', json_encode(VaultItem::first()->toArray()));
    }

    public function test_plaintext_is_rejected(): void
    {
        $bad = ['ciphertext' => '{"producto":"Zoom"}'] + $this->item['create'];
        $this->actingAs($this->ana)->postJson('/api/boveda/items', $bad)->assertStatus(422)->assertJsonValidationErrors('ciphertext');
    }

    public function test_other_users_cannot_see_or_touch_item(): void
    {
        $uuid = $this->create();

        $this->actingAs($this->carla)->getJson('/api/boveda/items')->assertOk()->assertJsonCount(0, 'items');
        $this->actingAs($this->carla)->putJson("/api/boveda/items/{$uuid}", ['ciphertext' => $this->item['edited_ciphertext'], 'revision' => 1])->assertNotFound();
        $this->actingAs($this->carla)->deleteJson("/api/boveda/items/{$uuid}")->assertNotFound();
    }

    public function test_view_share_is_read_only_and_edit_share_can_update(): void
    {
        $uuid = $this->create();
        $this->share($uuid, 'view');

        $shared = $this->actingAs($this->beto)->getJson('/api/boveda/items')->assertOk()->json('items.0');
        $this->assertSame('view', $shared['permission']);
        $this->assertSame($this->item['sealed_for_user'], $shared['sealed_key']);
        $this->assertSame('Ana Admin', $shared['owner_name']);
        $this->actingAs($this->beto)->putJson("/api/boveda/items/{$uuid}", ['ciphertext' => $this->item['edited_ciphertext'], 'revision' => 1])->assertForbidden();

        $this->share($uuid, 'edit');
        $this->assertSame(1, ItemAccess::count(), 'cambiar el permiso no duplica el acceso');
        $this->actingAs($this->beto)->putJson("/api/boveda/items/{$uuid}", ['ciphertext' => $this->item['edited_ciphertext'], 'revision' => 1])
            ->assertOk()->assertJson(['revision' => 2]);

        // edición con versión vieja → conflicto, no se sobrescribe
        $this->actingAs($this->ana)->putJson("/api/boveda/items/{$uuid}", ['ciphertext' => $this->item['create']['ciphertext'], 'revision' => 1])
            ->assertStatus(409)->assertJson(['conflict' => true]);
        $this->assertSame($this->item['edited_ciphertext'], VaultItem::first()->ciphertext);

        // solo el dueño comparte y elimina
        $this->actingAs($this->beto)->deleteJson("/api/boveda/items/{$uuid}")->assertForbidden();
        $this->actingAs($this->beto)->postJson("/api/boveda/items/{$uuid}/compartir", [
            'user_id' => $this->carla->id, 'sealed_key' => $this->item['sealed_for_user'], 'permission' => 'view',
        ])->assertForbidden();
    }

    public function test_cannot_share_with_suspended_user_or_self(): void
    {
        $uuid = $this->create();
        $this->beto->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->actingAs($this->ana)->postJson("/api/boveda/items/{$uuid}/compartir", [
            'user_id' => $this->beto->id, 'sealed_key' => $this->item['sealed_for_user'], 'permission' => 'view',
        ])->assertStatus(422);
        $this->actingAs($this->ana)->postJson("/api/boveda/items/{$uuid}/compartir", [
            'user_id' => $this->ana->id, 'sealed_key' => $this->item['sealed_for_user'], 'permission' => 'view',
        ])->assertStatus(422);
    }

    public function test_revoke_rotates_item_and_removes_access(): void
    {
        $uuid = $this->create();
        $this->share($uuid, 'edit');
        $rot = $this->item['rotated'];

        // la lista de quienes conservan acceso debe coincidir (aquí: nadie)
        $this->actingAs($this->ana)->postJson("/api/boveda/items/{$uuid}/revocar", [
            'user_id' => $this->beto->id, 'ciphertext' => $rot['ciphertext'], 'owner_key' => $rot['owner_key'],
            'revision' => 1, 'shares' => [(string) $this->carla->id => $this->item['sealed_for_user']],
        ])->assertStatus(409);

        $this->actingAs($this->ana)->postJson("/api/boveda/items/{$uuid}/revocar", [
            'user_id' => $this->beto->id, 'ciphertext' => $rot['ciphertext'], 'owner_key' => $rot['owner_key'],
            'revision' => 1, 'shares' => [],
        ])->assertOk()->assertJson(['revision' => 2]);

        $item = VaultItem::first();
        $this->assertSame($rot['ciphertext'], $item->ciphertext);
        $this->assertSame($rot['owner_key'], $item->owner_key);
        $this->assertSame(0, ItemAccess::count());
        $this->actingAs($this->beto)->getJson('/api/boveda/items')->assertJsonCount(0, 'items');
    }

    public function test_recipients_lists_only_other_active_users(): void
    {
        $this->carla->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $list = $this->actingAs($this->ana)->getJson('/api/boveda/destinatarios')->assertOk()->json('recipients');

        $this->assertSame([$this->beto->id], array_column($list, 'user_id'));
        $this->assertArrayHasKey('public_key', $list[0]);
    }

    public function test_owner_deletes_item_and_its_shares(): void
    {
        $uuid = $this->create();
        $this->share($uuid, 'view');
        $this->actingAs($this->ana)->deleteJson("/api/boveda/items/{$uuid}")->assertOk();

        $this->assertSame(0, VaultItem::count());
        $this->assertSame(0, ItemAccess::count());
    }
}
