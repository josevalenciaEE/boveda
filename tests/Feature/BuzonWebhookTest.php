<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\SalesInbox;
use App\Models\User;
use App\Notifications\AvisoBuzon;
use App\Support\BuzonMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/** Buzón por webhook (Ventas 1.6.0): formularios propios (WPForms) entregan al buzón y se cifran al recibirlos. */
class BuzonWebhookTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private const TOKEN = 'bvd_prueba_0123456789abcdef0123456789abcdef';

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->loadFixture();
        config([
            'buzon.sitios' => ['ee' => ['nombre' => 'Sitio EE', 'dominios' => ['https://efectoeducativo.cl']], 'otro' => ['nombre' => 'Otro', 'dominios' => []]],
            'buzon.tokens' => ['ee' => hash('sha256', self::TOKEN)],
        ]);
        $this->ana = $this->activate('Ana Gerencia', 'ana@empresa.cl', true, 'admin');
        $this->actingAs($this->ana)->put('/admin/modulos', [
            'modulos' => [$this->ana->id => ['claves', 'listas', 'ventas', 'usuarios', 'auditoria']],
            'ventas_rol' => [$this->ana->id => 'supervisor'],
        ])->assertRedirect();
        $this->app['auth']->forgetGuards();
    }

    private function envio(array $extra = []): array
    {
        return $extra + [
            'uuid' => (string) Str::uuid(),
            'formulario' => 'Contacto',
            'pagina' => 'https://efectoeducativo.cl/contacto/',
            'campos' => [
                ['etiqueta' => 'Nombre', 'tipo' => 'name', 'valor' => 'Marta Soto'],
                ['etiqueta' => 'Nombre del colegio', 'tipo' => 'text', 'valor' => 'Colegio Los Andes'],
                ['etiqueta' => 'País', 'tipo' => 'select', 'valor' => 'Chile'],
                ['etiqueta' => 'Correo', 'tipo' => 'email', 'valor' => 'marta@losandes.cl'],
                ['etiqueta' => 'WhatsApp', 'tipo' => 'phone', 'valor' => '+56 9 8482 5787'],
                ['etiqueta' => '¿Cómo prefieres que te contactemos?', 'tipo' => 'radio', 'valor' => 'Por WhatsApp'],
                ['etiqueta' => 'Acepto la política de privacidad', 'tipo' => 'gdpr-checkbox', 'valor' => 'Acepto'],
            ],
        ];
    }

    public function test_connection_key_is_required_per_site(): void
    {
        $this->getJson('/api/buzon/ee')->assertUnauthorized();
        $this->withToken('incorrecta')->getJson('/api/buzon/ee')->assertUnauthorized();
        $this->withToken(self::TOKEN)->getJson('/api/buzon/otro')->assertUnauthorized(); // la llave es de otro sitio
        $this->withToken(self::TOKEN)->getJson('/api/buzon/nadie')->assertNotFound();
        $this->withToken(self::TOKEN)->getJson('/api/buzon/ee')->assertOk()->assertJsonPath('sitio', 'Sitio EE')->assertJsonPath('supervisores', 1);
        $this->withToken('incorrecta')->postJson('/api/buzon/ee', $this->envio())->assertUnauthorized();
        $this->assertSame(0, SalesInbox::count());
    }

    public function test_submission_is_encrypted_on_arrival_and_plaintext_is_not_stored(): void
    {
        $body = $this->envio();
        $this->withToken(self::TOKEN)->postJson('/api/buzon/ee', $body)->assertCreated();
        $e = SalesInbox::first();
        $this->assertSame([$body['uuid'], 'ee', 'CL', 'whatsapp', '+56 9 8482 5787'], [$e->uuid, $e->sitio, $e->pais, $e->contacto_canal, $e->contacto_dato]);
        $this->assertNotNull($e->consentimiento_at);
        $this->assertStringStartsWith('v1.', $e->ciphertext);
        $this->assertEqualsCanonicalizing([(string) $this->ana->id, 'org'], array_keys($e->llaves));
        foreach (DB::table('sales_inbox')->get() as $row) {
            foreach (['Marta', 'Los Andes', 'losandes'] as $t) {
                $this->assertStringNotContainsString($t, json_encode($row), "«{$t}» no queda legible");
            }
        }
        $this->assertTrue(AuditLog::where('event', 'buzon.recibido')->where('meta->origen', 'webhook')->exists());
        Notification::assertSentTo($this->ana, AvisoBuzon::class, fn ($n) => $n->sitio === 'Sitio EE' && $n->pais === 'Chile');

        // el supervisor la ve en su bandeja como cualquier entrada
        $this->actingAs($this->ana->fresh())->getJson('/api/ventas')->assertJsonPath('bandeja.entradas.0.uuid', $body['uuid'])->assertJsonPath('bandeja.entradas.0.contacto_canal', 'whatsapp');

        // reintento del sitio con el mismo uuid: no se duplica
        $this->withToken(self::TOKEN)->postJson('/api/buzon/ee', $body)->assertOk()->assertJsonPath('duplicado', true);
        $this->assertSame(1, SalesInbox::count());
    }

    public function test_without_consent_box_there_is_no_consent_and_empty_submissions_fail(): void
    {
        $body = $this->envio();
        $body['campos'] = array_values(array_filter($body['campos'], fn ($c) => $c['tipo'] !== 'gdpr-checkbox'));
        $this->withToken(self::TOKEN)->postJson('/api/buzon/ee', $body)->assertCreated();
        $this->assertNull(SalesInbox::first()->consentimiento_at);

        $this->withToken(self::TOKEN)->postJson('/api/buzon/ee', $this->envio(['campos' => [['etiqueta' => 'Mensaje', 'tipo' => 'textarea', 'valor' => 'Hola']]]))->assertStatus(422);

        // sin supervisores no hay a quién cifrarlo
        $this->actingAs($this->ana)->put('/admin/modulos', ['modulos' => [$this->ana->id => ['claves', 'usuarios', 'auditoria']]]);
        $this->app['auth']->forgetGuards();
        $this->withToken(self::TOKEN)->postJson('/api/buzon/ee', $this->envio())->assertStatus(503);
    }

    public function test_field_mapping_by_label_and_type(): void
    {
        $d = BuzonMapper::map([
            ['etiqueta' => 'Nombre', 'tipo' => 'text', 'valor' => 'Marta'],
            ['etiqueta' => 'Apellido', 'tipo' => 'text', 'valor' => 'Soto'],
            ['etiqueta' => 'Institución educativa', 'tipo' => 'text', 'valor' => 'Liceo 1'],
            ['etiqueta' => 'Cargo', 'tipo' => 'text', 'valor' => 'Directora'],
            ['etiqueta' => 'E-mail', 'tipo' => 'text', 'valor' => 'm@l1.cl'],
            ['etiqueta' => 'Teléfono de contacto', 'tipo' => 'text', 'valor' => '22223333'],
            ['etiqueta' => 'Producto de interés', 'tipo' => 'checkbox', 'valor' => ['Licencias', 'Capacitación']],
            ['etiqueta' => 'Cuéntanos tu necesidad', 'tipo' => 'textarea', 'valor' => 'Demo'],
            ['etiqueta' => 'Cantidad de estudiantes', 'tipo' => 'number', 'valor' => '450'],
            ['etiqueta' => 'Vacío', 'tipo' => 'text', 'valor' => ''],
        ]);
        $this->assertSame(['Marta Soto', 'Liceo 1', 'Directora', 'm@l1.cl', '22223333', 'Licencias, Capacitación', 'correo', false],
            [$d['nombre'], $d['institucion'], $d['cargo'], $d['correo'], $d['whatsapp'], $d['interes'], $d['canal'], $d['consentimiento']]);
        $this->assertSame("Demo\nCantidad de estudiantes: 450", $d['mensaje']);

        // el canal elegido manda, salvo que no haya dato para él
        $this->assertSame('telefono', BuzonMapper::map([['etiqueta' => 'Teléfono', 'valor' => '2222'], ['etiqueta' => 'Medio de contacto', 'valor' => 'Llamada telefónica']])['canal']);
        $this->assertSame('correo', BuzonMapper::map([['etiqueta' => 'Correo', 'valor' => 'a@b.cl'], ['etiqueta' => 'Medio de contacto', 'valor' => 'WhatsApp']])['canal']);
        $this->assertSame(['CL', 'PE', null], [BuzonMapper::pais('chile'), BuzonMapper::pais('Perú'), BuzonMapper::pais('Narnia')]);
    }
}
