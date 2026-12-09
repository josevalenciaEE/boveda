<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\SalesLead;
use App\Models\SalesProduct;
use App\Models\SalesQuote;
use App\Models\User;
use App\Notifications\CotizacionPorAprobar;
use App\Notifications\CotizacionRevisada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/** Ventas 1.5.0: catálogo, cotizaciones (totales en el servidor, aprobación sobre el umbral, estados) y reportes. */
class CotizacionesTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;    // supervisora

    private User $beto;   // vendedor

    private User $carla;  // vendedora

    private string $env;

    private string $sealed;

    private string $bBase;

    private string $cBase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Cache::flush();
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Gerencia', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Vendedor', 'beto@empresa.cl', false, 'user');
        $this->carla = $this->activate('Carla Vendedora', 'carla@empresa.cl', false, 'user');
        $this->env = $this->fx['item']['create']['ciphertext'];
        $this->sealed = $this->fx['item']['sealed_for_user'];
        $mods = fn (User $u) => array_merge(['claves', 'calendario', 'listas', 'ventas'], $u->is_admin ? ['usuarios', 'auditoria'] : []);
        $this->actingAs($this->ana)->put('/admin/modulos', [
            'modulos' => [$this->ana->id => $mods($this->ana), $this->beto->id => $mods($this->beto), $this->carla->id => $mods($this->carla)],
            'ventas_rol' => [$this->ana->id => 'supervisor', $this->beto->id => 'vendedor', $this->carla->id => 'vendedor'],
        ])->assertRedirect();
        foreach (['ana', 'beto', 'carla'] as $who) {
            $this->{$who} = $this->{$who}->fresh();
        }
        $this->bBase = $this->base($this->beto);
        $this->cBase = $this->base($this->carla);
        config(['ventas.impuestos' => ['CL' => ['nombre' => 'IVA', 'pct' => 19.0], 'PE' => ['nombre' => 'IGV', 'pct' => 18.0]]]);
    }

    private function base(User $u): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($u)->postJson('/api/ventas/base', [
            'uuid' => $uuid, 'meta_ciphertext' => $this->env, 'owner_key' => $this->fx['item']['create']['owner_key'],
            'org_key' => $this->sealed, 'accesos' => [$this->ana->id => $this->sealed],
        ])->assertCreated();

        return $uuid;
    }

    private function lead(User $as, string $base, array $extra = []): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($as)->postJson('/api/ventas/prospectos', $extra + ['uuid' => $uuid, 'base' => $base, 'ciphertext' => $this->env, 'pais' => 'CL'])->assertCreated();

        return $uuid;
    }

    private function product(): SalesProduct
    {
        $this->actingAs($this->ana)->postJson('/api/ventas/catalogo', ['productos' => [
            ['codigo' => 'LIC-01', 'nombre' => 'Licencia anual', 'unidad' => 'licencia', 'precios' => ['CLP' => 15000, 'USD' => 16]],
        ]])->assertOk();

        return SalesProduct::where('codigo', 'LIC-01')->first();
    }

    private function quote(User $as, string $lead, array $items, array $extra = []): array
    {
        return $this->actingAs($as)->postJson('/api/ventas/cotizaciones', $extra + [
            'uuid' => (string) Str::uuid(), 'prospecto' => $lead, 'moneda' => 'CLP', 'items' => $items, 'ciphertext' => $this->env,
        ])->assertCreated()->json('cotizacion');
    }

    public function test_catalog_is_edited_by_supervisors_and_upserted_by_code(): void
    {
        $this->actingAs($this->beto)->postJson('/api/ventas/catalogo', ['productos' => [['codigo' => 'X', 'nombre' => 'X', 'precios' => []]]])->assertForbidden();
        $p = $this->product();
        $this->assertSame(['CLP' => 15000, 'USD' => 16], array_map('intval', $p->precios));

        // pegar de nuevo con el mismo código actualiza; precios de monedas no configuradas se ignoran
        $this->actingAs($this->ana)->postJson('/api/ventas/catalogo', ['productos' => [
            ['codigo' => 'LIC-01', 'nombre' => 'Licencia anual 2027', 'precios' => ['CLP' => 16000, 'EUR' => 10]],
            ['codigo' => 'OLD', 'nombre' => 'Descontinuado', 'precios' => ['CLP' => 1], 'activo' => false],
        ]])->assertOk()->assertJsonCount(2, 'productos');
        $this->assertEquals(['CLP' => 16000], $p->fresh()->precios);   // 16000 o 16000.0 según cómo guarde el JSON la base
        $this->actingAs($this->beto)->getJson('/api/ventas/catalogo')->assertJsonCount(1, 'productos');   // el vendedor no ve los ocultos
        $this->actingAs($this->ana)->getJson('/api/ventas/catalogo')->assertJsonCount(2, 'productos');
        $this->actingAs($this->ana)->deleteJson('/api/ventas/catalogo/'.SalesProduct::where('codigo', 'OLD')->value('id'))->assertOk();
        $this->assertTrue(AuditLog::where('event', 'catalogo.editado')->exists());
    }

    public function test_datasheet_url_in_catalog_is_copied_to_quote_lines_and_fixed_on_emit(): void
    {
        $url = 'https://ee-fichas.s3.amazonaws.com/licencia.pdf';
        $prod = fn (array $extra = []) => ['productos' => [['codigo' => 'LIC-01', 'nombre' => 'Licencia anual', 'precios' => ['CLP' => 15000]] + $extra]];
        $this->actingAs($this->ana)->postJson('/api/ventas/catalogo', $prod(['ficha_url' => 'http://inseguro.cl/a.pdf']))->assertStatus(422);
        $this->actingAs($this->ana)->postJson('/api/ventas/catalogo', $prod(['ficha_url' => $url]))->assertOk()->assertJsonPath('productos.0.ficha_url', $url);
        // pegar de nuevo sin la columna conserva la ficha
        $this->actingAs($this->ana)->postJson('/api/ventas/catalogo', $prod())->assertOk()->assertJsonPath('productos.0.ficha_url', $url);
        $p = SalesProduct::where('codigo', 'LIC-01')->first();
        $this->actingAs($this->beto)->getJson('/api/ventas/catalogo')->assertJsonPath('productos.0.ficha_url', $url);

        // la ficha sale del catálogo, no del navegador; una línea libre no tiene
        $lead = $this->lead($this->beto, $this->bBase);
        $q = $this->quote($this->beto, $lead, [
            ['producto_id' => $p->id, 'descripcion' => 'Licencia anual', 'cantidad' => 2, 'precio' => 15000, 'ficha_url' => 'https://otro.cl/x.pdf'],
            ['descripcion' => 'Capacitación', 'cantidad' => 1, 'precio' => 100000, 'ficha_url' => 'https://otro.cl/y.pdf'],
        ]);
        $this->assertSame([$url, null], array_column($q['items'], 'ficha_url'));

        // al emitir queda fija: cambiar la ficha del catálogo no altera la cotización
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/emitir")->assertOk();
        $this->actingAs($this->ana)->postJson('/api/ventas/catalogo', $prod(['ficha_url' => 'https://ee-fichas.s3.amazonaws.com/licencia-v2.pdf']))->assertOk();
        $this->assertSame($url, SalesQuote::where('uuid', $q['uuid'])->first()->items[0]['ficha_url']);
        // quitarla del catálogo
        $this->actingAs($this->ana)->postJson('/api/ventas/catalogo', $prod(['ficha_url' => null]))->assertOk()->assertJsonPath('productos.0.ficha_url', null);
    }

    public function test_server_computes_totals_tax_and_discount_against_list_price(): void
    {
        $p = $this->product();
        $lead = $this->lead($this->beto, $this->bBase);
        // el navegador manda un precio rebajado y totales falsos: el servidor recalcula y usa el precio de lista del catálogo
        $q = $this->quote($this->beto, $lead, [
            ['producto_id' => $p->id, 'codigo' => 'falso', 'descripcion' => 'Licencia anual', 'cantidad' => 100, 'precio' => 13500, 'total' => 1],
            ['descripcion' => 'Capacitación', 'cantidad' => 2, 'precio' => 450000, 'descuento' => 10],
        ], ['descuento_general' => 5, 'total' => 1]);
        $this->assertSame('COT-'.now('America/Santiago')->format('Y').'-0001', $q['folio']);
        $this->assertSame('LIC-01', $q['items'][0]['codigo']);
        $this->assertEquals(15000, $q['items'][0]['precio_lista']);
        $this->assertEquals([1350000, 810000], array_column($q['items'], 'total'));
        $this->assertEquals(2052000, $q['neto']);                // (1.350.000 + 810.000) × 0,95
        $this->assertEquals(389880, $q['impuesto']);             // IVA 19 % (Chile)
        $this->assertEquals(2441880, $q['total']);
        $this->assertEquals(round((1 - 2052000 / 2400000) * 100, 2), $q['descuento_pct']);   // 14,5 % sobre lista
        $this->assertTrue($q['requiere_aprobacion']);
        $this->assertSame('IVA', $q['impuesto_nombre']);
        $this->assertSame(now('America/Santiago')->addDays(30)->toDateString(), $q['valida_hasta']);

        // exento y otra moneda; folio correlativo
        $q2 = $this->quote($this->beto, $lead, [['descripcion' => 'Servicio', 'cantidad' => 1, 'precio' => 100.5]], ['moneda' => 'USD', 'exento' => true]);
        $this->assertSame([null, 100.5, 'COT-'.now('America/Santiago')->format('Y').'-0002'], [$q2['impuesto_nombre'], $q2['total'], $q2['folio']]);

        // nadie más que el vendedor y los supervisores
        $this->actingAs($this->carla)->postJson('/api/ventas/cotizaciones', ['uuid' => (string) Str::uuid(), 'prospecto' => $lead, 'moneda' => 'CLP', 'items' => []])->assertNotFound();
        $this->actingAs($this->carla)->getJson('/api/ventas/cotizaciones')->assertJsonCount(0, 'cotizaciones');
        $this->actingAs($this->ana)->getJson('/api/ventas/cotizaciones')->assertJsonCount(2, 'cotizaciones');
    }

    public function test_discount_over_threshold_needs_supervisor_approval(): void
    {
        $lead = $this->lead($this->beto, $this->bBase);
        $q = $this->quote($this->beto, $lead, [['descripcion' => 'Licencias', 'cantidad' => 10, 'precio' => 1000, 'descuento' => 15]]);

        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/emitir")->assertOk()->assertJsonPath('cotizacion.estado', 'por_aprobar');
        Notification::assertSentTo($this->ana, CotizacionPorAprobar::class, fn ($n) => $n->folio === $q['folio'] && $n->descuento == 15.0);
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/aprobar")->assertForbidden();
        $this->actingAs($this->beto)->putJson("/api/ventas/cotizaciones/{$q['uuid']}", ['moneda' => 'CLP', 'items' => [], 'revision' => 1])->assertStatus(422);

        // devolver con comentario → borrador; corregir; volver a emitir; aprobar → lista
        $this->actingAs($this->ana)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/devolver", ['comentario' => 'Máximo 10 % para este cliente'])->assertOk()->assertJsonPath('cotizacion.estado', 'borrador');
        Notification::assertSentTo($this->beto, CotizacionRevisada::class, fn ($n) => ! $n->aprobada && $n->comentario === 'Máximo 10 % para este cliente');
        $rev = SalesQuote::where('uuid', $q['uuid'])->value('revision');
        $this->actingAs($this->beto)->putJson("/api/ventas/cotizaciones/{$q['uuid']}", ['moneda' => 'CLP', 'items' => [['descripcion' => 'Licencias', 'cantidad' => 10, 'precio' => 1000, 'descuento' => 12]], 'revision' => $rev - 1])
            ->assertStatus(409);
        $this->actingAs($this->beto)->putJson("/api/ventas/cotizaciones/{$q['uuid']}", ['moneda' => 'CLP', 'items' => [['descripcion' => 'Licencias', 'cantidad' => 10, 'precio' => 1000, 'descuento' => 12]], 'revision' => $rev])->assertOk();
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/emitir")->assertJsonPath('cotizacion.estado', 'por_aprobar');
        $this->actingAs($this->ana)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/aprobar")->assertOk()->assertJsonPath('cotizacion.estado', 'lista')->assertJsonPath('cotizacion.aprobador', 'Ana Gerencia');
        Notification::assertSentTo($this->beto, CotizacionRevisada::class, fn ($n) => $n->aprobada);

        // dentro del umbral sale directo; un supervisor que emite sobre el umbral la deja aprobada a su nombre
        $ok = $this->quote($this->beto, $lead, [['descripcion' => 'X', 'cantidad' => 1, 'precio' => 1000, 'descuento' => 10]]);
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$ok['uuid']}/emitir")->assertJsonPath('cotizacion.estado', 'lista');
        $sup = $this->quote($this->ana, $lead, [['descripcion' => 'X', 'cantidad' => 1, 'precio' => 1000, 'descuento' => 30]]);
        $this->actingAs($this->ana)->postJson("/api/ventas/cotizaciones/{$sup['uuid']}/emitir")->assertJsonPath('cotizacion.estado', 'lista')->assertJsonPath('cotizacion.aprobador', 'Ana Gerencia');
        $this->assertTrue(AuditLog::where('event', 'cotizacion.aprobada')->exists());
    }

    public function test_sent_accepted_rejected_expired_and_lead_follows(): void
    {
        $lead = $this->lead($this->beto, $this->bBase);
        $q = $this->quote($this->beto, $lead, [['descripcion' => 'Licencias', 'cantidad' => 10, 'precio' => 1000]]);
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/enviada")->assertStatus(422);   // aún borrador
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/emitir")->assertOk();
        $this->actingAs($this->beto)->deleteJson("/api/ventas/cotizaciones/{$q['uuid']}")->assertStatus(422);         // emitida no se borra

        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/enviada")->assertOk()
            ->assertJsonPath('cotizacion.estado', 'enviada')->assertJsonPath('lead.etapa', 'cotizado');
        $l = SalesLead::where('uuid', $lead)->first();
        $this->assertNotNull($l->primer_contacto_at);
        $this->assertEquals(11900, $l->monto_estimado);

        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/aceptada")->assertOk()->assertJsonPath('lead.etapa', 'ganado');
        $this->assertNotNull($l->fresh()->cerrado_at);
        $this->assertSame('aceptada', SalesQuote::where('uuid', $q['uuid'])->value('estado'));

        $r = $this->quote($this->beto, $lead, [['descripcion' => 'Otra', 'cantidad' => 1, 'precio' => 1]]);
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$r['uuid']}/emitir");
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$r['uuid']}/rechazada", ['comentario' => 'Precio'])->assertJsonPath('cotizacion.estado', 'rechazada');

        // vencimiento: lista o enviada con la validez pasada
        $v = $this->quote($this->beto, $lead, [['descripcion' => 'Vence', 'cantidad' => 1, 'precio' => 1]], ['valida_hasta' => now()->addDay()->toDateString()]);
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$v['uuid']}/emitir");
        $this->travel(3)->days();
        $this->artisan('ventas:resumen')->assertSuccessful();
        $this->assertSame('vencida', SalesQuote::where('uuid', $v['uuid'])->value('estado'));
        $this->assertTrue(AuditLog::where('event', 'cotizacion.vencida')->exists());

        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/descargada")->assertOk();
        $this->assertTrue(AuditLog::where('event', 'cotizacion.descargada')->exists());
    }

    public function test_reassign_requires_quotes_reencrypted_and_suppression_removes_them(): void
    {
        $lead = $this->lead($this->beto, $this->bBase);
        $q = $this->quote($this->beto, $lead, [['descripcion' => 'Licencias', 'cantidad' => 1, 'precio' => 1000]]);
        $body = ['destino' => $this->cBase, 'via' => 'supervisor', 'prospectos' => [['uuid' => $lead, 'ciphertext' => $this->env]]];

        $this->actingAs($this->ana)->postJson('/api/ventas/reasignar', $body)->assertStatus(422);
        $nuevo = $this->fx['item']['edited_ciphertext'];
        $this->actingAs($this->ana)->postJson('/api/ventas/reasignar', $body + ['cotizaciones' => [['uuid' => $q['uuid'], 'ciphertext' => $nuevo]]])->assertOk();
        $this->assertSame($nuevo, SalesQuote::where('uuid', $q['uuid'])->value('ciphertext'));
        $this->actingAs($this->carla)->getJson('/api/ventas/cotizaciones')->assertJsonCount(1, 'cotizaciones')->assertJsonPath('cotizaciones.0.base', $this->cBase);

        // la vía de la organización entrega también las cotizaciones de la base
        $this->actingAs($this->ana)->getJson("/api/ventas/organizacion/{$this->cBase}/registros")->assertJsonPath('cotizaciones.0.uuid', $q['uuid']);

        // supresión desde Bases de datos: el prospecto y sus cotizaciones desaparecen
        $this->actingAs($this->carla)->postJson("/api/listas/{$this->cBase}/registros/eliminar", ['uuids' => [$lead]])->assertOk();
        $this->assertSame(0, SalesQuote::count());
    }

    public function test_reports_by_role(): void
    {
        $b1 = $this->lead($this->beto, $this->bBase, ['origen' => 'web', 'monto_estimado' => 1000, 'moneda' => 'CLP']);
        $this->lead($this->beto, $this->bBase, ['pais' => 'PE']);
        $this->lead($this->carla, $this->cBase);
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$b1}", ['etapa' => 'contactado'])->assertOk();
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$b1}", ['etapa' => 'ganado'])->assertOk();
        $q = $this->quote($this->beto, $b1, [['codigo' => 'LIC', 'descripcion' => 'Licencias', 'cantidad' => 3, 'precio' => 1000]]);
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/emitir");
        $this->actingAs($this->beto)->postJson("/api/ventas/cotizaciones/{$q['uuid']}/aceptada");

        $beto = $this->actingAs($this->beto)->getJson('/api/ventas/reportes')->assertOk();
        $beto->assertJsonPath('resumen.nuevos', 2)->assertJsonPath('resumen.ganados', 1)->assertJsonPath('resumen.tasa_cierre', 100)
            ->assertJsonCount(1, 'por_vendedor')->assertJsonPath('cotizaciones.aceptadas', 1);
        $this->assertEquals(3, $beto->json('cotizaciones.productos.0.cantidad'));
        $this->assertEquals(3570, $beto->json('resumen.monto_ganado.CLP'));   // monto de la cotización aceptada, con IVA
        $this->assertNotNull($beto->json('resumen.respuesta_horas'));

        $ana = $this->actingAs($this->ana)->getJson('/api/ventas/reportes')->assertOk();
        $ana->assertJsonPath('resumen.nuevos', 3)->assertJsonCount(2, 'por_vendedor');
        $this->assertEqualsCanonicalizing(['CL', 'PE'], collect($ana->json('por_pais'))->pluck('clave')->all());
        $this->actingAs($this->ana)->getJson('/api/ventas/reportes?vendedor='.$this->carla->id)->assertJsonPath('resumen.nuevos', 1);
        $this->actingAs($this->ana)->getJson('/api/ventas/reportes?desde=2020-01-01&hasta=2020-01-31')->assertJsonPath('resumen.nuevos', 0);
    }
}
