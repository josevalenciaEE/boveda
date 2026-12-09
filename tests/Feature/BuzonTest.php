<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DataList;
use App\Models\DataRecord;
use App\Models\SalesInbox;
use App\Models\SalesLead;
use App\Models\User;
use App\Notifications\AvisoBuzon;
use App\Notifications\AvisoProspecto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/** Buzón de prospectos (Ventas 1.4.0): formulario público incrustable, cifrado en el navegador, bandeja del supervisor. */
class BuzonTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;    // supervisora y custodia de la organización

    private User $beto;   // vendedor

    private string $env;

    private string $sealed;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        config(['buzon.sitios' => ['ee' => ['nombre' => 'Sitio EE', 'dominios' => ['https://efectoeducativo.cl', 'https://www.efectoeducativo.cl']]]]);
        $this->ana = $this->activate('Ana Gerencia', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Vendedor', 'beto@empresa.cl', false, 'user');
        $this->env = $this->fx['item']['create']['ciphertext'];
        $this->sealed = $this->fx['item']['sealed_for_user'];
        $mods = fn (User $u) => array_merge(['claves', 'calendario', 'listas', 'ventas'], $u->is_admin ? ['usuarios', 'auditoria'] : []);
        $this->actingAs($this->ana)->put('/admin/modulos', [
            'modulos' => [$this->ana->id => $mods($this->ana), $this->beto->id => $mods($this->beto)],
            'ventas_rol' => [$this->ana->id => 'supervisor', $this->beto->id => 'vendedor'],
        ])->assertRedirect();
        $this->ana = $this->ana->fresh();
        $this->beto = $this->beto->fresh();
        $this->app['auth']->forgetGuards();
        RateLimiter::clear('buzon:127.0.0.1:m');
        RateLimiter::clear('buzon:127.0.0.1:d');
    }

    private function token(): string
    {
        $cfg = $this->get('/formulario/ee')->assertOk()->viewData('config');
        $this->travel(5)->seconds();

        return $cfg['token'];
    }

    private function envio(array $extra = []): array
    {
        $extra['token'] ??= $this->token();

        return $extra + [
            'website' => '', 'uuid' => (string) Str::uuid(), 'ciphertext' => $this->env,
            'llaves' => [(string) $this->ana->id => $this->sealed, 'org' => $this->sealed],
            'pais' => 'CL', 'canal' => 'correo', 'dato' => 'Marta@LosAndes.cl', 'consentimiento' => true,
        ];
    }

    public function test_form_is_public_framed_only_by_configured_domains_and_without_cookies(): void
    {
        $this->get('/formulario/otro')->assertNotFound();

        $res = $this->get('/formulario/ee')->assertOk()->assertSee('política de privacidad');
        $this->assertStringContainsString("frame-ancestors https://efectoeducativo.cl https://www.efectoeducativo.cl", $res->headers->get('Content-Security-Policy'));
        $this->assertNull($res->headers->get('X-Frame-Options'));
        $this->assertEmpty($res->headers->getCookies(), 'sin sesión ni cookies dentro del iframe');
        $cfg = $res->viewData('config');
        $this->assertTrue($cfg['disponible']);
        $this->assertSame([(string) $this->ana->id, 'org'], collect($cfg['llaves'])->pluck('id')->all(), 'solo supervisores y organización');

        // el resto de la bóveda sigue sin poder incrustarse
        $this->assertSame('DENY', $this->get('/login')->headers->get('X-Frame-Options'));
    }

    public function test_submission_is_stored_encrypted_and_supervisors_are_notified(): void
    {
        $this->postJson('/formulario/ee', $this->envio())->assertCreated();
        $e = SalesInbox::first();
        $this->assertSame(['ee', 'CL', 'correo', 'marta@losandes.cl'], [$e->sitio, $e->pais, $e->contacto_canal, $e->contacto_dato]);
        $this->assertNotNull($e->consentimiento_at);
        $this->assertStringNotContainsString('marta', (string) DB::table('sales_inbox')->value('contacto_dato'));
        $this->assertTrue(AuditLog::where('event', 'buzon.recibido')->exists());
        Notification::assertSentTo($this->ana, AvisoBuzon::class, fn ($n) => $n->sitio === 'Sitio EE' && $n->pais === 'Chile');
        Notification::assertNotSentTo($this->beto, AvisoBuzon::class);

        // validaciones: consentimiento, dato del canal, llaves de quien no es supervisor
        $this->postJson('/formulario/ee', $this->envio(['consentimiento' => false]))->assertStatus(422);
        $this->postJson('/formulario/ee', $this->envio(['canal' => 'whatsapp', 'dato' => 'no es número']))->assertStatus(422);
        $this->postJson('/formulario/ee', $this->envio(['llaves' => [(string) $this->beto->id => $this->sealed]]))->assertStatus(409)->assertJsonPath('retry', true);
        $this->postJson('/formulario/ee', $this->envio(['llaves' => ['org' => $this->sealed]]))->assertStatus(409);
        $this->assertSame(1, SalesInbox::count());
    }

    public function test_bots_are_silently_ignored_and_rate_limited(): void
    {
        // campo trampa lleno, o envío más rápido que una persona: responde "ok" pero no guarda
        $this->postJson('/formulario/ee', $this->envio(['website' => 'http://spam.example']))->assertCreated();
        $cfg = $this->get('/formulario/ee')->viewData('config');
        $this->postJson('/formulario/ee', $this->envio(['token' => $cfg['token']]))->assertCreated();   // sin esperar
        $this->postJson('/formulario/ee', $this->envio(['token' => 'falso']))->assertCreated();
        $this->assertSame(0, SalesInbox::count());

        config(['buzon.limite_minuto' => 2]);
        RateLimiter::clear('buzon:127.0.0.1:m');
        $this->postJson('/formulario/ee', $this->envio())->assertCreated();
        $this->postJson('/formulario/ee', $this->envio())->assertCreated();
        $this->postJson('/formulario/ee', $this->envio())->assertStatus(429);
    }

    public function test_supervisor_assigns_or_discards_from_the_inbox(): void
    {
        $this->postJson('/formulario/ee', $this->envio())->assertCreated();
        $this->postJson('/formulario/ee', $this->envio(['canal' => 'whatsapp', 'dato' => '+56 9 1111 2222', 'pais' => null]))->assertCreated();
        [$e1, $e2] = SalesInbox::orderBy('id')->pluck('uuid')->all();

        $base = (string) Str::uuid();
        $this->actingAs($this->beto)->postJson('/api/ventas/base', [
            'uuid' => $base, 'meta_ciphertext' => $this->env, 'owner_key' => $this->fx['item']['create']['owner_key'], 'org_key' => $this->sealed,
            'accesos' => [$this->ana->id => $this->sealed],
        ])->assertCreated();

        // el vendedor no ve la bandeja ni puede asignar
        $this->actingAs($this->beto)->getJson('/api/ventas')->assertJsonPath('bandeja', null);
        $this->actingAs($this->beto)->postJson("/api/ventas/buzon/{$e1}/asignar", ['base' => $base, 'ciphertext' => $this->env])->assertForbidden();

        $st = $this->actingAs($this->ana)->getJson('/api/ventas')->assertOk();
        $st->assertJsonCount(2, 'bandeja.entradas')->assertJsonPath('bandeja.entradas.0.llave', $this->sealed)
            ->assertJsonPath('bandeja.entradas.0.sitio_nombre', 'Sitio EE')->assertJsonMissingPath('bandeja.entradas.0.contacto_dato');

        $this->actingAs($this->ana)->postJson("/api/ventas/buzon/{$e1}/asignar", ['base' => $base, 'ciphertext' => $this->env, 'proximo_seguimiento_at' => now()->addDay()->toIso8601String()])
            ->assertCreated()->assertJsonPath('lead.origen', 'web')->assertJsonPath('lead.vendedor_id', $this->beto->id)->assertJsonPath('lead.contacto_canal', 'correo');
        $lead = SalesLead::where('uuid', $e1)->first();
        $this->assertSame(['CL', 'marta@losandes.cl'], [$lead->pais, $lead->contacto_dato]);
        $this->assertNotNull($lead->consentimiento_at);
        $this->assertSame(1, DataList::where('uuid', $base)->value('record_count'));
        $this->assertTrue(DataRecord::where('uuid', $e1)->exists());
        $this->assertNull(SalesInbox::where('uuid', $e1)->first(), 'la entrada se borra al asignar');
        Notification::assertSentTo($this->beto, AvisoProspecto::class, fn ($n) => $n->tipo === 'creado');
        $this->assertTrue(AuditLog::where('event', 'buzon.asignado')->exists());

        $this->actingAs($this->ana)->deleteJson("/api/ventas/buzon/{$e2}")->assertOk();
        $this->assertSame(0, SalesInbox::count());
        $this->assertTrue(AuditLog::where('event', 'buzon.descartado')->exists());
    }

    public function test_new_supervisor_gets_sealed_unassigned_entries_are_pruned_and_sites_command(): void
    {
        $this->postJson('/formulario/ee', $this->envio())->assertCreated();
        $uuid = SalesInbox::value('uuid');

        // Beto pasa a supervisor: la entrada queda pendiente de sellar para él desde el navegador de Ana
        $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => [$this->beto->id => ['claves', 'listas', 'ventas']], 'ventas_rol' => [$this->beto->id => 'supervisor']]);
        $this->actingAs($this->ana)->getJson('/api/ventas')->assertJsonPath('bandeja.pendientes.0.user_id', $this->beto->id);
        $this->actingAs($this->ana)->postJson('/api/ventas/buzon/sellar', ['llaves' => [$uuid => [$this->beto->id => $this->sealed]]])->assertOk()->assertJsonPath('agregados', 1);
        $this->actingAs($this->beto->fresh())->getJson('/api/ventas')->assertJsonPath('bandeja.entradas.0.llave', $this->sealed);

        $this->artisan('buzon:sitios')->assertSuccessful()->expectsOutputToContain('/formulario/ee');

        $this->travel(config('buzon.conservar_dias') + 1)->days();
        $this->artisan('boveda:podar')->assertSuccessful();
        $this->assertSame(0, SalesInbox::count());
    }
}
