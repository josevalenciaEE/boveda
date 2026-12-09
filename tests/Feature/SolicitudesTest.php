<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DataRequest;
use App\Models\DataRequestReview;
use App\Models\User;
use App\Notifications\SolicitudDatosRegistrada;
use App\Notifications\SolicitudDatosRevisada;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/**
 * Solicitudes de derechos del titular (Ley 21.719) sobre las bases de datos internas.
 * El servidor no busca en los datos (van cifrados): registra la solicitud, reparte la revisión, guarda conteos
 * y un anexo cifrado solo para administradores, que se borra al cerrar.
 */
class SolicitudesTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;

    private User $beto;

    private User $carla;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        $this->ana = $this->activate('Ana Admin', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Usuario', 'beto@empresa.cl', false, 'user');
        $this->carla = $this->activate('Carla Sinbases', 'carla@empresa.cl', false, 'user');
        Carbon::setTestNow(Carbon::parse('2026-11-05 15:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lista(User $owner): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($owner)->postJson('/api/listas', [
            'uuid' => $uuid, 'meta_ciphertext' => $this->fx['item']['create']['ciphertext'], 'owner_key' => $this->fx['item']['create']['owner_key'],
        ])->assertCreated();

        return $uuid;
    }

    private function registrar(array $extra = []): string
    {
        return $this->actingAs($this->ana)->postJson('/api/solicitudes', $extra + [
            'tipo' => 'supresion', 'nombre' => 'Juan Pérez', 'correo' => 'Juan@Gmail.com', 'canal' => 'correo', 'recibida_el' => '2026-11-03',
        ])->assertCreated()->json('folio');
    }

    private function resumen(array $r = []): array
    {
        return $r + ['bases_revisadas' => 2, 'coincidencias' => 1, 'rectificados' => 0, 'eliminados' => 1, 'exportados' => 0, 'solo_lectura' => 0];
    }

    public function test_only_admins_register_and_team_is_notified_without_titular_data(): void
    {
        $this->lista($this->ana);
        $this->lista($this->beto);

        $this->actingAs($this->beto)->postJson('/api/solicitudes', ['tipo' => 'supresion', 'correo' => 'x@x.cl', 'canal' => 'correo', 'recibida_el' => '2026-11-03'])->assertForbidden();
        $this->actingAs($this->ana)->postJson('/api/solicitudes', ['tipo' => 'supresion', 'nombre' => 'Solo Nombre', 'canal' => 'correo', 'recibida_el' => '2026-11-03'])
            ->assertStatus(422)->assertJsonValidationErrors('correo');
        $this->actingAs($this->ana)->postJson('/api/solicitudes', ['tipo' => 'supresion', 'correo' => 'x@x.cl', 'canal' => 'correo', 'recibida_el' => '2026-12-31'])
            ->assertStatus(422);

        $folio = $this->registrar();
        $this->assertSame('SOL-2026-0001', $folio);
        $this->assertSame('SOL-2026-0002', $this->registrar(['correo' => 'otra@x.cl']));

        $s = DataRequest::where('folio', $folio)->firstOrFail();
        $this->assertSame('2026-12-03', $s->vence_el->format('Y-m-d'), '30 días corridos');
        $this->assertSame('juan@gmail.com', $s->titular['correo']);
        $this->assertStringNotContainsString('juan@gmail.com', DB::table('data_requests')->where('id', $s->id)->value('titular'), 'titular cifrado en la base');

        // Ana y Beto tienen bases; Carla no tiene ninguna: queda resuelta sola
        $estados = $s->reviews()->with('user')->get()->mapWithKeys(fn ($r) => [$r->user->name => $r->estado])->all();
        $this->assertSame(['Ana Admin' => 'pendiente', 'Beto Usuario' => 'pendiente', 'Carla Sinbases' => 'sin_bases'], $estados);

        Notification::assertSentTo($this->beto, SolicitudDatosRegistrada::class, function ($n) {
            $mail = $n->toMail($this->beto);
            $texto = $mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines);

            return str_contains($texto, 'SOL-2026-0001') && ! str_contains(mb_strtolower($texto), 'juan');
        });
        Notification::assertNotSentTo($this->carla, SolicitudDatosRegistrada::class);
        $this->assertTrue(AuditLog::where('event', 'solicitud.registrada')->exists());

        // bloqueo temporal: 2 días hábiles (lunes 2/11 → miércoles 4/11)
        $this->registrar(['tipo' => 'bloqueo', 'correo' => 'b@x.cl', 'recibida_el' => '2026-11-02']);
        $this->assertSame('2026-11-04', DataRequest::where('tipo', 'bloqueo')->value('vence_el')->format('Y-m-d'));
    }

    public function test_each_person_sees_their_review_admin_sees_all_and_exclusion_list(): void
    {
        $this->lista($this->beto);
        $folio = $this->registrar();

        $beto = $this->actingAs($this->beto)->getJson('/api/solicitudes')->assertOk();
        $beto->assertJsonPath('admin', false)->assertJsonMissingPath('todas');
        $beto->assertJsonPath('mias.0.folio', $folio)->assertJsonPath('mias.0.titular.correo', 'juan@gmail.com')->assertJsonPath('mias.0.mi_estado', 'pendiente')
            ->assertJsonPath('mias.0.dias_restantes', 28);
        $beto->assertJsonPath('exclusiones.0.titular.correo', 'juan@gmail.com');
        $this->assertSame([$this->ana->id], collect($beto->json('admins'))->pluck('id')->all(), 'el anexo se cifra solo para administradores');

        $this->actingAs($this->ana)->getJson('/api/solicitudes')->assertOk()->assertJsonPath('todas.0.folio', $folio)->assertJsonCount(3, 'todas.0.revisiones');

        // sin el módulo Bases de datos no hay acceso
        $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => [$this->beto->id => ['claves']]]);
        $this->actingAs($this->beto->fresh())->getJson('/api/solicitudes')->assertForbidden();
    }

    public function test_review_with_sealed_annex_notifies_admins_when_all_done(): void
    {
        $this->lista($this->ana); // Ana también tiene bases: su revisión queda pendiente
        $lista = $this->lista($this->beto);
        $folio = $this->registrar();
        $env = $this->fx['item']['create']['ciphertext'];
        $sealed = $this->fx['item']['sealed_for_user'];

        // la eliminación queda ligada al folio en la bitácora
        $this->actingAs($this->beto)->postJson("/api/listas/{$lista}/registros", ['records' => [['uuid' => $u = (string) Str::uuid(), 'ciphertext' => $env]]])->assertOk();
        $this->actingAs($this->beto)->postJson("/api/listas/{$lista}/registros/eliminar", ['uuids' => [$u], 'solicitud' => $folio])->assertOk();
        $this->assertSame($folio, AuditLog::where('event', 'registros.eliminados')->latest('id')->first()->meta['folio']);

        // el anexo solo puede sellarse para administradores
        $this->actingAs($this->beto)->postJson("/api/solicitudes/{$folio}/revision", [
            'estado' => 'procesado', 'resumen' => $this->resumen(), 'anexo' => $env, 'anexo_llaves' => [$this->beto->id => $sealed],
        ])->assertStatus(422);
        // quien no fue asignado no puede revisar
        $otro = $this->activate('Dani Nueva', 'dani@empresa.cl', false, 'user');
        $this->actingAs($otro)->postJson("/api/solicitudes/{$folio}/revision", ['estado' => 'sin_coincidencias', 'resumen' => $this->resumen()])->assertForbidden();

        $this->actingAs($this->beto)->postJson("/api/solicitudes/{$folio}/revision", [
            'estado' => 'procesado', 'resumen' => $this->resumen(), 'anexo' => $env, 'anexo_llaves' => [$this->ana->id => $sealed], 'notas' => 'Estaba en la base de la feria',
        ])->assertOk();
        Notification::assertNotSentTo($this->ana, SolicitudDatosRevisada::class);

        $this->actingAs($this->ana)->postJson("/api/solicitudes/{$folio}/revision", ['estado' => 'sin_coincidencias', 'resumen' => $this->resumen(['coincidencias' => 0, 'eliminados' => 0])])->assertOk();
        Notification::assertSentTo($this->ana, SolicitudDatosRevisada::class);

        $anexos = $this->actingAs($this->ana)->getJson("/api/solicitudes/{$folio}/anexos")->assertOk()->json('anexos');
        $this->assertCount(1, $anexos);
        $this->assertSame([$this->beto->id, $env, $sealed], [$anexos[0]['user_id'], $anexos[0]['anexo'], $anexos[0]['llave']]);
        $this->actingAs($this->beto)->getJson("/api/solicitudes/{$folio}/anexos")->assertForbidden();

        $this->actingAs($this->ana)->postJson("/api/solicitudes/{$folio}/certificado")->assertOk();
        $this->assertTrue(AuditLog::where('event', 'solicitud.certificado')->exists());
    }

    public function test_extend_once_and_close_deletes_annex(): void
    {
        $this->lista($this->beto);
        $folio = $this->registrar();
        $this->actingAs($this->beto)->postJson("/api/solicitudes/{$folio}/revision", [
            'estado' => 'procesado', 'resumen' => $this->resumen(), 'anexo' => $this->fx['item']['create']['ciphertext'], 'anexo_llaves' => [$this->ana->id => $this->fx['item']['sealed_for_user']],
        ])->assertOk();

        $this->actingAs($this->beto)->postJson("/api/solicitudes/{$folio}/prorroga", ['motivo' => 'Volumen de bases a revisar'])->assertForbidden();
        $this->actingAs($this->ana)->postJson("/api/solicitudes/{$folio}/prorroga", ['motivo' => 'corto'])->assertStatus(422);
        $this->actingAs($this->ana)->postJson("/api/solicitudes/{$folio}/prorroga", ['motivo' => 'Volumen de bases a revisar'])->assertOk()->assertJsonPath('vence_el', '2027-01-02');
        $this->actingAs($this->ana)->postJson("/api/solicitudes/{$folio}/prorroga", ['motivo' => 'Otra prórroga más'])->assertStatus(422);

        $this->actingAs($this->ana)->postJson("/api/solicitudes/{$folio}/cerrar", ['respuesta' => 'Se eliminaron sus datos de todas las bases; se adjunta certificado.'])->assertOk();
        $this->assertNull(DataRequestReview::whereNotNull('anexo')->first(), 'el anexo se borra al cerrar');
        $this->actingAs($this->beto)->postJson("/api/solicitudes/{$folio}/revision", ['estado' => 'sin_coincidencias', 'resumen' => $this->resumen()])->assertStatus(422);
        $this->actingAs($this->beto)->getJson('/api/solicitudes')->assertJsonCount(0, 'mias')->assertJsonPath('exclusiones.0.tipo', 'supresion');

        // la constancia se conserva el plazo configurado y luego se elimina
        Carbon::setTestNow(now()->addDays(config('boveda.solicitudes.conservar_dias') + 1));
        $this->artisan('boveda:podar')->assertSuccessful();
        $this->assertSame(0, DataRequest::count());
    }
}
