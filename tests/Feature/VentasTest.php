<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DataList;
use App\Models\DataListAccess;
use App\Models\DataRecord;
use App\Models\SalesLead;
use App\Models\User;
use App\Notifications\ProspectosReasignados;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/**
 * Módulo Ventas (1.3.0). El servidor nunca descifra: aquí se verifica quién puede hacer qué, que la base Leads
 * quede sellada para supervisores y organización, y que solo se guarde lo mínimo legible (D4, D8).
 */
class VentasTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;    // administradora, custodia de la llave de la organización, supervisora

    private User $beto;   // vendedor

    private User $carla;  // vendedora

    private string $env;

    private string $sealed;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Gerencia', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Vendedor', 'beto@empresa.cl', false, 'user');
        $this->carla = $this->activate('Carla Vendedora', 'carla@empresa.cl', false, 'user');
        $this->env = $this->fx['item']['create']['ciphertext'];
        $this->sealed = $this->fx['item']['sealed_for_user'];
        $this->roles(['ana' => 'supervisor', 'beto' => 'vendedor', 'carla' => 'vendedor']);
    }

    /** Asigna Ventas (y los módulos de siempre) con el rol indicado; null = sin Ventas. */
    private function roles(array $roles): void
    {
        $mods = [];
        $rol = [];
        foreach ($roles as $who => $r) {
            $u = $this->{$who};
            $mods[$u->id] = array_merge(['claves', 'calendario', 'listas'], $u->is_admin ? ['usuarios', 'auditoria'] : [], $r ? ['ventas'] : []);
            $rol[$u->id] = $r ?? 'vendedor';
        }
        $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => $mods, 'ventas_rol' => $rol])->assertRedirect();
        foreach (array_keys($roles) as $who) {
            $this->{$who} = $this->{$who}->fresh();
        }
    }

    private function base(User $u, array $accesos): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($u)->postJson('/api/ventas/base', [
            'uuid' => $uuid, 'meta_ciphertext' => $this->env, 'owner_key' => $this->fx['item']['create']['owner_key'],
            'org_key' => $this->sealed, 'accesos' => $accesos,
        ])->assertCreated();

        return $uuid;
    }

    private function lead(User $as, string $base, array $extra = []): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($as)->postJson('/api/ventas/prospectos', $extra + ['uuid' => $uuid, 'base' => $base, 'ciphertext' => $this->env])->assertCreated();

        return $uuid;
    }

    public function test_roles_module_access_and_base_sealed_for_supervisors_and_organization(): void
    {
        $this->actingAs($this->ana)->get('/admin/modulos')->assertOk()->assertSee('Rol en Ventas')->assertSee('Supervisor');
        $this->assertSame(['supervisor', 'vendedor'], [$this->ana->salesRole(), $this->beto->salesRole()]);
        $this->assertTrue(AuditLog::where('event', 'usuario.rol_ventas')->exists());

        $this->actingAs($this->beto)->get('/ventas')->assertOk()->assertSee('Ventas');
        $st = $this->actingAs($this->beto)->getJson('/api/ventas')->assertOk();
        $st->assertJsonPath('rol', 'vendedor')->assertJsonPath('mi_base', null);
        $this->assertSame([$this->ana->id], collect($st->json('supervisores'))->pluck('id')->all());

        // debe sellarse exactamente para los supervisores actuales
        $this->actingAs($this->beto)->postJson('/api/ventas/base', [
            'uuid' => (string) Str::uuid(), 'meta_ciphertext' => $this->env, 'owner_key' => $this->fx['item']['create']['owner_key'], 'org_key' => $this->sealed, 'accesos' => [],
        ])->assertStatus(409)->assertJsonPath('retry', true);
        $uuid = $this->base($this->beto, [$this->ana->id => $this->sealed]);
        $list = DataList::where('uuid', $uuid)->first();
        $this->assertSame(['leads', true], [$list->kind, $list->org_key !== null]);
        $this->assertSame('edit', DataListAccess::where('data_list_id', $list->id)->where('user_id', $this->ana->id)->value('permission'));
        $this->actingAs($this->beto)->postJson('/api/ventas/base', ['uuid' => (string) Str::uuid()])->assertStatus(409);
        $this->actingAs($this->beto)->getJson('/api/ventas')->assertJsonPath('mi_base', $uuid);

        // sin el módulo no hay acceso
        $this->roles(['carla' => null]);
        $this->actingAs($this->carla)->getJson('/api/ventas')->assertForbidden();
        $this->actingAs($this->carla)->get('/ventas')->assertForbidden();
    }

    public function test_leads_store_only_minimal_metadata_and_contact_needs_consent(): void
    {
        $base = $this->base($this->beto, [$this->ana->id => $this->sealed]);

        $this->actingAs($this->beto)->postJson('/api/ventas/prospectos', ['uuid' => (string) Str::uuid(), 'base' => $base])->assertStatus(422);
        $this->actingAs($this->beto)->postJson('/api/ventas/prospectos', [
            'uuid' => (string) Str::uuid(), 'base' => $base, 'ciphertext' => $this->env, 'contacto' => ['canal' => 'correo', 'dato' => 'marta@losandes.cl'],
        ])->assertStatus(422);
        $this->actingAs($this->beto)->postJson('/api/ventas/prospectos', [
            'uuid' => (string) Str::uuid(), 'base' => $base, 'ciphertext' => $this->env, 'monto_estimado' => 1000,
        ])->assertStatus(422)->assertJsonValidationErrors('moneda');

        $uuid = $this->lead($this->beto, $base, [
            'temperatura' => 'caliente', 'monto_estimado' => 2500000, 'moneda' => 'CLP', 'pais' => 'cl', 'puntaje' => 80,
            'contacto' => ['canal' => 'correo', 'dato' => 'Marta@LosAndes.cl', 'consentimiento' => true],
        ]);
        $lead = SalesLead::where('uuid', $uuid)->first();
        $this->assertSame(['nuevo', 'manual', 'CL', 'marta@losandes.cl', '1.0'], [$lead->etapa, $lead->origen, $lead->pais, $lead->contacto_dato, $lead->consentimiento_version]);
        $this->assertNotNull($lead->consentimiento_at);
        $this->assertStringNotContainsString('marta', (string) DB::table('sales_leads')->where('uuid', $uuid)->value('contacto_dato'), 'dato de contacto cifrado con APP_KEY');
        $this->assertSame(1, DataList::where('uuid', $base)->value('record_count'));

        // el dato completo no vuelve al navegador; solo el canal
        $st = $this->actingAs($this->beto)->getJson('/api/ventas')->assertOk();
        $st->assertJsonPath('leads.0.contacto_canal', 'correo')->assertJsonMissingPath('leads.0.contacto_dato')->assertJsonPath('leads.0.vendedor_id', $this->beto->id);
        $this->assertStringNotContainsString('marta', mb_strtolower($st->getContent()));

        // pasar a Perdido exige un motivo válido y fija la fecha de cierre; reabrir la limpia
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$uuid}", ['etapa' => 'perdido', 'motivo_perdida' => 'precio'])->assertOk()
            ->assertJsonPath('lead.motivo_perdida', 'precio');
        $this->assertNotNull($lead->fresh()->cerrado_at);
        $this->assertTrue(AuditLog::where('event', 'ventas.etapa')->where('meta->etapa_a', 'perdido')->exists());
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$uuid}", ['etapa' => 'contactado'])->assertOk()->assertJsonPath('lead.motivo_perdida', null);
        $this->assertNull($lead->fresh()->cerrado_at);

        // "no contactar" borra el dato legible
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$uuid}", ['contacto' => ['canal' => 'no_contactar']])->assertOk();
        $this->assertSame(['no_contactar', null, null], [$lead->fresh()->contacto_canal, $lead->fresh()->contacto_dato, $lead->fresh()->consentimiento_at]);

        // conflicto de versión
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$uuid}", ['etapa' => 'cotizado', 'updated_at' => now()->subHour()->toIso8601String()])
            ->assertStatus(409)->assertJsonPath('conflict', true);
    }

    public function test_vendor_sees_own_supervisor_sees_all_and_imported_records_are_adopted(): void
    {
        $bBase = $this->base($this->beto, [$this->ana->id => $this->sealed]);
        $cBase = $this->base($this->carla, [$this->ana->id => $this->sealed]);
        $b = $this->lead($this->beto, $bBase);
        $this->lead($this->carla, $cBase);

        $this->actingAs($this->beto)->getJson('/api/ventas')->assertJsonCount(1, 'bases')->assertJsonCount(1, 'leads');
        $this->actingAs($this->carla)->putJson("/api/ventas/prospectos/{$b}", ['etapa' => 'cotizado'])->assertNotFound();
        $this->actingAs($this->carla)->getJson("/api/ventas/base/{$bBase}/registros")->assertNotFound();

        $this->actingAs($this->ana)->getJson('/api/ventas')->assertJsonPath('rol', 'supervisor')->assertJsonCount(2, 'bases')->assertJsonCount(2, 'leads');
        $this->actingAs($this->ana)->getJson("/api/ventas/base/{$bBase}/registros")->assertOk()->assertJsonCount(1, 'records');
        // la supervisora crea un prospecto directamente para Carla
        $paraCarla = $this->lead($this->ana, $cBase);
        $this->assertTrue(AuditLog::where('event', 'ventas.prospecto_creado')->where('meta->para', $this->carla->id)->exists());
        $this->actingAs($this->carla)->getJson('/api/ventas')->assertJsonCount(2, 'leads');

        // registro importado desde Bases de datos (sin datos de Ventas): se "adopta" sin volver a enviar la ficha
        $imp = (string) Str::uuid();
        $this->actingAs($this->beto)->postJson("/api/listas/{$bBase}/registros", ['records' => [['uuid' => $imp, 'ciphertext' => $this->env]]])->assertOk();
        $this->actingAs($this->beto)->postJson('/api/ventas/prospectos', ['uuid' => $imp, 'base' => $bBase, 'etapa' => 'contactado'])->assertCreated()
            ->assertJsonPath('lead.origen', 'importacion');
        $this->assertSame(2, DataList::where('uuid', $bBase)->value('record_count'));

        // supresión desde Bases de datos (derechos del titular): también sale del embudo
        $this->actingAs($this->beto)->postJson("/api/listas/{$bBase}/registros/eliminar", ['uuids' => [$imp]])->assertOk();
        $this->assertNull(SalesLead::where('uuid', $imp)->first());

        $this->actingAs($this->carla)->deleteJson("/api/ventas/prospectos/{$paraCarla}")->assertOk();
        $this->assertSame(0, DataRecord::where('uuid', $paraCarla)->count());
    }

    public function test_supervisor_reassigns_and_vendors_are_notified(): void
    {
        $bBase = $this->base($this->beto, [$this->ana->id => $this->sealed]);
        $cBase = $this->base($this->carla, [$this->ana->id => $this->sealed]);
        $l1 = $this->lead($this->beto, $bBase, ['tarea_uuid' => (string) Str::uuid()]);
        $l2 = $this->lead($this->beto, $bBase);
        $body = fn (array $uuids, string $via = 'supervisor') => ['destino' => $cBase, 'via' => $via, 'prospectos' => array_map(fn ($u) => ['uuid' => $u, 'ciphertext' => $this->env], $uuids)];

        $this->actingAs($this->beto)->postJson('/api/ventas/reasignar', $body([$l1]))->assertForbidden();
        $this->actingAs($this->beto)->postJson('/api/ventas/reasignar', $body([$l1], 'organizacion'))->assertForbidden();

        $this->actingAs($this->ana)->postJson('/api/ventas/reasignar', $body([$l1, $l2]))->assertOk()->assertJsonPath('reasignados', 2);
        $this->assertSame([0, 2], [DataList::where('uuid', $bBase)->value('record_count'), DataList::where('uuid', $cBase)->value('record_count')]);
        $this->assertSame($cBase, SalesLead::where('uuid', $l1)->first()->list->uuid);
        $this->assertNull(SalesLead::where('uuid', $l1)->value('tarea_uuid'), 'la tarea era del Calendario de Beto');
        $this->assertSame(DataList::where('uuid', $cBase)->value('id'), DataRecord::where('uuid', $l1)->value('data_list_id'));
        $log = AuditLog::where('event', 'ventas.reasignados')->first();
        $this->assertSame([2, 'supervisor', [$this->beto->id]], [$log->meta['cantidad'], $log->meta['via'], $log->meta['desde']]);

        Notification::assertSentTo($this->carla, ProspectosReasignados::class, fn ($n) => $n->rol === 'recibe' && $n->cantidad === 2 && ! $n->porOrganizacion);
        Notification::assertSentTo($this->beto, ProspectosReasignados::class, function ($n) {
            $mail = $n->toMail($this->beto);

            return $n->rol === 'entrega' && str_contains($mail->subject, '2 prospectos');
        });
    }

    public function test_organization_key_path_for_admin_custodian(): void
    {
        // Ana deja de ser supervisora: pierde el acceso a las bases, pero conserva la vía de la organización (D3)
        $bBase = $this->base($this->beto, [$this->ana->id => $this->sealed]);
        $cBase = $this->base($this->carla, [$this->ana->id => $this->sealed]);
        $l = $this->lead($this->beto, $bBase);
        $this->roles(['ana' => 'vendedor']);
        $this->assertSame(0, DataListAccess::where('user_id', $this->ana->id)->count(), 'quien deja de ser supervisor pierde las llaves');
        $this->actingAs($this->ana)->postJson('/api/ventas/reasignar', ['destino' => $cBase, 'via' => 'supervisor', 'prospectos' => [['uuid' => $l, 'ciphertext' => $this->env]]])->assertForbidden();

        $this->actingAs($this->beto)->getJson('/api/ventas/organizacion')->assertForbidden();
        $org = $this->actingAs($this->ana)->getJson('/api/ventas/organizacion')->assertOk();
        $this->assertNotEmpty($org->json('protected_private_key'));
        $this->assertCount(2, $org->json('bases'));
        $this->actingAs($this->ana)->getJson("/api/ventas/organizacion/{$bBase}/registros")->assertOk()->assertJsonCount(1, 'records');
        $this->assertSame('alta', \App\Support\AuditEvents::level('ventas.organizacion_abierta'));
        $this->assertTrue(AuditLog::where('event', 'ventas.organizacion_abierta')->where('actor_id', $this->ana->id)->exists());

        $this->actingAs($this->ana)->postJson('/api/ventas/reasignar', ['destino' => $cBase, 'via' => 'organizacion', 'prospectos' => [['uuid' => $l, 'ciphertext' => $this->env]]])
            ->assertOk()->assertJsonPath('reasignados', 1);
        Notification::assertSentTo($this->carla, ProspectosReasignados::class, fn ($n) => $n->porOrganizacion);
        Notification::assertSentTo($this->beto, ProspectosReasignados::class, fn ($n) => $n->rol === 'entrega');

        // al volver a ser supervisora, la base queda pendiente de sellar (lo hace el navegador de Beto o Carla)
        $this->roles(['ana' => 'supervisor']);
        $this->actingAs($this->beto)->getJson('/api/ventas')->assertJsonPath('pendientes.0.user_id', $this->ana->id);
        $this->actingAs($this->beto)->postJson("/api/ventas/base/{$bBase}/sellar", ['accesos' => [$this->carla->id => $this->sealed]])->assertStatus(422);
        $this->actingAs($this->beto)->postJson("/api/ventas/base/{$bBase}/sellar", ['accesos' => [$this->ana->id => $this->sealed]])->assertOk()->assertJsonPath('agregados', 1);
        $this->actingAs($this->beto)->getJson('/api/ventas')->assertJsonCount(0, 'pendientes');
    }

    public function test_guards_keep_leads_from_being_lost_or_shared_outside_sales(): void
    {
        $bBase = $this->base($this->beto, [$this->ana->id => $this->sealed]);
        $this->lead($this->beto, $bBase);

        // no se borra la base con prospectos, ni se comparte fuera de los supervisores, ni se quita a un supervisor
        $this->actingAs($this->beto)->deleteJson("/api/listas/{$bBase}")->assertStatus(422);
        $this->actingAs($this->beto)->postJson("/api/listas/{$bBase}/compartir", ['user_id' => $this->carla->id, 'sealed_key' => $this->sealed, 'permission' => 'view'])->assertStatus(422);
        $this->actingAs($this->beto)->postJson("/api/listas/{$bBase}/revocar", ['user_id' => $this->ana->id])->assertStatus(422);
        $this->actingAs($this->beto)->getJson('/api/listas')->assertJsonPath('lists.0.kind', 'leads');

        // no se elimina una cuenta con prospectos sin reasignarlos antes
        $this->actingAs($this->ana)->delete("/admin/usuarios/{$this->beto->id}")->assertSessionHasErrors('general');
        $this->assertNotNull($this->beto->fresh());
        $this->assertStringContainsString('reasignarlos', \App\Support\AccountGuards::deletionBlocker($this->beto));

        // diagnóstico por consola (sin datos personales)
        $this->artisan('ventas:configurar', ['--estado' => true])->assertSuccessful();
    }
}
