<?php

namespace Tests\Feature;

use App\Models\SalesLead;
use App\Models\User;
use App\Notifications\AvisoProspecto;
use App\Notifications\ResumenVentas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\CuentasDePrueba;
use Tests\TestCase;

/** Ventas 1.3.1: resumen diario (07:30, con el del calendario) y avisos inmediatos por cambios de otra persona. */
class VentasAvisosTest extends TestCase
{
    use CuentasDePrueba, RefreshDatabase;

    private User $ana;    // supervisora

    private User $beto;   // vendedor

    private User $carla;  // vendedora

    private string $env;

    private string $sealed;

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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function base(User $u): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($u)->postJson('/api/ventas/base', [
            'uuid' => $uuid, 'meta_ciphertext' => $this->env, 'owner_key' => $this->fx['item']['create']['owner_key'],
            'org_key' => $this->sealed, 'accesos' => $u->id === $this->ana->id ? [] : [$this->ana->id => $this->sealed],
        ])->assertCreated();

        return $uuid;
    }

    private function lead(User $as, string $base, array $extra = []): string
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($as)->postJson('/api/ventas/prospectos', $extra + ['uuid' => $uuid, 'base' => $base, 'ciphertext' => $this->env])->assertCreated();

        return $uuid;
    }

    public function test_immediate_alerts_only_for_changes_by_someone_else(): void
    {
        $bBase = $this->base($this->beto);

        // lo propio no avisa
        $own = $this->lead($this->beto, $bBase, ['temperatura' => 'caliente', 'monto_estimado' => 2500000, 'moneda' => 'CLP', 'pais' => 'CL']);
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$own}", ['etapa' => 'contactado'])->assertOk();
        Notification::assertNotSentTo($this->beto, AvisoProspecto::class);

        // la supervisora crea uno para Beto y cambia la etapa de otro: avisos sin nombres, con enlace a la ficha
        $nuevo = $this->lead($this->ana, $bBase);
        Notification::assertSentTo($this->beto, AvisoProspecto::class, fn ($n) => $n->tipo === 'creado' && str_ends_with($n->enlace, "/ventas#p-{$nuevo}"));
        $this->actingAs($this->ana)->putJson("/api/ventas/prospectos/{$own}", ['etapa' => 'cotizado'])->assertOk();
        Notification::assertSentTo($this->beto, AvisoProspecto::class, function ($n) {
            $mail = $n->toMail($this->beto);

            return $n->tipo === 'etapa' && $n->resumen === 'Caliente · Cotizado · $2.500.000 · Chile' && str_contains($mail->subject, 'Cotizado');
        });

        // Beto gana uno: la supervisora recibe el aviso de cierre
        $this->actingAs($this->beto)->putJson("/api/ventas/prospectos/{$own}", ['etapa' => 'ganado'])->assertOk();
        Notification::assertSentTo($this->ana, AvisoProspecto::class, fn ($n) => $n->tipo === 'cerrado' && $n->etapa === 'Ganado' && $n->vendedor === 'Beto Vendedor');
        Notification::assertNotSentTo($this->carla, AvisoProspecto::class);

        // con los avisos desactivados no llega nada
        $this->actingAs($this->beto)->putJson('/api/ventas/preferencias', ['resumen' => true, 'inmediatos' => false])->assertOk();
        $this->actingAs($this->beto)->getJson('/api/ventas')->assertJsonPath('avisos.inmediatos', false)->assertJsonPath('avisos.resumen', true);
        Notification::fake();
        $this->lead($this->ana, $bBase);
        Notification::assertNotSentTo($this->beto, AvisoProspecto::class);
    }

    public function test_daily_digest_with_today_overdue_team_and_yesterday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:30:00', 'UTC')); // 07:30 en Chile
        $bBase = $this->base($this->beto);
        $cBase = $this->base($this->carla);
        $hoy = now('America/Santiago')->setTime(9, 0)->utc()->toIso8601String();
        $ayer = now('America/Santiago')->subDays(2)->setTime(9, 0)->utc()->toIso8601String();
        $manana = now('America/Santiago')->addDay()->setTime(9, 0)->utc()->toIso8601String();

        $this->lead($this->beto, $bBase, ['proximo_seguimiento_at' => $hoy, 'temperatura' => 'tibio']);
        $this->lead($this->beto, $bBase, ['proximo_seguimiento_at' => $ayer]);
        $this->lead($this->beto, $bBase, ['proximo_seguimiento_at' => $manana]);                    // aún no
        $this->lead($this->beto, $bBase, ['proximo_seguimiento_at' => $ayer, 'etapa' => 'perdido', 'motivo_perdida' => 'precio']); // cerrado: no
        $this->lead($this->carla, $cBase, ['proximo_seguimiento_at' => $ayer]);
        SalesLead::query()->update(['created_at' => now()->subDay()]);                               // "ayer" para el resumen del equipo
        $this->actingAs($this->carla)->putJson('/api/ventas/preferencias', ['resumen' => false, 'inmediatos' => true])->assertOk();
        Notification::fake();

        $this->artisan('boveda:resumen-calendario')->assertSuccessful();   // la misma tarea programada lanza el de Ventas

        Notification::assertSentTo($this->beto, ResumenVentas::class, function ($n) {
            $mail = $n->toMail($this->beto);

            return count($n->hoy) === 1 && count($n->vencidos) === 1 && $n->equipo === null
                && str_contains($n->hoy[0]['resumen'], 'Tibio') && str_contains($mail->subject, '1 seguimiento(s) para hoy y 1 vencido(s)');
        });
        Notification::assertNotSentTo($this->carla, ResumenVentas::class);   // lo desactivó
        Notification::assertSentTo($this->ana, ResumenVentas::class, fn ($n) => $n->hoy === [] && $n->equipo['vencidos'] === ['Beto Vendedor' => 1, 'Carla Vendedora' => 1]
            && $n->equipo['hoy'] === ['Beto Vendedor' => 1] && $n->equipo['nuevos'] === 5);

        // una vez al día
        Notification::fake();
        $this->artisan('ventas:resumen')->assertSuccessful();
        Notification::assertNothingSent();
    }
}
