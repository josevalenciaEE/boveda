<?php

namespace App\Http\Controllers;

use App\Models\OrganizationKey;
use App\Models\SalesInbox;
use App\Models\User;
use App\Notifications\AvisoBuzon;
use App\Support\Audit;
use App\Support\CryptoRules;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Formulario público del buzón de prospectos, para incrustar con <iframe> en los sitios de config/buzon.php.
 * El navegador del visitante cifra los datos (AES-256-GCM, llave nueva sellada con RSA-OAEP para cada supervisor
 * de Ventas y para la organización); aquí solo se valida la forma, se frena el spam y se guarda el sobre.
 * Sin sesión ni cookies: funciona dentro de un iframe de otro dominio.
 */
class BuzonController extends Controller
{
    private const MAX_ENVELOPE = 20000;

    public function form(Request $request, string $sitio): View
    {
        $site = $this->site($sitio);
        // solo los dominios del sitio pueden incrustarlo (CSP frame-ancestors, ver SecurityHeaders)
        $request->attributes->set('frame_ancestors', $site['dominios']);
        $keys = $this->recipients();

        return view('buzon.formulario', ['config' => [
            'sitio' => $sitio,
            'enviar_url' => route('buzon.enviar', $sitio),
            'disponible' => $keys->isNotEmpty(),
            'llaves' => $keys->values(),
            'token' => Crypt::encryptString(json_encode(['t' => now()->getTimestamp(), 's' => $sitio])),
            'paises' => config('ventas.paises'),
            'intereses' => config('buzon.intereses'),
            'politica_url' => config('buzon.politica_url'),
            'empresa' => config('empresa.nombre'),
        ]]);
    }

    public function submit(Request $request, string $sitio): JsonResponse
    {
        $this->site($sitio);
        $ip = 'buzon:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ip.':m', config('buzon.limite_minuto')) || RateLimiter::tooManyAttempts($ip.':d', config('buzon.limite_dia'))) {
            return response()->json(['message' => 'Recibimos muchos envíos desde tu conexión. Intenta más tarde.'], 429);
        }
        RateLimiter::hit($ip.':m', 60);
        RateLimiter::hit($ip.':d', 86400);

        $data = $request->validate([
            'token' => ['required', 'string', 'max:1000'],
            'website' => ['nullable', 'string', 'max:200'],          // campo trampa: las personas no lo ven
            'uuid' => ['required', 'uuid', 'unique:sales_inbox,uuid'],
            'ciphertext' => CryptoRules::envelope(self::MAX_ENVELOPE),
            'llaves' => ['required', 'array', 'min:1', 'max:50'],
            'llaves.*' => CryptoRules::rsa(),
            'pais' => ['nullable', 'string', 'size:2', Rule::in(array_keys(config('ventas.paises')))],
            'canal' => ['required', Rule::in(['correo', 'whatsapp', 'telefono'])],
            'dato' => ['required', 'string', 'max:160'],
            'consentimiento' => ['accepted'],
        ]);

        // robots: campo trampa lleno o envío instantáneo → se responde "ok" sin guardar nada
        if (! empty($data['website']) || ! $this->tokenOk($data['token'], $sitio)) {
            return response()->json(['ok' => true], 201);
        }

        $dato = trim($data['dato']);
        $valid = $data['canal'] === 'correo' ? filter_var($dato, FILTER_VALIDATE_EMAIL) : preg_match('/^\+?[\d\s().-]{6,20}$/', $dato);
        abort_unless($valid, 422, $data['canal'] === 'correo' ? 'Revisa tu correo.' : 'Revisa tu número de WhatsApp o teléfono.');

        // las llaves deben ser de supervisores actuales o de la organización; al menos un supervisor
        $allowed = $this->recipients()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $sent = array_map('strval', array_keys($data['llaves']));
        if (array_diff($sent, $allowed) || ! array_diff($sent, ['org'])) {
            return response()->json(['message' => 'El formulario cambió mientras lo completabas. Recarga la página e inténtalo de nuevo.', 'retry' => true], 409);
        }

        $entry = SalesInbox::create([
            'uuid' => $data['uuid'],
            'sitio' => $sitio,
            'ciphertext' => $data['ciphertext'],
            'llaves' => $data['llaves'],
            'pais' => $data['pais'] ?? null,
            'contacto_canal' => $data['canal'],
            'contacto_dato' => $data['canal'] === 'correo' ? mb_strtolower($dato) : $dato,
            'consentimiento_at' => now(),
            'consentimiento_version' => config('ventas.consentimiento_version'),
        ]);
        Audit::log('buzon.recibido', null, ['sitio' => $sitio, 'pais' => $entry->pais]);
        \App\Support\Seguimientos::acuse($entry);

        foreach ($this->supervisors() as $sup) {
            if ($sup->sales_alerts ?? true) {
                $sup->notify(new AvisoBuzon(config("buzon.sitios.{$sitio}.nombre", $sitio), $entry->pais ? config("ventas.paises.{$entry->pais}", $entry->pais) : null));
            }
        }

        return response()->json(['ok' => true], 201);
    }

    /** @return array{nombre: string, dominios: string[]} */
    private function site(string $sitio): array
    {
        $site = config("buzon.sitios.{$sitio}");
        abort_unless(is_array($site) && \App\Support\Modules::exists('ventas'), 404);

        return $site;
    }

    private function tokenOk(string $token, string $sitio): bool
    {
        try {
            $t = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            return false;
        }
        $age = now()->getTimestamp() - (int) ($t['t'] ?? 0);

        return ($t['s'] ?? null) === $sitio && $age >= config('buzon.segundos_minimos') && $age <= 86400;
    }

    /** @return Collection<int, User> */
    private function supervisors(): Collection
    {
        return User::active()->whereNotNull('public_key')->orderBy('id')->get()->filter(fn (User $u) => $u->isSalesSupervisor())->values();
    }

    /** Llaves públicas para las que el navegador del visitante sella el envío. */
    private function recipients(): Collection
    {
        $keys = $this->supervisors()->map(fn (User $u) => ['id' => (string) $u->id, 'public_key' => $u->public_key]);
        if ($keys->isNotEmpty() && ($org = OrganizationKey::current())) {
            $keys->push(['id' => 'org', 'public_key' => $org->public_key]);
        }

        return $keys;
    }
}
