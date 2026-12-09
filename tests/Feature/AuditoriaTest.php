<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

class AuditoriaTest extends TestCase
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
        $this->ana = $this->activate('Ana Admin', 'ana@empresa.cl', true, 'admin');
        $this->beto = $this->activate('Beto Usuario', 'beto@empresa.cl', false, 'user');
    }

    public function test_only_admins_and_denials_are_logged(): void
    {
        foreach (['/admin/auditoria', '/admin/auditoria/estadisticas', '/admin/auditoria/seguridad'] as $url) {
            $this->actingAs($this->beto)->get($url)->assertForbidden();
            $this->actingAs($this->ana)->get($url)->assertOk()->assertSee('Bitácora')->assertSee('Estadísticas');
        }
        $this->assertSame(3, AuditLog::where('event', 'acceso.denegado')->where('user_id', $this->beto->id)->count());
        $this->assertSame('Beto Usuario <beto@empresa.cl>', AuditLog::where('event', 'acceso.denegado')->first()->user_label);
    }

    public function test_log_lists_and_filters_events(): void
    {
        $this->actingAs($this->ana)->get('/admin/auditoria')->assertOk()
            ->assertSee('Cuenta activada')->assertSee('Beto Usuario');

        $res = $this->actingAs($this->ana)->get('/admin/auditoria?evento=activacion.completada&usuario='.$this->beto->id)->assertOk();
        $logs = collect($res->viewData('logs')->items());
        $this->assertCount(1, $logs);
        $this->assertSame('activacion.completada', $logs->first()->event);
        $this->assertSame($this->beto->id, $logs->first()->user_id);

        $this->actingAs($this->ana)->get('/admin/auditoria?desde=no-es-fecha')->assertSessionHasErrors('desde');
    }

    public function test_labels_survive_account_deletion(): void
    {
        $this->actingAs($this->ana)->delete("/admin/usuarios/{$this->beto->id}");
        $log = AuditLog::where('event', 'activacion.completada')->where('user_label', 'like', 'Beto%')->first();
        $this->assertNotNull($log);
        $this->assertNull($log->user_id);
        $this->actingAs($this->ana)->get('/admin/auditoria')->assertSee('Beto Usuario');
    }

    public function test_csv_export_is_logged(): void
    {
        $res = $this->actingAs($this->ana)->get('/admin/auditoria/exportar?categoria=cuenta');
        $res->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $csv = $res->streamedContent();
        $this->assertStringContainsString('Fecha;Categoría', $csv);
        $this->assertStringContainsString('Cuenta activada', $csv);
        $this->assertSame(1, AuditLog::where('event', 'auditoria.exportada')->count());
    }

    public function test_statistics_show_server_and_controls(): void
    {
        $this->actingAs($this->ana)->get('/admin/auditoria/estadisticas')->assertOk()
            ->assertSee('Versión de PHP')->assertSee(PHP_VERSION)
            ->assertSee('Límite de memoria')->assertSee('Espacio en disco')
            ->assertSee('Controles para auditoría')->assertSee('Al menos dos administradores activos');
    }

    public function test_lockout_and_invalid_link_are_security_events(): void
    {
        foreach (range(1, config('boveda.login_max_attempts')) as $_) {
            $this->postJson('/login', ['email' => 'beto@empresa.cl', 'auth_key' => $this->fx['admin']['payload']['auth_key']]);
        }
        $this->assertSame(1, AuditLog::where('event', 'login.bloqueado')->count());

        $this->get('/activar/token-que-no-existe')->assertOk();
        $this->assertSame(1, AuditLog::where('event', 'enlace.invalido')->count());
    }

    public function test_security_alerts_and_incident_register(): void
    {
        // 10 fallos desde la misma IP en la última hora
        foreach (range(1, 10) as $_) {
            AuditLog::create(['event' => 'login.fallido', 'ip_address' => '203.0.113.9', 'meta' => ['paso' => 'contraseña'], 'created_at' => now()]);
        }
        // contraseña correcta pero 2FA fallido dos veces
        foreach (range(1, 2) as $_) {
            AuditLog::create(['event' => 'login.fallido', 'user_id' => $this->beto->id, 'user_label' => 'Beto Usuario <beto@empresa.cl>', 'meta' => ['paso' => '2fa'], 'created_at' => now()]);
        }

        $this->actingAs($this->ana)->get('/admin/auditoria/seguridad')->assertOk()
            ->assertSee('Posible ataque de fuerza bruta desde 203.0.113.9')
            ->assertSee('La contraseña de Beto Usuario podría estar comprometida')
            ->assertSee('Hay un solo administrador activo')
            ->assertSee('Ley 21.719');

        $this->actingAs($this->ana)->get('/admin/auditoria/incidentes/nuevo?titulo=Prueba&nivel=alta')->assertOk()->assertSee('Prueba');

        $this->actingAs($this->ana)->post('/admin/auditoria/incidentes', [
            'title' => 'Acceso sospechoso a cuenta', 'description' => 'Se detectaron intentos 2FA fallidos.',
            'severity' => 'alta', 'status' => 'abierto', 'detected_at' => now()->format('Y-m-d\TH:i'),
            'reasonable_risk' => '1', 'sensitive_data' => '0',
        ])->assertRedirect(route('admin.auditoria.seguridad'));

        $inc = Incident::first();
        $this->assertSame(['Agencia'], $inc->pendingNotices());
        $this->assertSame(1, AuditLog::where('event', 'incidente.registrado')->count());
        $this->actingAs($this->ana)->get('/admin/auditoria/seguridad')->assertSee('Pendiente: Agencia');

        $this->actingAs($this->ana)->put("/admin/auditoria/incidentes/{$inc->id}", [
            'title' => $inc->title, 'description' => $inc->description, 'severity' => 'alta', 'status' => 'cerrado',
            'detected_at' => now()->format('Y-m-d\TH:i'), 'reasonable_risk' => '1', 'sensitive_data' => '0',
            'agency_notified_at' => now()->format('Y-m-d\TH:i'), 'measures' => 'Se pidió cambio de contraseña.',
        ])->assertRedirect();
        $this->assertSame([], $inc->fresh()->pendingNotices());
        $this->assertSame('cerrado', $inc->fresh()->status);
    }
}
