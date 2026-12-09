<?php

namespace Tests\Feature;

use App\Mail\SeguimientoCliente;
use App\Models\AuditLog;
use App\Models\SalesFollowup;
use App\Models\SalesInbox;
use App\Models\SalesLead;
use App\Models\SalesQuote;
use App\Models\SalesSuppression;
use App\Models\User;
use App\Notifications\AvisoProspecto;
use App\Notifications\ResumenVentas;
use App\Support\Seguimientos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/** Ventas 1.7.0: seguimientos automáticos al cliente (plantillas, cola diaria, envío, baja y acuse de recibo). */
class SeguimientosTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private const TOKEN = 'bvd_prueba_seguimientos_0123456789abcdef';

    private User $ana;    // supervisora

    private User $beto;   // vendedor

    private string $env;

    private string $sealed;

    private string $bBase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Mail::fake();
        Cache::flush();
        $this->withoutVite();
        $this->loadFixture();
        config(['boveda.zona_horaria' => 'America/Santiago', 'empresa.nombre' => 'Efecto Educativo', 'mail.from.address' => 'servicios@empresa.cl',
            'ventas.impuestos' => ['CL' => ['nombre' => 'IVA', 'pct' => 19.0]]]);
        $this->ana = $this->activate('Ana Gerencia', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Vendedor', 'beto@empresa.cl', false, 'user');
        $this->env = $this->fx['item']['create']['ciphertext'];
        $this->sealed = $this->fx['item']['sealed_for_user'];
        $mods = fn (User $u) => array_merge(['claves', 'listas', 'ventas'], $u->is_admin ? ['usuarios', 'auditoria'] : []);
        $this->actingAs($this->ana)->put('/admin/modulos', [
            'modulos' => [$this->ana->id => $mods($this->ana), $this->beto->id => $mods($this->beto)],
            'ventas_rol' => [$this->ana->id => 'supervisor', $this->beto->id => 'vendedor'],
        ])->assertRedirect();
        $this->ana = $this->ana->fresh();
        $this->beto = $this->beto->fresh();
        $uuid = (string) Str::uuid();
        $this->actingAs($this->beto)->postJson('/api/ventas/base', [
            'uuid' => $uuid, 'meta_ciphertext' => $this->env, 'owner_key' => $this->fx['item']['create']['owner_key'],
            'org_key' => $this->sealed, 'accesos' => [$this->ana->id => $this->sealed],
        ])->assertCreated();
        $this->bBase = $uuid;
        // martes 10-11-2026, 08:00 en Chile (11:00 UTC)
        Carbon::setTestNow(Carbon::parse('2026-11-10 08:00', 'America/Santiago'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lead(array $extra = []): SalesLead
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($this->beto)->postJson('/api/ventas/prospectos', $extra + [
            'uuid' => $uuid, 'base' => $this->bBase, 'ciphertext' => $this->env, 'pais' => 'CL',
            'contacto' => ['canal' => 'correo', 'dato' => 'Marta@LosAndes.cl', 'consentimiento' => true],
            'saludo' => ['nombre' => 'Marta', 'institucion' => 'Colegio Los Andes'],
        ])->assertCreated();

        return SalesLead::where('uuid', $uuid)->first();
    }

    private function sentQuote(SalesLead $lead): SalesQuote
    {
        $q = $this->actingAs($this->beto)->postJson('/api/ventas/cotizaciones', [
            'uuid' => (string) Str::uuid(), 'prospecto' => $lead->uuid, 'moneda' => 'CLP',
            'items' => [['descripcion' => 'Licencias', 'cantidad' => 10, 'precio' => 1000]], 'ciphertext' => $this->env,
        ])->assertCreated()->json('cotizacion');
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/emitir")->assertOk();
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/enviada")->assertOk();

        return SalesQuote::where('uuid', $q['uuid'])->first();
    }

    private function enable(string $tipo, ?array $text = null): void
    {
        $def = config("ventas.seguimientos.tipos.{$tipo}");
        $this->actingAs($this->ana)->putJson("/api/ventas/plantillas/{$tipo}", [
            'alcance' => 'base', 'asunto' => $text['asunto'] ?? $def['asunto'], 'cuerpo' => $text['cuerpo'] ?? $def['cuerpo'], 'activo' => true,
        ])->assertOk();
    }

    private function irA(string $local): void
    {
        Carbon::setTestNow(Carbon::parse($local, 'America/Santiago'));
    }

    public function test_templates_base_is_for_supervisors_and_each_seller_can_have_their_own(): void
    {
        $this->actingAs($this->beto)->getJson('/api/ventas/plantillas')->assertOk()
            ->assertJsonPath('plantillas.0.tipo', 'acuse')->assertJsonPath('plantillas.0.activo', false)->assertJsonPath('plantillas.1.mia', null);
        $this->actingAs($this->beto)->putJson('/api/ventas/plantillas/cotizacion_1', ['alcance' => 'base', 'asunto' => 'x', 'cuerpo' => 'y'])->assertForbidden();
        $this->actingAs($this->beto)->putJson('/api/ventas/plantillas/acuse', ['alcance' => 'mia', 'asunto' => 'x', 'cuerpo' => 'y'])->assertStatus(422);
        $this->actingAs($this->beto)->putJson('/api/ventas/plantillas/cotizacion_1', ['alcance' => 'mia', 'asunto' => 'Hola {nombr}', 'cuerpo' => 'y'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, '{nombr}'));
        $this->actingAs($this->beto)->putJson('/api/ventas/plantillas/cotizacion_1', ['alcance' => 'mia', 'asunto' => 'Mi asunto {folio}', 'cuerpo' => 'Hola[[ {nombre}]], soy Beto.'])
            ->assertOk()->assertJsonPath('plantillas.1.mia.asunto', 'Mi asunto {folio}');
        // la versión propia la ve solo su autor
        $this->actingAs($this->ana)->getJson('/api/ventas/plantillas')->assertJsonPath('plantillas.1.mia', null);
        $this->enable('cotizacion_1');
        $this->actingAs($this->beto)->getJson('/api/ventas/plantillas')->assertJsonPath('plantillas.1.activo', true);
        $this->assertTrue(AuditLog::where('event', 'ventas.plantilla')->exists());

        // prueba: va al correo de quien la pide, con datos de ejemplo
        $this->actingAs($this->beto)->postJson('/api/ventas/plantillas/cotizacion_1/probar', ['asunto' => 'Cotización {folio}', 'cuerpo' => 'Hola {nombre}'])->assertOk();
        Mail::assertSent(SeguimientoCliente::class, fn ($m) => $m->hasTo('beto@empresa.cl') && str_starts_with($m->asunto, '[Prueba] Cotización COT-') && $m->cuerpo === 'Hola Marta');

        // volver al texto base
        $this->actingAs($this->beto)->deleteJson('/api/ventas/plantillas/cotizacion_1')->assertOk()->assertJsonPath('plantillas.1.mia', null);
    }

    public function test_daily_queue_follows_sent_quotes_and_sends_at_the_set_hour_as_the_seller(): void
    {
        $this->enable('cotizacion_1');
        $this->enable('cotizacion_2');
        $this->actingAs($this->beto)->putJson('/api/ventas/plantillas/cotizacion_1', ['alcance' => 'mia', 'asunto' => 'Cotización {folio}', 'cuerpo' => "Hola[[ {nombre}]]:\n\nLa cotización {folio}[[ para {institucion}]] por {total}.\n\n{vendedor}"])->assertOk();
        $lead = $this->lead();
        $q = $this->sentQuote($lead);

        // a los 2 días no corresponde nada
        $this->irA('2026-11-12 07:30');
        $this->assertSame(0, Seguimientos::planificar());

        // al 3er día (viernes) se arma la cola de las 11:00
        $this->irA('2026-11-13 07:30');
        $this->assertSame(1, Seguimientos::planificar());
        $this->assertSame(0, Seguimientos::planificar());   // una vez al día
        $f = SalesFollowup::first();
        $this->assertSame(['cotizacion_1', 'pendiente', $q->id], [$f->tipo, $f->estado, $f->sales_quote_id]);
        $this->assertSame('2026-11-13 11:00', $f->programado_para->timezone('America/Santiago')->format('Y-m-d H:i'));

        // el vendedor lo ve en la cola y en la vista previa; otro vendedor no
        $this->actingAs($this->beto)->getJson('/api/ventas')->assertJsonPath('seguimientos.0.uuid', $f->uuid)->assertJsonPath('seguimientos_activos', ['cotizacion_1', 'cotizacion_2']);
        $prev = $this->actingAs($this->beto)->getJson("/api/ventas/seguimientos/{$f->uuid}")->assertOk()->json();
        $this->assertSame("Cotización {$q->folio}", $prev['asunto']);
        $this->assertSame("Hola Marta:\n\nLa cotización {$q->folio} para Colegio Los Andes por \$11.900.\n\nBeto Vendedor", $prev['cuerpo']);
        $this->assertSame('m••••@losandes.cl', $prev['para']);
        $this->assertNull($prev['aviso']);

        // antes de la hora no sale
        Seguimientos::procesar();
        Mail::assertNothingSent();
        $this->irA('2026-11-13 11:05');
        $this->assertSame(1, Seguimientos::procesar()['enviados']);
        Mail::assertSent(SeguimientoCliente::class, fn ($m) => $m->hasTo('marta@losandes.cl') && $m->remitente === 'Beto Vendedor | Efecto Educativo'
            && $m->responderA === 'beto@empresa.cl' && str_contains($m->bajaUrl, '/baja/') && $m->asunto === "Cotización {$q->folio}");
        $this->assertSame('enviado', $f->fresh()->estado);
        $this->assertTrue(AuditLog::where('event', 'ventas.seguimiento_enviado')->exists());

        // no se repite para la misma cotización; a los 7 días corresponde el segundo
        $this->irA('2026-11-16 07:30');   // lunes, día 6
        $this->assertSame(0, Seguimientos::planificar());
        $this->irA('2026-11-17 07:30');   // martes, día 7
        $this->assertSame(1, Seguimientos::planificar());
        $this->assertSame('cotizacion_2', SalesFollowup::where('estado', 'pendiente')->value('tipo'));

        // si el cliente acepta antes de la hora, se omite
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q->uuid}/aceptada")->assertOk();
        $this->irA('2026-11-17 11:00');
        $r = Seguimientos::procesar();
        $this->assertSame([0, 1], [$r['enviados'], $r['omitidos']]);
        $this->assertSame('omitido', SalesFollowup::where('tipo', 'cotizacion_2')->value('estado'));
    }

    public function test_weekends_and_inactive_types_do_not_plan_and_one_mail_per_day(): void
    {
        $this->enable('vencimiento');
        $this->enable('cotizacion_1');
        $lead = $this->lead();
        $q = $this->sentQuote($lead);
        $q->forceFill(['valida_hasta' => '2026-11-24', 'enviada_at' => now()->subDays(4)])->save();

        $this->irA('2026-11-14 08:00');   // sábado
        $this->assertSame(0, Seguimientos::planificar());
        // lunes 16: corresponden el seguimiento (día 4+) y el aviso (vence en 8: aún no); sale solo el seguimiento
        $this->irA('2026-11-16 07:30');
        $this->assertSame(1, Seguimientos::planificar());
        $this->assertSame('cotizacion_1', SalesFollowup::value('tipo'));
        SalesFollowup::query()->update(['estado' => 'enviado', 'enviado_at' => now()]);
        // jueves 19 (vence el 24, en 5 días): el aviso, y ya no insiste con el seguimiento de esa cotización
        $this->irA('2026-11-19 07:30');
        $this->assertSame(1, Seguimientos::planificar());
        $this->assertSame('vencimiento', SalesFollowup::latest('id')->value('tipo'));

        // desactivar un tipo cancela lo que quedaba en la cola
        $def = config('ventas.seguimientos.tipos.vencimiento');
        $this->actingAs($this->ana)->putJson('/api/ventas/plantillas/vencimiento', ['alcance' => 'base', 'asunto' => $def['asunto'], 'cuerpo' => $def['cuerpo'], 'activo' => false])->assertOk();
        $this->assertSame('cancelado', SalesFollowup::where('tipo', 'vencimiento')->value('estado'));
    }

    public function test_seller_edits_cancels_or_sends_now_and_pausing_cancels(): void
    {
        $this->enable('cotizacion_1');
        $lead = $this->lead();
        $this->sentQuote($lead);
        $this->irA('2026-11-13 07:30');
        Seguimientos::planificar();
        $f = SalesFollowup::first();

        $this->actingAs($this->beto)->putJson("/api/ventas/seguimientos/{$f->uuid}", ['asunto' => 'Asunto editado', 'cuerpo' => 'Texto editado para Marta'])->assertOk()->assertJsonPath('seguimiento.editado', true);
        $this->assertStringNotContainsString('Marta', json_encode(DB::table('sales_followups')->first()));   // cifrado con APP_KEY
        $this->actingAs($this->beto)->postJson("/api/ventas/seguimientos/{$f->uuid}/enviar")->assertOk()->assertJsonPath('seguimiento.estado', 'enviado');
        Mail::assertSent(SeguimientoCliente::class, fn ($m) => $m->asunto === 'Asunto editado' && $m->cuerpo === 'Texto editado para Marta');
        $this->actingAs($this->beto)->postJson("/api/ventas/seguimientos/{$f->uuid}/cancelar")->assertStatus(422);

        // otro día: pausar desde la ficha cancela lo pendiente y no se vuelve a programar
        $f = $f->fresh();
        $f->forceFill(['estado' => 'pendiente'])->save();
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$lead->uuid}", ['seguimiento_pausado' => true])->assertOk()->assertJsonPath('lead.seguimiento_pausado', true);
        $this->assertSame('cancelado', $f->fresh()->estado);

        // cancelar a mano
        $lead->forceFill(['seguimiento_pausado' => false])->save();
        $g = SalesFollowup::create(['uuid' => (string) Str::uuid(), 'sales_lead_id' => $lead->id, 'tipo' => 'reactivacion', 'programado_para' => now(), 'estado' => 'pendiente']);
        $this->actingAs($this->ana)->postJson("/api/ventas/seguimientos/{$g->uuid}/cancelar")->assertOk()->assertJsonPath('seguimiento.estado', 'cancelado');
    }

    public function test_reactivation_needs_consent_and_inactivity(): void
    {
        $this->enable('reactivacion');
        $lead = $this->lead();
        $this->irA('2026-11-20 07:30');
        $this->assertSame(0, Seguimientos::planificar());   // 10 días: aún no
        $this->irA('2026-12-15 07:30');
        $this->assertSame(1, Seguimientos::planificar());   // 35 días sin movimiento
        $this->assertSame('reactivacion', SalesFollowup::value('tipo'));

        // si hay movimiento antes de la hora, no sale
        $this->irA('2026-12-15 09:00');
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$lead->uuid}", ['etapa' => 'contactado'])->assertOk();
        $this->irA('2026-12-15 11:00');
        $this->assertSame(1, Seguimientos::procesar()['omitidos']);
        Mail::assertNothingSent();

        // sin consentimiento (llegó por WPForms sin casilla) no se reactiva
        $lead->forceFill(['consentimiento_at' => null, 'updated_at' => now()->subDays(60)])->save();
        SalesFollowup::query()->delete();
        $this->irA('2026-12-16 07:30');
        $this->assertSame(0, Seguimientos::planificar());
    }

    public function test_unsubscribe_link_marks_the_lead_and_blocks_future_mail(): void
    {
        $this->enable('cotizacion_1');
        $lead = $this->lead();
        $this->sentQuote($lead);
        $otro = $this->lead();   // otra ficha con el mismo correo
        $this->sentQuote($otro);
        $url = Seguimientos::bajaUrl('marta@losandes.cl', $lead->uuid);

        $this->get(str_replace('/baja/', '/baja/x', $url))->assertForbidden();   // firma inválida
        $this->get($url)->assertOk()->assertSee('Sí, darme de baja');
        $this->assertSame('correo', $lead->fresh()->contacto_canal);   // abrir el enlace no basta
        $this->post($url)->assertOk()->assertSee('te diste de baja');

        $l = $lead->fresh();
        $this->assertSame(['no_contactar', null, null], [$l->contacto_canal, $l->contacto_dato, $l->saludo_nombre]);
        $this->assertTrue(SalesSuppression::bloqueado('MARTA@losandes.cl'));
        $this->assertStringNotContainsString('losandes', json_encode(DB::table('sales_suppressions')->get()));
        Notification::assertSentTo($this->beto, AvisoProspecto::class, fn ($n) => $n->tipo === 'baja');

        // aunque otra ficha tenga el mismo correo, no se le programa nada
        $this->irA('2026-11-13 07:30');
        $this->assertSame(0, Seguimientos::planificar());
        $this->assertSame('correo', $otro->fresh()->contacto_canal);

        // volver a ponerle el correo exige confirmar que aceptó de nuevo; queda en Auditoría
        $contacto = ['canal' => 'correo', 'dato' => 'marta@losandes.cl', 'consentimiento' => true];
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$lead->uuid}", ['contacto' => $contacto])->assertStatus(422)->assertJsonPath('baja', true);
        $this->assertTrue(SalesSuppression::bloqueado('marta@losandes.cl'));
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$lead->uuid}", ['contacto' => $contacto + ['reactivar' => true]])->assertOk();
        $this->assertFalse(SalesSuppression::bloqueado('marta@losandes.cl'));
        $this->assertTrue(AuditLog::where('event', 'ventas.baja_revertida')->exists());
    }

    public function test_inbox_acknowledgement_is_sent_on_arrival_when_active(): void
    {
        config([
            'buzon.sitios' => ['ee' => ['nombre' => 'Sitio EE', 'dominios' => ['https://efectoeducativo.cl']]],
            'buzon.tokens' => ['ee' => hash('sha256', self::TOKEN)],
        ]);
        $body = fn (string $canal) => ['uuid' => (string) Str::uuid(), 'campos' => [
            ['etiqueta' => 'Nombre', 'tipo' => 'name', 'valor' => 'marta soto'],
            ['etiqueta' => 'Correo', 'tipo' => 'email', 'valor' => 'marta@losandes.cl'],
            ['etiqueta' => 'WhatsApp', 'tipo' => 'phone', 'valor' => '+56 9 1234 5678'],
            ['etiqueta' => '¿Cómo prefieres que te contactemos?', 'tipo' => 'radio', 'valor' => $canal],
        ]];

        // inactivo: no sale
        $this->withToken(self::TOKEN)->postJson('/api/buzon/ee', $body('Correo'))->assertCreated();
        Mail::assertNothingQueued();

        $this->enable('acuse');
        $this->withToken(self::TOKEN)->postJson('/api/buzon/ee', $body('Correo'))->assertCreated();
        Mail::assertQueued(SeguimientoCliente::class, fn ($m) => $m->hasTo('marta@losandes.cl') && str_starts_with($m->cuerpo, 'Hola Marta:')
            && $m->remitente === 'Efecto Educativo' && $m->responderA === 'ana@empresa.cl');
        $this->assertNotNull(SalesInbox::latest('id')->first()->acuse_at);
        $this->assertTrue(AuditLog::where('event', 'ventas.acuse')->exists());

        // eligió WhatsApp: se respeta el canal y no se envía correo
        $this->withToken(self::TOKEN)->postJson('/api/buzon/ee', $body('WhatsApp'))->assertCreated();
        Mail::assertQueued(SeguimientoCliente::class, 1);
    }

    public function test_greetings_backfill_and_daily_digest_mentions_the_queue(): void
    {
        $this->enable('cotizacion_1');
        $lead = $this->lead(['saludo' => null]);
        $lead->forceFill(['saludo_nombre' => null, 'saludo_institucion' => null])->save();
        $this->actingAs($this->beto)->getJson('/api/ventas')->assertJsonPath('leads.0.saludo', false);
        $this->actingAs($this->beto)->postJson('/api/ventas/saludos', ['saludos' => [['uuid' => $lead->uuid, 'nombre' => ' Marta ', 'institucion' => 'Colegio  Los Andes']]])
            ->assertOk()->assertJsonPath('actualizados', 1);
        $this->assertSame(['Marta', 'Colegio Los Andes'], [$lead->fresh()->saludo_nombre, $lead->fresh()->saludo_institucion]);
        $this->assertStringNotContainsString('Marta', json_encode(DB::table('sales_leads')->first()));

        $this->sentQuote($lead);
        $this->irA('2026-11-13 07:30');
        $this->artisan('ventas:resumen')->assertSuccessful();
        $this->assertSame(1, SalesFollowup::count());
        Notification::assertSentTo($this->beto, ResumenVentas::class, fn ($n) => $n->correos === ['cantidad' => 1, 'hora' => '11:00']);
    }
}
