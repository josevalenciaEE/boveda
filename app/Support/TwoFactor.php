<?php

namespace App\Support;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use PragmaRX\Google2FA\Google2FA;

/** TOTP compatible con Google Authenticator, Microsoft Authenticator, Authy, etc. */
final class TwoFactor
{
    public function __construct(private Google2FA $g2fa = new Google2FA) {}

    public function newSecret(): string
    {
        return $this->g2fa->generateSecretKey(32);
    }

    public function qrSvg(User $user, string $secret): string
    {
        $uri = $this->g2fa->getQRCodeUrl(config('empresa.nombre'), $user->email, $secret);
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd));

        return $writer->writeString($uri);
    }

    /**
     * Verifica un código y bloquea su reutilización (guarda el último paso de tiempo usado).
     */
    public function verifyAndConsume(User $user, string $code, ?string $secret = null): bool
    {
        $code = preg_replace('/\D/', '', $code);
        $secret ??= $user->two_factor_secret;
        if (strlen($code) !== 6 || ! $secret) {
            return false;
        }

        // con un timestep previo (0 si nunca se usó) la librería devuelve el paso aceptado como entero
        $timestep = $this->g2fa->verifyKeyNewer($secret, $code, (int) ($user->two_factor_last_timestep ?? 0), 1);
        if ($timestep === false) {
            return false;
        }

        $user->forceFill(['two_factor_last_timestep' => $timestep === true ? $this->g2fa->getTimestamp() : $timestep])->save();

        return true;
    }
}
