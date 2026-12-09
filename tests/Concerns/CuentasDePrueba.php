<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\InvitationService;
use PragmaRX\Google2FA\Google2FA;

/** Activa cuentas reales usando el material criptográfico de tests/Fixtures/crypto.json. */
trait CuentasDePrueba
{
    protected array $fx;

    protected function loadFixture(): void
    {
        $this->fx = json_decode(file_get_contents(base_path('tests/Fixtures/crypto.json')), true);
        config(['boveda.kdf_iterations' => $this->fx['iterations']]);
    }

    protected function otp(User $user, int $offsetSteps = 0): string
    {
        $g = new Google2FA;

        return $g->oathTotp($user->fresh()->two_factor_secret, $g->getTimestamp() + $offsetSteps);
    }

    /** $fixture: 'admin' (crea la llave de la organización) o 'user'. */
    protected function activate(string $name, string $email, bool $isAdmin, string $fixture): User
    {
        $url = app(InvitationService::class)->invite($name, $email, $isAdmin);
        $token = basename(parse_url($url, PHP_URL_PATH));
        $payload = $this->fx[$fixture]['payload'] + ['acepta_politica' => true, 'acepta_info_recuperacion' => true];
        if ($fixture === 'admin' && \App\Models\OrganizationKey::current()) {
            unset($payload['organization']);
        }
        $this->postJson("/activar/{$token}", $payload)->assertOk();
        $user = User::findByEmail($email);
        $this->postJson("/activar/{$token}/2fa", ['code' => $this->otp($user)])->assertOk();
        $this->post('/salir');
        $this->app['auth']->forgetGuards();

        return $user->fresh();
    }
}
