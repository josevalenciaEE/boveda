<?php

namespace Tests\Feature;

use App\Models\AccountRecovery;
use App\Models\Consent;
use App\Models\OrganizationKey;
use App\Models\User;
use App\Notifications\ContrasenaCambiada;
use App\Notifications\CuentaActivada;
use App\Notifications\IntentosFallidos;
use App\Notifications\InvitacionCuenta;
use App\Notifications\RecuperacionSolicitada;
use App\Notifications\SolicitudAyudaRecuperacion;
use App\Services\InvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

/**
 * Flujo completo de cuenta con material criptográfico REAL generado por el módulo del navegador
 * (tests/Fixtures/crypto.json, regenerable con: node scripts/generar-fixture-cripto.mjs).
 */
class FlujoCuentaTest extends TestCase
{
    use RefreshDatabase;

    private array $fx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = json_decode(file_get_contents(base_path('tests/Fixtures/crypto.json')), true);
        config(['boveda.kdf_iterations' => $this->fx['iterations']]);
        Notification::fake();
        $this->withoutVite();
    }

    private function tokenFrom(string $url): string
    {
        return basename(parse_url($url, PHP_URL_PATH));
    }

    private function otp(User $user, int $offsetSteps = 0): string
    {
        $g = new Google2FA;

        return $g->oathTotp($user->fresh()->two_factor_secret, $g->getTimestamp() + $offsetSteps);
    }

    private function accept(array $payload): array
    {
        return $payload + ['acepta_politica' => true, 'acepta_info_recuperacion' => true];
    }

    /** Activa al administrador (crea la llave de la organización). */
    private function activateAdmin(): User
    {
        $url = app(InvitationService::class)->invite('Ana Admin', 'ana@empresa.cl', true);
        $token = $this->tokenFrom($url);

        $this->get("/activar/{$token}")->assertOk()->assertSee('Ana Admin');
        $this->postJson("/activar/{$token}", $this->accept($this->fx['admin']['payload']))
            ->assertOk()->assertJsonStructure(['qr', 'secret']);

        $admin = User::findByEmail('ana@empresa.cl');
        $this->postJson("/activar/{$token}/2fa", ['code' => $this->otp($admin)])
            ->assertOk()->assertJson(['redirect' => route('boveda')]);
        $this->post('/salir');

        return $admin->fresh();
    }

    private function activateUser(): User
    {
        $url = app(InvitationService::class)->invite('Beto Usuario', 'beto@empresa.cl');
        $token = $this->tokenFrom($url);
        $this->postJson("/activar/{$token}", $this->accept($this->fx['user']['payload']))->assertOk();
        $user = User::findByEmail('beto@empresa.cl');
        $this->postJson("/activar/{$token}/2fa", ['code' => $this->otp($user)])->assertOk();
        $this->post('/salir');

        return $user->fresh();
    }

    public function test_admin_activation_creates_organization_key_and_consents(): void
    {
        $admin = $this->activateAdmin();

        $this->assertTrue($admin->isActive());
        $this->assertNotNull($admin->two_factor_confirmed_at);
        $this->assertSame($this->fx['admin']['payload']['organization']['public_key'], OrganizationKey::current()->public_key);
        $this->assertSame(OrganizationKey::current()->id, $admin->escrow_org_key_id);
        $this->assertEqualsCanonicalizing([Consent::POLITICA, Consent::INFO_RECUPERACION], $admin->consents()->pluck('type')->all());
        Notification::assertSentTo($admin, InvitacionCuenta::class);
        Notification::assertSentTo($admin, CuentaActivada::class);
    }

    public function test_server_never_stores_plain_email_or_auth_key(): void
    {
        $admin = $this->activateAdmin();
        $raw = (array) \DB::table('users')->where('id', $admin->id)->first();

        $this->assertStringNotContainsString('ana@empresa.cl', $raw['email']);
        $this->assertNotSame($this->fx['admin']['payload']['auth_key'], $raw['auth_hash']);
        $this->assertStringNotContainsString($this->fx['admin']['payload']['auth_key'], json_encode($raw));
    }

    public function test_users_cannot_be_invited_before_organization_key_exists(): void
    {
        $this->expectException(RuntimeException::class);
        app(InvitationService::class)->invite('Beto', 'beto@empresa.cl');
    }

    public function test_non_admin_cannot_create_organization_key(): void
    {
        $this->activateAdmin();
        $url = app(InvitationService::class)->invite('Beto', 'beto@empresa.cl');
        $payload = $this->accept($this->fx['user']['payload']) + ['organization' => $this->fx['admin']['payload']['organization']];

        $this->postJson('/activar/'.$this->tokenFrom($url), $payload)->assertStatus(422)->assertJsonValidationErrors('organization');
        $this->assertSame(1, OrganizationKey::count());
    }

    public function test_activation_requires_consent_and_valid_envelopes(): void
    {
        $url = app(InvitationService::class)->invite('Ana', 'ana@empresa.cl', true);
        $token = $this->tokenFrom($url);

        $this->postJson("/activar/{$token}", $this->fx['admin']['payload'])
            ->assertStatus(422)->assertJsonValidationErrors(['acepta_politica', 'acepta_info_recuperacion']);

        $bad = $this->accept(['protected_vault_key' => 'texto-en-claro'] + $this->fx['admin']['payload']);
        $this->postJson("/activar/{$token}", $bad)->assertStatus(422)->assertJsonValidationErrors('protected_vault_key');
    }

    public function test_invitation_link_is_single_use(): void
    {
        $url = app(InvitationService::class)->invite('Ana', 'ana@empresa.cl', true);
        $token = $this->tokenFrom($url);
        $this->postJson("/activar/{$token}", $this->accept($this->fx['admin']['payload']))->assertOk();
        $this->postJson("/activar/{$token}/2fa", ['code' => $this->otp(User::findByEmail('ana@empresa.cl'))])->assertOk();

        $this->get("/activar/{$token}")->assertOk()->assertSee('Este enlace ya no sirve');
        $this->postJson("/activar/{$token}", $this->accept($this->fx['admin']['payload']))->assertStatus(410);
    }

    public function test_login_params_do_not_reveal_whether_account_exists(): void
    {
        $this->activateAdmin();

        $real = $this->postJson('/login/parametros', ['email' => 'ana@empresa.cl'])->assertOk()->json();
        $this->assertSame($this->fx['admin']['payload']['kdf_salt'], $real['kdf_salt']);

        $fake1 = $this->postJson('/login/parametros', ['email' => 'nadie@empresa.cl'])->json();
        $fake2 = $this->postJson('/login/parametros', ['email' => 'NADIE@empresa.cl'])->json();
        $this->assertSame($fake1, $fake2);
        $this->assertSame(24, strlen($fake1['kdf_salt']));
        $this->assertSame($real['kdf_iterations'], $fake1['kdf_iterations']);
    }

    public function test_full_login_returns_encrypted_keys_and_blocks_code_reuse(): void
    {
        $admin = $this->activateAdmin();

        $this->postJson('/login', ['email' => 'ana@empresa.cl', 'auth_key' => $this->fx['admin']['payload']['auth_key']])
            ->assertOk()->assertJson(['next' => 'two_factor']);

        $code = $this->otp($admin, 1);
        $res = $this->postJson('/login/2fa', ['code' => $code])->assertOk();
        $this->assertSame($this->fx['admin']['payload']['protected_vault_key'], $res->json('keys.protected_vault_key'));
        $this->assertAuthenticatedAs($admin);
        $this->get('/boveda')->assertOk()->assertHeader('Cache-Control');

        // el mismo código no sirve dos veces
        $this->post('/salir');
        $this->postJson('/login', ['email' => 'ana@empresa.cl', 'auth_key' => $this->fx['admin']['payload']['auth_key']])->assertOk();
        $this->postJson('/login/2fa', ['code' => $code])->assertStatus(422);
        $this->assertGuest();
    }

    public function test_two_factor_is_required_before_session_starts(): void
    {
        $this->activateAdmin();
        $this->postJson('/login', ['email' => 'ana@empresa.cl', 'auth_key' => $this->fx['admin']['payload']['auth_key']])->assertOk();

        $this->assertGuest();
        $this->getJson('/api/cuenta/llaves')->assertStatus(401);
    }

    public function test_failed_attempts_lock_and_notify_by_email(): void
    {
        $admin = $this->activateAdmin();
        $wrong = $this->fx['user']['payload']['auth_key'];

        foreach (range(1, config('boveda.login_max_attempts')) as $_) {
            $this->postJson('/login', ['email' => 'ana@empresa.cl', 'auth_key' => $wrong])->assertStatus(422);
        }
        Notification::assertSentToTimes($admin, IntentosFallidos::class, 1);

        // bloqueado incluso con la clave correcta
        $this->postJson('/login', ['email' => 'ana@empresa.cl', 'auth_key' => $this->fx['admin']['payload']['auth_key']])->assertStatus(429);
    }

    public function test_recovery_with_recovery_key_and_two_factor(): void
    {
        $this->activateAdmin();
        $user = $this->activateUser();

        $this->post('/recuperar', ['email' => 'beto@empresa.cl'])->assertOk()->assertSee('Revisa tu correo');
        $url = null;
        Notification::assertSentTo($user, RecuperacionSolicitada::class, function ($n) use (&$url) {
            $url = $n->url;

            return true;
        });
        $token = $this->tokenFrom($url);

        // sin 2FA no se puede completar ni se entrega material
        $this->postJson("/recuperar/{$token}", $this->fx['recovery']['payload'])->assertStatus(403);

        // +1 paso: el código de la activación ya se consumió
        $this->postJson("/recuperar/{$token}/verificar", ['code' => $this->otp($user, 1)])
            ->assertOk()->assertJson(['recovery_vault_key' => $this->fx['user']['payload']['recovery_vault_key']]);

        $this->postJson("/recuperar/{$token}", $this->fx['recovery']['payload'])->assertOk();
        Notification::assertSentTo($user, ContrasenaCambiada::class);
        $this->assertNotNull(AccountRecovery::first()->used_at);

        // la contraseña anterior ya no sirve; la nueva sí
        $this->postJson('/login', ['email' => 'beto@empresa.cl', 'auth_key' => $this->fx['user']['payload']['auth_key']])->assertStatus(422);
        $this->postJson('/login', ['email' => 'beto@empresa.cl', 'auth_key' => $this->fx['recovery']['new_auth_key']])->assertOk();
    }

    public function test_recovery_request_does_not_reveal_unknown_emails(): void
    {
        $this->post('/recuperar', ['email' => 'nadie@empresa.cl'])->assertOk()->assertSee('Revisa tu correo');
        $this->assertSame(0, AccountRecovery::count());
    }

    public function test_help_request_notifies_admins(): void
    {
        $admin = $this->activateAdmin();
        $user = $this->activateUser();
        $this->post('/recuperar', ['email' => 'beto@empresa.cl']);
        $url = null;
        Notification::assertSentTo($user, RecuperacionSolicitada::class, function ($n) use (&$url) {
            $url = $n->url;

            return true;
        });

        $this->postJson('/recuperar/'.$this->tokenFrom($url).'/ayuda')->assertOk();
        Notification::assertSentTo($admin, SolicitudAyudaRecuperacion::class);
        Notification::assertNotSentTo($user, SolicitudAyudaRecuperacion::class);
    }

    public function test_suspended_user_session_is_closed(): void
    {
        $admin = $this->activateAdmin();
        $this->postJson('/login', ['email' => 'ana@empresa.cl', 'auth_key' => $this->fx['admin']['payload']['auth_key']]);
        $this->postJson('/login/2fa', ['code' => $this->otp($admin, 1)])->assertOk();

        $admin->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->app['auth']->forgetGuards(); // simula una petición nueva (el guard no reutiliza el usuario en memoria)
        $this->getJson('/api/cuenta/llaves')->assertStatus(403);
        $this->assertGuest();
    }

    public function test_security_headers_and_brand_css(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Content-Security-Policy');

        config(['empresa.color' => '#123abc']);
        $this->get('/marca.css')->assertOk()->assertSee('--brand:#123abc', false);

        config(['empresa.color' => 'red;}body{display:none']);
        $this->get('/marca.css')->assertSee('--brand:#1f5fbf', false);
    }

    public function test_privacy_page_lists_required_information(): void
    {
        config(['empresa.nombre' => 'Empresa Demo', 'empresa.email_datos' => 'datos@demo.cl']);
        $this->get('/privacidad')->assertOk()
            ->assertSee('Empresa Demo')
            ->assertSee('datos@demo.cl')
            ->assertSee('Agencia de Protección de Datos Personales')
            ->assertSee('portabilidad');
    }
}
