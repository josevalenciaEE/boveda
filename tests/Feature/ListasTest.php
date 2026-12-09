<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DataList;
use App\Models\DataListAccess;
use App\Models\DataRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/**
 * Bases de datos internas. El servidor solo maneja sobres cifrados: aquí se usan sobres del fixture
 * (el formato es lo que valida el servidor) y se verifica quién puede obtenerlos y modificarlos.
 */
class ListasTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;

    private User $beto;

    private User $carla;

    private string $env;

    private string $sealed;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Admin', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Usuario', 'beto@empresa.cl', false, 'user');
        $this->carla = $this->activate('Carla Ajena', 'carla@empresa.cl', false, 'user');
        $this->env = $this->fx['item']['create']['ciphertext'];
        $this->sealed = $this->fx['item']['sealed_for_user'];
    }

    private function createList(?User $as = null): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($as ?? $this->ana)->postJson('/api/listas', [
            'uuid' => $uuid, 'meta_ciphertext' => $this->env, 'owner_key' => $this->fx['item']['create']['owner_key'],
        ])->assertCreated();

        return $uuid;
    }

    private function records(int $n): array
    {
        return array_map(fn () => ['uuid' => (string) Str::uuid(), 'ciphertext' => $this->env], range(1, $n));
    }

    private function share(string $uuid, string $permission): void
    {
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/compartir", [
            'user_id' => $this->beto->id, 'sealed_key' => $this->sealed, 'permission' => $permission,
        ])->assertOk();
    }

    public function test_page_requires_login_and_renders(): void
    {
        $this->get('/bases-de-datos')->assertRedirect('/login');
        $this->actingAs($this->beto)->get('/bases-de-datos')->assertOk()->assertSee('Nueva base de datos');
    }

    public function test_owner_creates_list_and_saves_records_in_batches(): void
    {
        $uuid = $this->createList();
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/registros", ['records' => $this->records(3), 'origen' => 'pegado'])
            ->assertOk()->assertJson(['created' => 3, 'updated' => 0, 'total' => 3]);

        $first = DataRecord::first();
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/registros", ['records' => [['uuid' => $first->uuid, 'ciphertext' => $this->env]], 'origen' => 'edicion'])
            ->assertOk()->assertJson(['created' => 0, 'updated' => 1, 'total' => 3]);

        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/registros", ['records' => $this->records(501)])->assertStatus(422);
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/registros", ['records' => [['uuid' => (string) Str::uuid(), 'ciphertext' => 'texto plano']]])->assertStatus(422);

        $lists = $this->actingAs($this->ana)->getJson('/api/listas')->assertOk()->json('lists');
        $this->assertCount(1, $lists);
        $this->assertSame('owner', $lists[0]['permission']);
        $this->assertSame(3, $lists[0]['record_count']);
        $this->assertCount(3, $this->actingAs($this->ana)->getJson("/api/listas/{$uuid}/registros")->json('records'));
        $this->assertSame(1, AuditLog::where('event', 'lista.creada')->count());
    }

    public function test_records_cannot_be_moved_between_lists_by_uuid(): void
    {
        $a = $this->createList();
        $b = $this->createList();
        $rec = $this->records(1);
        $this->actingAs($this->ana)->postJson("/api/listas/{$a}/registros", ['records' => $rec])->assertOk();
        $this->actingAs($this->ana)->postJson("/api/listas/{$b}/registros", ['records' => $rec])->assertStatus(422);
        $this->assertSame(DataList::where('uuid', $a)->value('id'), DataRecord::first()->data_list_id);
    }

    public function test_max_records_per_list(): void
    {
        $uuid = $this->createList();
        DataList::where('uuid', $uuid)->update(['record_count' => DataList::MAX_RECORDS - 1]);
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/registros", ['records' => $this->records(2)])->assertStatus(422);
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/registros", ['records' => $this->records(1)])->assertOk();
    }

    public function test_others_and_admin_cannot_read_unshared_list(): void
    {
        $uuid = $this->createList($this->beto);
        // Ana es administradora, pero la lista es de Beto y no está compartida con ella
        $this->actingAs($this->ana)->getJson('/api/listas')->assertJsonCount(0, 'lists');
        $this->actingAs($this->ana)->getJson("/api/listas/{$uuid}/registros")->assertNotFound();
        $this->actingAs($this->carla)->putJson("/api/listas/{$uuid}", ['meta_ciphertext' => $this->env, 'revision' => 1])->assertNotFound();
        $this->actingAs($this->carla)->deleteJson("/api/listas/{$uuid}")->assertNotFound();
    }

    public function test_view_permission_reads_and_exports_but_cannot_modify(): void
    {
        $uuid = $this->createList();
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/registros", ['records' => $this->records(2)])->assertOk();
        $this->share($uuid, 'view');

        $lists = $this->actingAs($this->beto)->getJson('/api/listas')->json('lists');
        $this->assertSame('view', $lists[0]['permission']);
        $this->assertSame($this->sealed, $lists[0]['sealed_key']);
        $this->assertSame('Ana Admin', $lists[0]['owner_name']);
        $this->assertArrayNotHasKey('owner_key', $lists[0]);

        $this->actingAs($this->beto)->getJson("/api/listas/{$uuid}/registros")->assertOk()->assertJsonCount(2, 'records');
        $this->actingAs($this->beto)->postJson("/api/listas/{$uuid}/exportada", ['formato' => 'csv', 'cantidad' => 2])->assertOk();
        $this->actingAs($this->beto)->postJson("/api/listas/{$uuid}/exportada", ['formato' => 'xls', 'cantidad' => 2])->assertStatus(422);
        $this->assertSame(1, AuditLog::where('event', 'lista.exportada')->count());

        $this->actingAs($this->beto)->postJson("/api/listas/{$uuid}/registros", ['records' => $this->records(1)])->assertForbidden();
        $this->actingAs($this->beto)->postJson("/api/listas/{$uuid}/registros/eliminar", ['uuids' => [DataRecord::first()->uuid]])->assertForbidden();
        $this->actingAs($this->beto)->putJson("/api/listas/{$uuid}", ['meta_ciphertext' => $this->env, 'revision' => 1])->assertForbidden();
        $this->actingAs($this->beto)->deleteJson("/api/listas/{$uuid}")->assertForbidden();
        $this->actingAs($this->beto)->postJson("/api/listas/{$uuid}/compartir", ['user_id' => $this->carla->id, 'sealed_key' => $this->sealed, 'permission' => 'view'])->assertForbidden();
    }

    public function test_edit_permission_modifies_records_and_fields_with_revision_check(): void
    {
        $uuid = $this->createList();
        $this->share($uuid, 'edit');
        $this->actingAs($this->beto)->postJson("/api/listas/{$uuid}/registros", ['records' => $this->records(2)])->assertOk();
        $this->actingAs($this->beto)->putJson("/api/listas/{$uuid}", ['meta_ciphertext' => $this->env, 'revision' => 1])->assertOk()->assertJson(['revision' => 2]);
        $this->actingAs($this->ana)->putJson("/api/listas/{$uuid}", ['meta_ciphertext' => $this->env, 'revision' => 1])->assertStatus(409)->assertJson(['conflict' => true]);

        $del = DataRecord::pluck('uuid')->all();
        $this->actingAs($this->beto)->postJson("/api/listas/{$uuid}/registros/eliminar", ['uuids' => $del])->assertOk()->assertJson(['deleted' => 2, 'total' => 0]);
        $this->actingAs($this->beto)->deleteJson("/api/listas/{$uuid}")->assertForbidden();
    }

    public function test_revoke_removes_access_immediately(): void
    {
        $uuid = $this->createList();
        $this->share($uuid, 'edit');
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/revocar", ['user_id' => $this->beto->id])->assertOk();
        $this->assertSame(0, DataListAccess::count());
        $this->actingAs($this->beto)->getJson('/api/listas')->assertJsonCount(0, 'lists');
        $this->actingAs($this->beto)->getJson("/api/listas/{$uuid}/registros")->assertNotFound();
    }

    public function test_owner_deletes_list_with_records_and_access(): void
    {
        $uuid = $this->createList();
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/registros", ['records' => $this->records(3)])->assertOk();
        $this->share($uuid, 'view');
        $this->actingAs($this->ana)->deleteJson("/api/listas/{$uuid}")->assertOk();
        $this->assertSame(0, DataList::count() + DataRecord::count() + DataListAccess::count());
    }

    public function test_cannot_share_with_suspended_user(): void
    {
        $uuid = $this->createList();
        $this->beto->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->actingAs($this->ana)->postJson("/api/listas/{$uuid}/compartir", [
            'user_id' => $this->beto->id, 'sealed_key' => $this->sealed, 'permission' => 'view',
        ])->assertStatus(422);
    }

    public function test_transfer_includes_lists(): void
    {
        $uuid = $this->createList($this->beto);
        $this->share2($uuid);
        $betoKey = $this->fx['user']['payload']['auth_key'];

        $this->actingAs($this->beto)->postJson('/perfil/transferir', [
            'current_auth_key' => $betoKey, 'recipient_id' => $this->ana->id, 'items' => [], 'lists' => [],
        ])->assertStatus(422); // nada que transferir

        $this->actingAs($this->beto)->postJson('/perfil/transferir', [
            'current_auth_key' => $betoKey, 'recipient_id' => $this->ana->id, 'items' => [],
            'lists' => ['00000000-0000-4000-8000-000000000000' => $this->sealed],
        ])->assertStatus(409); // la lista enviada no coincide con las suyas

        $this->actingAs($this->beto)->postJson('/perfil/transferir', [
            'current_auth_key' => $betoKey, 'recipient_id' => $this->ana->id, 'items' => [], 'lists' => [$uuid => $this->sealed],
        ])->assertOk()->assertJson(['count' => 0, 'lists' => 1]);

        $list = DataList::first();
        $this->assertSame($this->ana->id, $list->owner_id);
        $this->assertSame($this->sealed, $list->owner_key);
        $this->assertSame(0, DataListAccess::where('user_id', $this->ana->id)->count(), 'el nuevo dueño ya no figura como invitado');
        $this->actingAs($this->ana)->putJson("/api/listas/{$uuid}/llave", ['owner_key' => $this->fx['item']['create']['owner_key']])->assertOk();
        $this->actingAs($this->beto)->getJson('/api/listas')->assertJsonCount(0, 'lists');
    }

    /** Beto comparte su lista con Ana (antes de transferírsela). */
    private function share2(string $uuid): void
    {
        $this->actingAs($this->beto)->postJson("/api/listas/{$uuid}/compartir", [
            'user_id' => $this->ana->id, 'sealed_key' => $this->sealed, 'permission' => 'view',
        ])->assertOk();
    }
}
