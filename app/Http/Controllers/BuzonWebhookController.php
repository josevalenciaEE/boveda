<?php

namespace App\Http\Controllers;

use App\Models\OrganizationKey;
use App\Models\SalesInbox;
use App\Models\User;
use App\Notifications\AvisoBuzon;
use App\Support\Audit;
use App\Support\BuzonCrypto;
use App\Support\BuzonMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Buzón por webhook (opción B): formularios propios de un sitio (WPForms con el plugin "Bóveda – Buzón", u otro
 * sistema que pueda enviar un POST) entregan cada envío aquí. A diferencia del formulario incrustado, los datos
 * llegan legibles (desde el servidor del sitio) y se cifran AL RECIBIRLOS para los supervisores y la organización;
 * la versión legible no se guarda. Autenticación: llave de conexión por sitio (Authorization: Bearer …).
 *
 * Cuerpo: { uuid?, formulario?, pagina?, campos: [{ etiqueta, tipo, valor }] }
 */
class BuzonWebhookController extends Controller
{
    /** Para el botón "Probar conexión" del plugin: confirma la llave sin crear nada. */
    public function ping(Request $request, string $sitio): JsonResponse
    {
        $this->authorizeSite($request, $sitio);

        return response()->json(['ok' => true, 'sitio' => config("buzon.sitios.{$sitio}.nombre"), 'supervisores' => $this->supervisors()->count()]);
    }

    public function receive(Request $request, string $sitio): JsonResponse
    {
        $this->authorizeSite($request, $sitio);
        $data = $request->validate([
            'uuid' => ['nullable', 'uuid'],
            'formulario' => ['nullable', 'string', 'max:160'],
            'pagina' => ['nullable', 'string', 'max:500'],
            'campos' => ['required', 'array', 'min:1', 'max:60'],
            'campos.*.etiqueta' => ['nullable', 'string', 'max:300'],
            'campos.*.tipo' => ['nullable', 'string', 'max:40'],
            'campos.*.valor' => ['nullable'],
        ]);
        $uuid = $data['uuid'] ?? (string) Str::uuid();
        if (SalesInbox::where('uuid', $uuid)->exists()) {
            return response()->json(['ok' => true, 'duplicado' => true]);   // reintento del sitio: ya llegó
        }

        $d = BuzonMapper::map($data['campos']);
        abort_if($d['nombre'] === '' && $d['correo'] === '' && $d['whatsapp'] === '', 422, 'El envío no trae nombre, correo ni teléfono.');
        if ($d['correo'] !== '' && ! filter_var($d['correo'], FILTER_VALIDATE_EMAIL)) {
            $d['mensaje'] = trim($d['mensaje']."\nCorreo escrito: ".$d['correo']);
            $d['correo'] = '';
            $d['canal'] = $d['canal'] === 'correo' ? ($d['whatsapp'] !== '' ? 'whatsapp' : '') : $d['canal'];
        }

        $keys = $this->recipients();
        abort_if($keys === [], 503, 'No hay supervisores de Ventas para recibir prospectos.');
        $paisCode = BuzonMapper::pais($d['pais']);
        $payload = [
            'nombre' => $d['nombre'], 'institucion' => $d['institucion'], 'cargo' => $d['cargo'], 'correo' => $d['correo'],
            'whatsapp' => $d['whatsapp'], 'interes' => $d['interes'], 'mensaje' => $d['mensaje'],
            'pais' => $paisCode ?? ($d['pais'] !== '' ? 'XX' : ''), 'pais_texto' => $d['pais'], 'canal' => $d['canal'],
            'pagina' => $data['pagina'] ?? '', 'formulario' => $data['formulario'] ?? '',
        ];

        // cifrado al recibir: llave AES nueva, sellada para cada supervisor y la organización (RSA-OAEP SHA-256)
        $aes = BuzonCrypto::newKey();
        $llaves = [];
        foreach ($keys as $id => $pub) {
            $llaves[$id] = BuzonCrypto::seal($pub, $aes);
        }
        $dato = $d['canal'] === 'correo' ? mb_strtolower($d['correo']) : ($d['canal'] ? $d['whatsapp'] : null);
        $entry = SalesInbox::create([
            'uuid' => $uuid,
            'sitio' => $sitio,
            'ciphertext' => BuzonCrypto::envelope($aes, json_encode($payload, JSON_UNESCAPED_UNICODE), "inbox:{$uuid}"),
            'llaves' => $llaves,
            'pais' => $paisCode,
            'contacto_canal' => $d['canal'] ?: null,
            'contacto_dato' => $dato ?: null,
            // sin casilla de aceptación en el formulario no hay consentimiento para seguimientos automáticos
            'consentimiento_at' => $d['consentimiento'] ? now() : null,
            'consentimiento_version' => $d['consentimiento'] ? config('ventas.consentimiento_version') : null,
        ]);
        unset($aes);
        $nombre = $d['nombre'];
        unset($payload, $d);

        Audit::log('buzon.recibido', null, ['sitio' => $sitio, 'pais' => $paisCode, 'origen' => 'webhook']);
        \App\Support\Seguimientos::acuse($entry, $nombre);
        unset($nombre);
        $sitioNombre = config("buzon.sitios.{$sitio}.nombre", $sitio);
        foreach ($this->supervisors() as $sup) {
            if ($sup->sales_alerts ?? true) {
                $sup->notify(new AvisoBuzon($sitioNombre, $paisCode ? config("ventas.paises.{$paisCode}") : null));
            }
        }

        return response()->json(['ok' => true], 201);
    }

    private function authorizeSite(Request $request, string $sitio): void
    {
        abort_unless(is_array(config("buzon.sitios.{$sitio}")) && \App\Support\Modules::exists('ventas'), 404);
        $hash = config("buzon.tokens.{$sitio}");
        $token = (string) $request->bearerToken();
        abort_unless($hash && $token !== '' && hash_equals($hash, hash('sha256', $token)), 401, 'Llave de conexión no válida para este sitio.');
    }

    private function supervisors()
    {
        return User::active()->whereNotNull('public_key')->orderBy('id')->get()->filter(fn (User $u) => $u->isSalesSupervisor())->values();
    }

    /** @return array<string, string> id => llave pública (SPKI base64) */
    private function recipients(): array
    {
        $keys = $this->supervisors()->mapWithKeys(fn (User $u) => [(string) $u->id => $u->public_key])->all();
        if ($keys && ($org = OrganizationKey::current())) {
            $keys['org'] = $org->public_key;
        }

        return $keys;
    }
}
