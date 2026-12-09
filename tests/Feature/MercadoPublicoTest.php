<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MercadoPublico\Alerta;
use App\Models\MercadoPublico\CoberturaDiaria;
use App\Models\MercadoPublico\CuotaUso;
use App\Models\MercadoPublico\Licitacion;
use App\Models\MercadoPublico\LicitacionItem;
use App\Models\MercadoPublico\NotificacionEnviada;
use App\Models\MercadoPublico\SolicitudHistorica;
use App\Models\User;
use App\Notifications\AlertaLicitaciones;
use App\Notifications\HistoricoLicitacionesListo;
use App\Notifications\RecordatorioCierreLicitacion;
use App\Services\MercadoPublico\MercadoPublicoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

class MercadoPublicoTest extends TestCase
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
        config(['mercado_publico.ticket' => 'TICKET-PRUEBA', 'mercado_publico.pausa_ms' => 0, 'mercado_publico.reintento_429_ms' => 0, 'empresa.rut' => '76.111.222-3']);
        $this->ana = $this->activate('Ana Admin', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Usuario', 'beto@empresa.cl', false, 'user');
        // 12:00 UTC = 09:00 en Chile (horario de verano, UTC-3)
        Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function habilitar(User $u, array $extra = []): User
    {
        $base = $u->is_admin ? ['claves', 'usuarios', 'auditoria'] : ['claves'];
        $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => [$u->id => array_merge($base, ['mercado_publico'], $extra)]])->assertRedirect();

        return $u->fresh();
    }

    /** Licitación local de prueba (fechas en UTC, como las guarda la sincronización). */
    private function licitacion(array $a = [], array $items = []): Licitacion
    {
        $lic = Licitacion::create($a + [
            'codigo_externo' => 'L-'.uniqid(), 'nombre' => 'Compra de notebooks', 'codigo_estado' => 5, 'estado' => 'Publicada',
            'organismo_nombre' => 'Municipalidad de Ñuñoa', 'tipo_comprador' => 'Municipalidad', 'region' => 'Metropolitana de Santiago',
            'comuna' => 'Ñuñoa', 'fecha_publicacion' => '2026-11-01 13:00:00', 'fecha_cierre' => '2026-11-10 18:00:00', 'fecha_sincronizada' => '2026-11-01',
        ]);
        foreach ($items ?: [['nombre_producto' => 'Notebook 14 pulgadas', 'categoria' => 'Computadores', 'monto_unitario' => 500000, 'cantidad_adjudicada' => 10, 'proveedor_nombre' => 'Tecno SpA', 'proveedor_rut_normalizado' => '761112223']] as $it) {
            LicitacionItem::create($it + ['licitacion_id' => $lic->id]);
        }

        return $lic;
    }

    public function test_module_is_off_by_default_and_admin_enables_it_per_user(): void
    {
        $this->assertFalse($this->beto->hasModule('mercado_publico'));
        $this->assertFalse($this->ana->hasModule('mercado_publico'));
        $this->actingAs($this->beto)->get('/mercado-publico')->assertForbidden();
        $this->actingAs($this->ana)->get('/admin/modulos')->assertOk()->assertSee('Mercado Público');

        $beto = $this->habilitar($this->beto);
        $this->assertTrue($beto->hasModule('mercado_publico'));
        $this->actingAs($beto)->get('/mercado-publico')->assertOk()->assertSee('Pregunta en lenguaje natural')
            ->assertSee('href="'.route('mercado.buscar').'"', false)
            ->assertDontSee('Sincronización');
        // la administración del módulo es solo para administradores con el módulo
        $this->actingAs($beto)->get('/admin/mercado-publico')->assertForbidden();
        $this->actingAs($this->ana)->get('/admin/mercado-publico')->assertForbidden();
        $this->actingAs($this->habilitar($this->ana))->get('/admin/mercado-publico')->assertOk()->assertSee('Cuota de la API hoy');
    }

    public function test_sync_two_stages_trims_region_reads_adjudicacion_cantidad_and_retries_429_once(): void
    {
        $intentosA = 0;
        Http::fake(function (HttpRequest $r) use (&$intentosA) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $this->assertSame('TICKET-PRUEBA', $q['ticket']);
            if (isset($q['fecha'])) {
                $this->assertSame('04112026', $q['fecha']); // día de Chile
                // el resumen no trae región ni ítems
                return Http::response(['Listado' => [
                    ['CodigoExterno' => 'A-1', 'Nombre' => 'Resumen A', 'CodigoEstado' => 5, 'FechaCierre' => '2026-11-20T15:00:00'],
                    ['CodigoExterno' => 'B-2', 'Nombre' => 'Solo resumen B', 'CodigoEstado' => 5, 'FechaCierre' => '2026-11-21T15:00:00'],
                ]]);
            }
            if ($q['codigo'] === 'A-1') {
                return ++$intentosA === 1 ? Http::response('', 429) : Http::response(['Listado' => [[
                    'CodigoExterno' => 'A-1', 'Nombre' => 'Adquisición de notebooks', 'Descripcion' => 'Equipos', 'CodigoEstado' => 5,
                    'Estado' => 'Publicada', 'Tipo' => 'LE',
                    'Comprador' => ['CodigoOrganismo' => '99', 'NombreOrganismo' => 'ILUSTRE MUNICIPALIDAD DE MAIPU', 'RegionUnidad' => 'Región Metropolitana de Santiago ', 'ComunaUnidad' => 'Maipú '],
                    'Fechas' => ['FechaPublicacion' => '2026-11-04T10:00:00', 'FechaCierre' => '2026-11-20T15:00:00'],
                    'Items' => ['Listado' => [[
                        'Correlativo' => 1, 'NombreProducto' => 'Notebook', 'Categoria' => 'Computadores', 'Cantidad' => 20,
                        'Adjudicacion' => ['RutProveedor' => '76.111.222-3', 'NombreProveedor' => 'Tecno SpA', 'Cantidad' => 15, 'MontoUnitario' => 450000],
                    ]]],
                ]]]);
            }

            return Http::response('', 500); // B-2: se guarda con los datos del resumen
        });

        $this->artisan('mercado:sincronizar')->assertSuccessful();

        $a = Licitacion::where('codigo_externo', 'A-1')->firstOrFail();
        $this->assertSame('Región Metropolitana de Santiago', $a->region);
        $this->assertSame('Maipú', $a->comuna);
        $this->assertSame('Municipalidad', $a->tipo_comprador);
        $this->assertSame('2026-11-20 18:00:00', $a->getRawOriginal('fecha_cierre')); // 15:00 en Chile = 18:00 UTC
        $this->assertSame('20/11/2026 15:00', $a->fechaLocal('fecha_cierre', 'd/m/Y H:i'));
        $item = $a->items()->firstOrFail();
        $this->assertEquals(15, $item->cantidad_adjudicada);
        $this->assertSame('761112223', $item->proveedor_rut_normalizado);
        $this->assertSame('Solo resumen B', Licitacion::where('codigo_externo', 'B-2')->value('nombre'));

        $this->assertSame(2, $intentosA);
        $this->assertSame(4, app(MercadoPublicoService::class)->cuotaUsadaHoy()); // listado + 2 de A + 1 de B
        $this->assertTrue(CoberturaDiaria::where('fecha', '2026-11-04')->where('cantidad_licitaciones', 2)->exists());
    }

    public function test_without_ticket_sync_fails_clearly(): void
    {
        config(['mercado_publico.ticket' => null]);
        Http::fake();
        $this->artisan('mercado:sincronizar')->expectsOutputToContain('CHILECOMPRA_TICKET')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_simple_and_advanced_search_with_exports(): void
    {
        $beto = $this->habilitar($this->beto);
        $abierta = $this->licitacion();
        $this->licitacion(['nombre' => 'Notebooks ya cerrados', 'fecha_cierre' => '2026-11-03 18:00:00']);
        $this->licitacion(['nombre' => 'Arroz grado 1', 'organismo_nombre' => 'Hospital Regional', 'tipo_comprador' => 'Salud', 'region' => 'Biobío', 'codigo_estado' => 8],
            [['nombre_producto' => 'Arroz', 'categoria' => 'Alimentos', 'monto_unitario' => 1200, 'cantidad_adjudicada' => 1000, 'proveedor_nombre' => 'Granos Ltda']]);

        $this->actingAs($beto)->get('/mercado-publico?q=notebook')->assertOk()
            ->assertSee('Compra de notebooks')->assertDontSee('Notebooks ya cerrados')
            ->assertSee('$500.000')->assertSee('Guardar esta búsqueda como alerta');
        $this->actingAs($beto)->get('/mercado-publico/compras?q=notebook')->assertOk()->assertSee('Tecno SpA');
        $this->actingAs($beto)->get('/mercado-publico/licitacion/'.$abierta->id)->assertOk()->assertSee('Notebook 14 pulgadas')->assertSee('10/11/2026 15:00');

        $r = $this->actingAs($beto)->get('/mercado-publico/avanzada?producto=arroz&tab=competitivas')->assertOk()
            ->assertSee('Granos Ltda')->assertSee('data-tab-inicial="competitivas"', false)->assertSee('$1.200.000');
        $this->actingAs($beto)->get('/mercado-publico/avanzada?tipo_comprador=Salud')->assertOk()->assertSee('Hospital Regional')->assertDontSee('Municipalidad de Ñuñoa');
        $this->actingAs($beto)->get('/mercado-publico/avanzada?proveedor_rut=76.111.222-3')->assertOk()->assertSee('Tecno SpA');
        // fechas mal escritas no llegan a la consulta
        $this->actingAs($beto)->get('/mercado-publico/avanzada?fecha_cierre_desde=ayer')->assertRedirect();

        Excel::fake();
        $this->actingAs($beto)->get('/mercado-publico/exportar?q=notebook')->assertOk();
        Excel::assertDownloaded('licitaciones-notebook-20261104.xlsx');
        $this->actingAs($beto)->get('/mercado-publico/exportar-avanzada?producto=arroz')->assertOk();
        $pdf = $this->actingAs($beto)->get('/mercado-publico/exportar-avanzada-pdf?producto=arroz')->assertOk();
        $this->assertStringContainsString('application/pdf', $pdf->headers->get('content-type'));
        $this->assertSame(3, AuditLog::where('event', 'mercado.exportado')->count());
    }

    public function test_company_sales_history_by_rut_and_opportunities(): void
    {
        $beto = $this->habilitar($this->beto);
        $this->licitacion(['nombre' => 'Notebooks adjudicados', 'codigo_estado' => 8]);
        $this->licitacion(['nombre' => 'Nueva compra de computadores'], [['nombre_producto' => 'PC', 'categoria' => 'Computadores']]);

        $this->actingAs($beto)->get('/mercado-publico')->assertOk()
            ->assertSee('al Estado')->assertSee('76.111.222-3')->assertSee('Nueva compra de computadores');
    }

    public function test_alerts_are_private_and_emailed_once_only_to_users_with_the_module(): void
    {
        $beto = $this->habilitar($this->beto);
        $ana = $this->habilitar($this->ana);
        $this->licitacion();

        $this->actingAs($beto)->post('/mercado-publico/alertas', ['nombre' => 'Notebooks RM', 'palabras_clave' => 'notebook', 'frecuencia' => 'diaria'])->assertRedirect();
        $alerta = Alerta::firstOrFail();
        $this->actingAs($ana)->post("/mercado-publico/alertas/{$alerta->id}/estado")->assertForbidden();
        $this->actingAs($ana)->get("/mercado-publico/alertas/{$alerta->id}/editar")->assertForbidden();
        $this->actingAs($ana)->get('/mercado-publico/alertas')->assertOk()->assertDontSee('Notebooks RM');
        $this->actingAs($beto)->get('/mercado-publico/alertas')->assertOk()->assertSee('Notebooks RM');

        $this->artisan('mercado:alertas')->assertSuccessful();
        Notification::assertSentTo($beto, AlertaLicitaciones::class, fn ($n) => $n->resultados->count() === 1);
        $this->assertSame(1, NotificacionEnviada::count());

        // al día siguiente no se repite la misma licitación
        Carbon::setTestNow(now()->addDay());
        $this->artisan('mercado:alertas')->assertSuccessful();
        Notification::assertSentToTimes($beto, AlertaLicitaciones::class, 1);

        // sin el módulo no recibe correos (sus alertas se conservan)
        $this->licitacion(['nombre' => 'Otra compra de notebooks']);
        Carbon::setTestNow(now()->addDay());
        $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => [$beto->id => ['claves']]]);
        $this->artisan('mercado:alertas')->assertSuccessful();
        Notification::assertSentToTimes($beto, AlertaLicitaciones::class, 1);
        $this->assertSame(1, Alerta::count());
    }

    public function test_daily_alert_runs_every_calendar_day(): void
    {
        $alerta = new Alerta(['frecuencia' => 'diaria', 'activo' => true]);
        $alerta->ultima_ejecucion = Carbon::parse('2026-11-03 11:30:05', 'UTC'); // ayer 08:30:05 en Chile
        Carbon::setTestNow(Carbon::parse('2026-11-04 11:30:02', 'UTC'));         // hoy 08:30:02: 0,9999 días después
        $this->assertTrue($alerta->debeEjecutarse());
        $alerta->frecuencia = 'semanal';
        $this->assertFalse($alerta->debeEjecutarse());
    }

    public function test_closing_reminder_once(): void
    {
        $beto = $this->habilitar($this->beto);
        $lic = $this->licitacion(['fecha_cierre' => now()->addDay()]);
        $alerta = Alerta::create(['user_id' => $beto->id, 'nombre' => 'Notebooks', 'palabras_clave' => 'notebook', 'frecuencia' => 'diaria']);
        NotificacionEnviada::create(['busqueda_id' => $alerta->id, 'licitacion_id' => $lic->id, 'enviado_at' => now()]);

        $this->artisan('mercado:recordatorios')->assertSuccessful();
        $this->artisan('mercado:recordatorios')->assertSuccessful();
        Notification::assertSentToTimes($beto, RecordatorioCierreLicitacion::class, 1);
    }

    public function test_natural_language_routes_to_analysis_and_historic_requests_complete_in_background(): void
    {
        $beto = $this->habilitar($this->beto);

        $this->actingAs($beto)->post('/mercado-publico/buscar-natural', ['texto' => '¿Quién compra notebooks?', 'modo' => 'actuales'])
            ->assertRedirect(route('mercado.avanzada', ['producto' => 'notebook', 'tab' => 'compradores']));

        CoberturaDiaria::create(['fecha' => '2026-10-01', 'cantidad_licitaciones' => 0, 'sincronizado_at' => now()]);
        $r = $this->actingAs($beto)->post('/mercado-publico/buscar-natural', [
            'texto' => 'Dónde se vende más arroz', 'modo' => 'historicas', 'rango_preset' => 'custom',
            'fecha_desde_natural' => '2026-10-01', 'fecha_hasta_natural' => '2026-10-03',
        ]);
        $solicitud = SolicitudHistorica::firstOrFail();
        $r->assertRedirect(route('mercado.avanzada', ['producto' => 'arroz', 'tab' => 'territoriales', 'fecha_publicacion_desde' => '2026-10-01', 'fecha_publicacion_hasta' => '2026-10-03', 'solicitud_pendiente' => $solicitud->id]));
        $this->assertSame([3, 1], [$solicitud->dias_totales, $solicitud->dias_completados]);

        // otra persona no ve el avance de una solicitud ajena
        $ana = $this->habilitar($this->ana);
        $this->actingAs($ana)->get('/mercado-publico/avanzada?producto=arroz&solicitud_pendiente='.$solicitud->id)->assertOk()->assertDontSee('Completando información histórica');
        $this->actingAs($beto)->get('/mercado-publico/avanzada?producto=arroz&solicitud_pendiente='.$solicitud->id)->assertOk()->assertSee('Completando información histórica');

        Http::fake(['*' => Http::response(['Listado' => []])]);
        $this->artisan('mercado:historicos')->assertSuccessful();
        $this->assertSame('completado', $solicitud->fresh()->estado);
        $this->assertSame(3, CoberturaDiaria::count());
        Notification::assertSentTo($beto, HistoricoLicitacionesListo::class);
    }

    public function test_historic_processor_respects_safety_margin(): void
    {
        SolicitudHistorica::create(['user_id' => $this->beto->id, 'fecha_desde' => '2026-10-01', 'fecha_hasta' => '2026-10-02', 'filtros' => ['producto' => 'x'], 'dias_totales' => 2]);
        CuotaUso::create(['fecha' => '2026-11-04', 'consultas_usadas' => 10000 - 1500 - 10]);
        Http::fake();
        $this->artisan('mercado:historicos')->expectsOutputToContain('Sin cuota sobrante')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_admin_sync_request_runs_on_next_scheduled_pass(): void
    {
        $ana = $this->habilitar($this->ana);
        $this->actingAs($ana)->post('/admin/mercado-publico/sincronizar')->assertRedirect();
        $this->assertNotNull(Cache::get(\App\Http\Controllers\Admin\MercadoPublicoController::MARCA));
        $this->assertSame(1, AuditLog::where('event', 'mercado.sincronizacion_solicitada')->count());

        Http::fake(['*' => Http::response(['Listado' => []])]);
        $this->artisan('mercado:historicos')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertNull(Cache::get(\App\Http\Controllers\Admin\MercadoPublicoController::MARCA));
        $this->assertTrue(CoberturaDiaria::where('fecha', '2026-11-04')->exists());
    }

    public function test_import_from_another_installation_converts_dates_and_skips_existing(): void
    {
        // tablas temporales con el formato de DidaxiaHub (como quedan tras cargar el respaldo renombrado)
        \Illuminate\Support\Facades\Schema::create('imp_chilecompra_licitaciones', function ($t) {
            $t->id();
            foreach (['codigo_externo', 'nombre', 'descripcion', 'estado', 'tipo', 'organismo_codigo', 'organismo_nombre', 'tipo_comprador', 'region', 'comuna', 'moneda'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('codigo_estado')->nullable();
            $t->decimal('monto_estimado', 18, 2)->nullable();
            foreach (['fecha_publicacion', 'fecha_cierre', 'fecha_adjudicacion'] as $c) {
                $t->timestamp($c)->nullable();
            }
            $t->date('fecha_sincronizada');
            $t->timestamps();
        });
        \Illuminate\Support\Facades\Schema::create('imp_chilecompra_licitacion_items', function ($t) {
            $t->id();
            $t->unsignedBigInteger('licitacion_id');
            foreach (['codigo_producto', 'codigo_categoria', 'categoria', 'nombre_producto', 'descripcion', 'unidad_medida', 'proveedor_rut', 'proveedor_rut_normalizado', 'proveedor_nombre'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('correlativo')->nullable();
            foreach (['cantidad', 'cantidad_adjudicada', 'monto_unitario'] as $c) {
                $t->decimal($c, 18, 2)->nullable();
            }
            $t->timestamps();
        });
        \Illuminate\Support\Facades\Schema::create('imp_chilecompra_cobertura_diaria', function ($t) {
            $t->id();
            $t->date('fecha');
            $t->integer('cantidad_licitaciones')->default(0);
            $t->timestamp('sincronizado_at')->nullable();
            $t->timestamps();
        });

        $yaEsta = $this->licitacion(['codigo_externo' => 'DUP-1', 'nombre' => 'Sincronizada por la bóveda']);
        \Illuminate\Support\Facades\DB::table('imp_chilecompra_licitaciones')->insert([
            ['id' => 500, 'codigo_externo' => 'DUP-1', 'nombre' => 'Versión de DidaxiaHub', 'organismo_nombre' => 'X', 'fecha_cierre' => null, 'fecha_sincronizada' => '2026-10-01'],
            ['id' => 501, 'codigo_externo' => 'IMP-1', 'nombre' => 'Arroz importado', 'organismo_nombre' => 'ILUSTRE MUNICIPALIDAD DE TALCA', 'fecha_cierre' => '2026-11-20 15:00:00', 'fecha_sincronizada' => '2026-10-02'],
        ]);
        \Illuminate\Support\Facades\DB::table('imp_chilecompra_licitacion_items')->insert([
            ['licitacion_id' => 500, 'nombre_producto' => 'No debe copiarse', 'proveedor_rut' => null],
            ['licitacion_id' => 501, 'nombre_producto' => 'Arroz grado 1', 'proveedor_rut' => '76.111.222-3'],
        ]);
        \Illuminate\Support\Facades\DB::table('imp_chilecompra_cobertura_diaria')->insert([
            ['fecha' => '2026-10-02', 'cantidad_licitaciones' => 1, 'sincronizado_at' => '2026-10-03 03:00:00'],
            ['fecha' => '2026-11-04', 'cantidad_licitaciones' => 9, 'sincronizado_at' => '2026-11-04 03:00:00'], // hoy: no se marca
        ]);

        $this->artisan('mercado:importar', ['--borrar-temporales' => true])->assertSuccessful();

        $this->assertSame('Sincronizada por la bóveda', $yaEsta->fresh()->nombre);
        $this->assertSame(1, $yaEsta->items()->count());
        $nueva = Licitacion::where('codigo_externo', 'IMP-1')->firstOrFail();
        $this->assertSame('2026-11-20 18:00:00', $nueva->getRawOriginal('fecha_cierre'));
        $this->assertSame('Municipalidad', $nueva->tipo_comprador);
        $this->assertSame(['Arroz grado 1'], $nueva->items()->pluck('nombre_producto')->all());
        $this->assertSame('761112223', $nueva->items()->value('proveedor_rut_normalizado'));
        $this->assertSame(['2026-10-02'], CoberturaDiaria::pluck('fecha')->map->format('Y-m-d')->all());
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('imp_chilecompra_licitaciones'));

        // se puede repetir sin duplicar (las temporales ya no existen: avisa y no hace nada)
        $this->artisan('mercado:importar')->assertFailed();
        $this->assertSame(1, Licitacion::where('codigo_externo', 'IMP-1')->count());
    }

    public function test_saving_an_alert_returns_to_the_search_even_after_loading_brand_css(): void
    {
        $beto = $this->habilitar($this->beto);
        $this->actingAs($beto)->get('/mercado-publico?q=arroz')->assertOk();
        // el navegador pide la hoja de marca después de la página: no debe quedar como "página anterior"
        $css = $this->actingAs($beto)->get('/marca.css')->assertOk();
        $this->assertStringContainsString('--brand', $css->getContent());
        $this->assertEmpty($css->headers->getCookies());

        $this->actingAs($beto)->post('/mercado-publico/alertas', ['nombre' => 'Arroz', 'palabras_clave' => 'arroz', 'frecuencia' => 'diaria'])
            ->assertRedirect(url('/mercado-publico?q=arroz'));
        $this->actingAs($beto)->post('/mercado-publico/alertas', ['palabras_clave' => 'arroz', 'frecuencia' => 'diaria'])
            ->assertRedirect(url('/mercado-publico?q=arroz'))->assertSessionHasErrors('nombre');
    }
}
