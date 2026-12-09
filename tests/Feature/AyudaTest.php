<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\HelpArticle;
use App\Models\HelpQuestion;
use App\Models\User;
use App\Support\AyudaBanco;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/** 1.9.0: asistente de ayuda por perfil y administración del banco (ChatBot). */
class AyudaTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;   // administradora

    private User $beto;  // usuario

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Gerencia', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Vendedor', 'beto@empresa.cl', false, 'user');
    }

    private function claves(User $u): array
    {
        $ids = collect($this->actingAs($u->fresh())->getJson('/api/ayuda')->assertOk()->json('articulos'))->pluck('id');

        return HelpArticle::whereIn('id', $ids)->pluck('clave')->all();
    }

    private function modulos(array $byUser, array $roles = []): void
    {
        $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => $byUser, 'ventas_rol' => $roles])->assertRedirect();
        $this->app['auth']->forgetGuards();
    }

    public function test_initial_bank_is_loaded_by_the_migration_and_reload_does_not_duplicate(): void
    {
        $n = HelpArticle::count();
        $this->assertGreaterThanOrEqual(90, $n);
        $this->assertSame(['nuevas' => 0, 'actualizadas' => 0], AyudaBanco::cargar());
        $this->assertSame($n, HelpArticle::count());
    }

    public function test_each_profile_sees_only_its_questions_and_role_changes_apply_at_once(): void
    {
        $beto = $this->claves($this->beto);
        $this->assertContains('claves-crear', $beto);
        $this->assertContains('listas-crear', $beto);
        $this->assertNotContains('adm-invitar', $beto);        // administrador
        $this->assertNotContains('mp-buscar', $beto);          // módulo no asignado
        $this->assertNotContains('ventas-crear', $beto);

        // vendedor: ve Ventas, pero no lo de supervisor
        $base = ['claves', 'calendario', 'listas', 'ventas'];
        $this->modulos([$this->beto->id => $base, $this->ana->id => [...$base, 'usuarios', 'auditoria']], [$this->beto->id => 'vendedor', $this->ana->id => 'supervisor']);
        $beto = $this->claves($this->beto);
        $this->assertContains('ventas-crear', $beto);
        $this->assertContains('cat-fichas-vendedor', $beto);
        $this->assertNotContains('cat-fichas', $beto);
        $this->assertNotContains('buzon-bandeja', $beto);

        // supervisor
        $this->modulos([$this->beto->id => $base], [$this->beto->id => 'supervisor']);
        $this->assertContains('cat-fichas', $this->claves($this->beto));

        // al hacerlo administrador ve las de administrador de inmediato
        // (el modelo se relee: con la copia antigua, "modules" no cambiaba y no se guardaba)
        $this->beto = $this->beto->fresh();
        $this->beto->forceFill(['is_admin' => true, 'modules' => [...$base, 'usuarios', 'auditoria']])->save();
        $beto = $this->claves($this->beto);
        $this->assertContains('adm-invitar', $beto);
        $this->assertContains('bot-crear', $beto);
        $this->actingAs($this->beto->fresh())->getJson('/api/ayuda')->assertJsonPath('admin', true);
    }

    public function test_unanswered_questions_are_masked_grouped_and_anonymous(): void
    {
        $send = fn (string $t) => $this->actingAs($this->beto)->postJson('/api/ayuda/consulta', ['texto' => $t, 'pagina' => '/boveda?x=1#y'])->assertOk()->assertJsonPath('registrada', true);
        $send('¿Cómo facturo a marta@losandes.cl con RUT 12.345.678-9?');
        $send('como facturo a  MARTA@losandes.cl con rut 12.345.678-9');
        $q = HelpQuestion::sole();
        $this->assertSame('¿Cómo facturo a [correo] con RUT [rut]?', $q->texto);
        $this->assertSame([2, '/boveda', 'Todos'], [$q->veces, $q->pagina, $q->perfiles]);
        $this->assertStringNotContainsString('Beto', json_encode(DB::table('help_questions')->first()));
        $this->actingAs($this->beto)->postJson('/api/ayuda/consulta', ['texto' => 'ab'])->assertStatus(422);

        // a los 90 días se borran
        $q->forceFill(['updated_at' => now()->subDays(91)])->saveQuietly();
        $this->artisan('boveda:podar')->assertSuccessful();
        $this->assertSame(0, HelpQuestion::count());
    }

    public function test_views_and_votes_only_on_visible_questions(): void
    {
        $mine = HelpArticle::where('clave', 'claves-crear')->first();
        $admin = HelpArticle::where('clave', 'adm-invitar')->first();
        $this->actingAs($this->beto)->postJson('/api/ayuda/consulta', ['articulo' => $mine->id])->assertOk();
        $this->actingAs($this->beto)->postJson("/api/ayuda/{$mine->id}/voto", ['util' => false])->assertOk();
        $this->assertSame([1, 0, 1], [$mine->fresh()->consultas, $mine->fresh()->util, $mine->fresh()->no_util]);
        $this->actingAs($this->beto)->postJson('/api/ayuda/consulta', ['articulo' => $admin->id])->assertNotFound();
        $this->actingAs($this->beto)->postJson("/api/ayuda/{$admin->id}/voto", ['util' => true])->assertNotFound();
    }

    public function test_admin_manages_the_bank_and_new_questions_reach_the_chosen_profiles(): void
    {
        $this->actingAs($this->beto)->getJson('/api/admin/ayuda')->assertForbidden();
        $this->actingAs($this->beto)->get('/admin/chatbot')->assertForbidden();
        $this->actingAs($this->ana)->get('/admin/chatbot')->assertOk()->assertSee('Sin respuesta');

        $pend = HelpQuestion::create(['huella' => str_repeat('a', 64), 'texto' => 'cómo pido vacaciones', 'veces' => 3]);
        $body = ['categoria' => 'Recursos humanos', 'titulo' => '¿Cómo pido vacaciones?', 'variantes' => "solicitar vacaciones\ndías libres",
            'respuesta' => "1. Escribe a **RR. HH.**\n2. Revisa [Calendario](/calendario).", 'perfiles' => ['todos'], 'modulo' => null, 'pendiente' => $pend->id];
        $this->actingAs($this->ana)->postJson('/api/admin/ayuda', ['perfiles' => ['jefe']] + $body)->assertStatus(422);
        $id = $this->actingAs($this->ana)->postJson('/api/admin/ayuda', $body)->assertCreated()->assertJsonPath('articulo.variantes', ['solicitar vacaciones', 'días libres'])->json('articulo.id');
        $this->assertNotNull($pend->fresh()->resuelta_at);
        $this->assertSame($id, $pend->fresh()->help_article_id);
        $this->assertTrue(AuditLog::where('event', 'ayuda.pregunta_creada')->exists());
        $this->assertContains($id, collect($this->actingAs($this->beto)->getJson('/api/ayuda')->json('articulos'))->pluck('id')->all());

        // solo administradores: Beto deja de verla al instante; oculta, no la ve nadie
        $this->actingAs($this->ana)->putJson("/api/admin/ayuda/{$id}", ['perfiles' => ['admin']] + $body)->assertOk();
        $this->assertNotContains($id, collect($this->actingAs($this->beto)->getJson('/api/ayuda')->json('articulos'))->pluck('id')->all());
        $this->actingAs($this->ana)->putJson("/api/admin/ayuda/{$id}", ['activo' => false] + $body)->assertOk()->assertJsonPath('articulo.activo', false);
        $this->assertNotContains($id, collect($this->actingAs($this->ana)->getJson('/api/ayuda')->json('articulos'))->pluck('id')->all());

        // editar una del banco la protege de las actualizaciones del banco
        $base = HelpArticle::where('clave', 'claves-crear')->first();
        $this->actingAs($this->ana)->putJson("/api/admin/ayuda/{$base->id}", ['categoria' => 'Mis claves', 'titulo' => 'Texto propio', 'respuesta' => 'Propia', 'perfiles' => ['todos'], 'modulo' => 'claves'])->assertOk();
        AyudaBanco::cargar(true);
        $this->assertSame('Texto propio', $base->fresh()->titulo);

        $this->actingAs($this->ana)->deleteJson("/api/admin/ayuda/{$id}")->assertOk();
        $this->assertNull(HelpArticle::find($id));
    }

    public function test_export_and_import_move_the_bank_between_installations(): void
    {
        $json = $this->actingAs($this->ana)->get('/api/admin/ayuda/exportar')->assertOk()->streamedContent();
        $data = json_decode($json, true);
        $this->assertSame(HelpArticle::count(), count($data['articulos']));
        $this->assertArrayNotHasKey('consultas', $data['articulos'][0]);

        $row = $data['articulos'][0];
        $row['titulo'] = 'Título importado';
        $nuevo = ['categoria' => 'Otra', 'titulo' => 'Pregunta nueva importada', 'respuesta' => 'Sí.', 'perfiles' => ['vendedor'], 'variantes' => ['x']];
        $this->actingAs($this->ana)->postJson('/api/admin/ayuda/importar', ['articulos' => [$row, $nuevo]])->assertOk()
            ->assertJsonPath('nuevas', 1)->assertJsonPath('actualizadas', 1);
        $this->assertSame('Título importado', HelpArticle::where('clave', $row['clave'])->value('titulo'));
        $this->assertTrue(AuditLog::where('event', 'ayuda.importada')->exists());
    }

    public function test_help_button_for_everyone_and_chatbot_link_for_admins(): void
    {
        $this->actingAs($this->beto)->get('/perfil')->assertOk()->assertSee('data-ayuda-open', false)->assertDontSee(route('admin.chatbot'));
        $this->actingAs($this->ana)->get('/perfil')->assertOk()->assertSee(route('admin.chatbot'));
    }
}
