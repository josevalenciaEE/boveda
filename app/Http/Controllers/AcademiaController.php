<?php

namespace App\Http\Controllers;

use App\Models\AcademiaInbox;
use App\Models\OrganizationKey;
use App\Models\User;
use App\Support\Audit;
use App\Support\BuzonCrypto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Integración con la Academia Efecto Educativo (config/academia.php).
 *
 * La Academia entrega por webhook los cambios de sus cuentas (llave de conexión: Authorization: Bearer …). Cada
 * cambio se CIFRA AL RECIBIRLO con una llave AES sellada para la responsable y la llave de la organización
 * (RSA-OAEP, mismo esquema que el buzón): la versión legible no se guarda. El navegador de la responsable lo
 * incorpora después a las bases «Academia · …» (resources/js/data/academia.js) y avisa para borrarlo de aquí.
 *
 * Cuerpo de /api/academia: { items: [{ clave, tipo, eliminado?, valores?, actualizado? }] }
 *   tipo: docentes | cursos | logros | colegios · clave: identificador estable en la Academia (p. ej. "docente:12")
 */
class AcademiaController extends Controller
{
    public const TIPOS = ['docentes', 'cursos', 'logros', 'colegios'];

    private const MAX_ITEM = 8000;

    /** «Probar conexión» desde el Gestor de la Academia: confirma la llave sin crear nada. */
    public function ping(Request $request): JsonResponse
    {
        $this->authorizeToken($request);
        $resp = $this->responsable();

        return response()->json([
            'ok' => true,
            'empresa' => config('empresa.nombre'),
            'responsable' => (bool) $resp,
            'pendientes' => AcademiaInbox::count(),
        ]);
    }

    public function receive(Request $request): JsonResponse
    {
        $this->authorizeToken($request);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.config('academia.lote_max')],
            'items.*.clave' => ['required', 'string', 'max:120', 'regex:/^[a-z]+:[A-Za-z0-9:._@-]+$/'],
            'items.*.tipo' => ['required', Rule::in(self::TIPOS)],
            'items.*.eliminado' => ['nullable', 'boolean'],
            'items.*.valores' => ['nullable', 'array', 'max:60'],
            'items.*.actualizado' => ['nullable', 'string', 'max:30'],
        ]);
        foreach ($data['items'] as $i => $it) {
            abort_if(empty($it['eliminado']) && empty($it['valores']), 422, "El cambio {$i} no trae valores ni es una eliminación.");
            foreach ($it['valores'] ?? [] as $k => $v) {
                abort_unless(is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,40}$/', $k) && (is_scalar($v) || $v === null), 422, "Valor no válido en el cambio {$i}.");
            }
            abort_if(strlen((string) json_encode($it)) > self::MAX_ITEM, 422, "El cambio {$i} es demasiado grande.");
        }

        $keys = $this->recipients();
        abort_if($keys === [], 503, 'La Bóveda no tiene una responsable activa para la Academia (php artisan academia:conexion).');

        // Una llave AES por envío, sellada una vez para cada destinatario; cada cambio va en su propio sobre,
        // ligado a su uuid (AAD), así no se puede mover el contenido de un cambio a otro.
        $aes = BuzonCrypto::newKey();
        $llaves = [];
        foreach ($keys as $id => $pub) {
            $llaves[$id] = BuzonCrypto::seal($pub, $aes);
        }
        $eliminaciones = 0;
        DB::transaction(function () use ($data, $aes, $llaves, &$eliminaciones) {
            // Si ya esperaba una versión anterior del mismo registro, se reemplaza (solo vale la más reciente).
            AcademiaInbox::whereIn('clave', array_column($data['items'], 'clave'))->delete();
            $now = now();
            $filas = [];
            foreach ($data['items'] as $it) {
                $uuid = (string) Str::uuid();
                $eliminaciones += empty($it['eliminado']) ? 0 : 1;
                $payload = [
                    'clave' => $it['clave'], 'tipo' => $it['tipo'], 'eliminado' => ! empty($it['eliminado']),
                    'valores' => empty($it['eliminado']) ? array_map(fn ($v) => $v === null ? '' : (string) $v, $it['valores'] ?? []) : null,
                    'actualizado' => $it['actualizado'] ?? null,
                ];
                $filas[$it['clave']] = [
                    'uuid' => $uuid, 'clave' => $it['clave'], 'tipo' => $it['tipo'],
                    'ciphertext' => BuzonCrypto::envelope($aes, json_encode($payload, JSON_UNESCAPED_UNICODE), "academia:{$uuid}"),
                    'llaves' => json_encode($llaves), 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            foreach (array_chunk(array_values($filas), 100) as $chunk) {
                AcademiaInbox::insert($chunk);
            }
        });
        unset($aes);
        $n = count($data['items']);
        Audit::log('academia.recibido', null, ['cambios' => $n, 'eliminaciones' => $eliminaciones]);

        return response()->json(['ok' => true, 'recibidos' => $n], 201);
    }

    /** Para el navegador de la responsable: cambios con su llave sellada (o de la organización, si custodia esa llave). */
    public function pending(Request $request): JsonResponse
    {
        $user = $this->mustBeResponsable($request);
        $total = AcademiaInbox::count();
        $sinLlave = 0;
        $items = AcademiaInbox::orderBy('id')->limit(1000)->get()->map(function (AcademiaInbox $e) use ($user, &$sinLlave) {
            $llave = $e->llaves[(string) $user->id] ?? null;
            if (! $llave) {
                $sinLlave++;

                return null;
            }

            return ['uuid' => $e->uuid, 'tipo' => $e->tipo, 'ciphertext' => $e->ciphertext, 'llave' => $llave];
        })->filter()->values();

        return response()->json(['items' => $items, 'total' => $total, 'sin_llave' => $sinLlave])->header('Cache-Control', 'no-store');
    }

    /** El navegador ya guardó los cambios en las bases: se borran de aquí. */
    public function processed(Request $request): JsonResponse
    {
        $user = $this->mustBeResponsable($request);
        $data = $request->validate([
            'uuids' => ['required', 'array', 'min:1', 'max:1000'],
            'uuids.*' => ['required', 'uuid'],
            'creados' => ['nullable', 'integer', 'min:0'],
            'actualizados' => ['nullable', 'integer', 'min:0'],
            'eliminados' => ['nullable', 'integer', 'min:0'],
        ]);
        $n = AcademiaInbox::whereIn('uuid', $data['uuids'])->delete();
        Audit::log('academia.incorporado', $user, ['cambios' => $n, 'creados' => $data['creados'] ?? 0, 'actualizados' => $data['actualizados'] ?? 0, 'eliminados' => $data['eliminados'] ?? 0]);

        return response()->json(['ok' => true, 'borrados' => $n, 'quedan' => AcademiaInbox::count()]);
    }

    /* ───────── apoyo ───────── */

    public static function responsable(): ?User
    {
        $email = config('academia.responsable');
        if (! $email) {
            return null;
        }
        // el correo se guarda cifrado: se busca por su huella (EmailIndex), no por la columna email
        $u = User::findByEmail($email);

        return $u && $u->isActive() && $u->public_key && $u->hasModule('listas') ? $u : null;
    }

    private function mustBeResponsable(Request $request): User
    {
        $r = self::responsable();
        abort_unless($r && $r->id === $request->user()->id, 403, 'Solo la responsable de la integración con la Academia recibe estos datos.');

        return $r;
    }

    private function authorizeToken(Request $request): void
    {
        $hash = config('academia.token');
        $token = (string) $request->bearerToken();
        abort_unless(strlen($hash) === 64 && $token !== '' && hash_equals($hash, hash('sha256', $token)), 401, 'Llave de conexión de la Academia no válida.');
    }

    /** @return array<string, string> id => llave pública (SPKI base64) */
    private function recipients(): array
    {
        $r = self::responsable();
        if (! $r) {
            return [];
        }
        $keys = [(string) $r->id => $r->public_key];
        if ($org = OrganizationKey::current()) {
            $keys['org'] = $org->public_key;
        }

        return $keys;
    }
}
