<?php

namespace App\Support;

use App\Mail\SeguimientoCliente;
use App\Models\SalesFollowup;
use App\Models\SalesInbox;
use App\Models\SalesLead;
use App\Models\SalesQuote;
use App\Models\SalesSuppression;
use App\Models\SalesTemplate;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Seguimientos automáticos al cliente (Ventas 1.7.0).
 *
 *  - Acuse de recibo: sale de inmediato cuando llega un prospecto al buzón con el correo como canal.
 *  - Cola diaria: cada día hábil (07:30, con el resumen) se programan los seguimientos que corresponden para la hora
 *    de envío (11:00); el vendedor puede revisarlos, editarlos o cancelarlos antes. Al enviar se vuelve a comprobar
 *    todo (etapa, cotización, pausa, baja, consentimiento), y como máximo sale un correo por prospecto al día.
 */
class Seguimientos
{
    /** Si dos seguimientos corresponden el mismo día, sale el de mayor prioridad. */
    public const PRIORIDAD = ['vencimiento' => 4, 'cotizacion_2' => 3, 'cotizacion_1' => 2, 'reactivacion' => 1];

    public const VARIABLES = ['nombre', 'institucion', 'vendedor', 'vendedor_correo', 'empresa', 'folio', 'total', 'vence', 'sitio'];

    public static function tz(): string
    {
        return (string) config('boveda.zona_horaria', 'America/Santiago');
    }

    /* ───────── textos ───────── */

    /** Reemplaza {variables}; lo que va entre [[ ]] se omite si alguna variable de adentro está vacía. */
    public static function render(string $text, array $vars): string
    {
        $value = fn (string $k) => trim((string) ($vars[$k] ?? ''));
        $text = preg_replace_callback('/\[\[(.*?)\]\]/s', function ($m) use ($value) {
            preg_match_all('/\{(\w+)\}/', $m[1], $found);
            foreach ($found[1] as $k) {
                if ($value($k) === '') {
                    return '';
                }
            }

            return $m[1];
        }, $text);

        return preg_replace_callback('/\{(\w+)\}/', fn ($m) => in_array($m[1], self::VARIABLES, true) ? $value($m[1]) : $m[0], $text);
    }

    public static function money(float $n, ?string $moneda): string
    {
        return match ($moneda) {
            'CLP' => '$'.number_format($n, 0, ',', '.'),
            'USD' => 'US$'.number_format($n, 2, ',', '.'),
            null, '' => number_format($n, 2, ',', '.'),
            default => $moneda.' '.number_format($n, 2, ',', '.'),
        };
    }

    public static function vars(?SalesLead $lead, ?SalesQuote $quote, ?User $vendor, array $extra = []): array
    {
        return $extra + [
            'nombre' => $lead?->saludo_nombre,
            'institucion' => $lead?->saludo_institucion,
            'vendedor' => $vendor?->name,
            'vendedor_correo' => $vendor?->email,
            'empresa' => config('empresa.nombre'),
            'folio' => $quote?->folio,
            'total' => $quote ? self::money((float) $quote->total, $quote->moneda) : null,
            'vence' => $quote?->valida_hasta?->format('d-m-Y'),
            'sitio' => null,
        ];
    }

    /** Ejemplo para "Enviarme una prueba". */
    public static function sampleVars(User $me): array
    {
        return [
            'nombre' => 'Marta', 'institucion' => 'Colegio Los Andes', 'vendedor' => $me->name, 'vendedor_correo' => $me->email,
            'empresa' => config('empresa.nombre'), 'folio' => config('ventas.cotizacion.prefijo', 'COT').'-'.now()->format('Y').'-0001',
            'total' => self::money(2500000, 'CLP'), 'vence' => now(self::tz())->addDays(20)->format('d-m-Y'), 'sitio' => 'Sitio web',
        ];
    }

    public static function remitente(?User $vendor): string
    {
        $empresa = (string) config('empresa.nombre');

        return $vendor ? "{$vendor->name} | {$empresa}" : $empresa;
    }

    public static function mask(?string $correo): string
    {
        if (! $correo || ! str_contains($correo, '@')) {
            return '';
        }
        [$u, $d] = explode('@', $correo, 2);

        return mb_substr($u, 0, 1).str_repeat('•', max(2, min(6, mb_strlen($u) - 1))).'@'.$d;
    }

    public static function bajaUrl(string $correo, ?string $leadUuid = null): string
    {
        return URL::signedRoute('ventas.baja', array_filter(['h' => SalesSuppression::huella($correo), 'p' => $leadUuid]));
    }

    /** Correo del prospecto si su canal elegido es el correo. */
    public static function correo(SalesLead $lead): ?string
    {
        return $lead->contacto_canal === 'correo' && $lead->contacto_dato ? $lead->contacto_dato : null;
    }

    /* ───────── calendario ───────── */

    public static function esHabil(Carbon $local): bool
    {
        return in_array($local->dayOfWeekIso, config('ventas.seguimientos.dias', [1, 2, 3, 4, 5]), true);
    }

    public static function enVentana(?Carbon $now = null): bool
    {
        $local = ($now ?? now())->copy()->timezone(self::tz());

        return self::esHabil($local) && $local->hour >= (int) config('ventas.seguimientos.desde', 9) && $local->hour < (int) config('ventas.seguimientos.hasta', 18);
    }

    /** Próximo día hábil (desde mañana) a la hora de envío, en UTC. */
    public static function proximoDia(Carbon $now): Carbon
    {
        $local = $now->copy()->timezone(self::tz())->addDay()->startOfDay();
        while (! self::esHabil($local)) {
            $local->addDay();
        }

        return $local->setTime((int) config('ventas.seguimientos.hora', 11), 0)->utc();
    }

    /** Hora de envío de la cola que se arma ahora: hoy a la hora fijada (con al menos 2 horas para revisarla). */
    public static function horaDeEnvio(Carbon $now): Carbon
    {
        $local = $now->copy()->timezone(self::tz());
        if (! self::esHabil($local)) {
            return self::proximoDia($now);
        }
        $at = $local->copy()->setTime((int) config('ventas.seguimientos.hora', 11), 0);
        $min = $local->copy()->addHours(2)->startOfHour();
        if ($min->gt($at)) {
            $at = $min;
        }

        return $at->hour >= (int) config('ventas.seguimientos.hasta', 18) ? self::proximoDia($now) : $at->utc();
    }

    /* ───────── planificación ───────── */

    /** Arma la cola del día (una vez por día hábil). Devuelve cuántos seguimientos programó. */
    public static function planificar(?Carbon $now = null, bool $forzar = false): int
    {
        $now ??= now();
        $local = $now->copy()->timezone(self::tz());
        if (! self::esHabil($local) || $local->hour < 6) {
            return 0;
        }
        if (! $forzar && ! Cache::add('ventas.seguimientos.plan.'.$local->format('Y-m-d'), true, now()->addHours(36))) {
            return 0;
        }

        $activos = array_values(array_filter(array_keys(self::PRIORIDAD), fn ($t) => SalesTemplate::activo($t)));
        if (! $activos) {
            return 0;
        }
        $hoy = $local->copy()->startOfDay();
        $envio = self::horaDeEnvio($now);
        $owners = [];
        $created = 0;

        $leads = SalesLead::where('contacto_canal', 'correo')->where('seguimiento_pausado', false)
            ->with(['list:id,owner_id,kind', 'quotes'])->get();
        foreach ($leads as $lead) {
            $ownerId = $lead->list?->owner_id;
            $owner = $owners[$ownerId] ??= User::find($ownerId);
            if (! $owner || ! $owner->isActive() || ! $owner->hasModule('ventas') || ! ($correo = self::correo($lead)) || SalesSuppression::bloqueado($correo)) {
                continue;
            }
            // como máximo un correo al día por prospecto
            if (SalesFollowup::where('sales_lead_id', $lead->id)->where(fn ($q) => $q->where('estado', 'pendiente')
                ->orWhere(fn ($q) => $q->where('estado', 'enviado')->where('enviado_at', '>=', $hoy->copy()->utc())))->exists()) {
                continue;
            }
            $cand = self::candidatos($lead, $activos, $now, $hoy);
            if (! $cand) {
                continue;
            }
            usort($cand, fn ($a, $b) => self::PRIORIDAD[$b[0]] <=> self::PRIORIDAD[$a[0]]);
            [$tipo, $quote] = $cand[0];
            SalesFollowup::create([
                'uuid' => (string) Str::uuid(), 'sales_lead_id' => $lead->id, 'sales_quote_id' => $quote?->id,
                'tipo' => $tipo, 'programado_para' => $envio, 'estado' => 'pendiente',
            ]);
            $created++;
        }
        if ($created) {
            Audit::log('ventas.seguimientos_programados', null, ['cantidad' => $created]);
        }

        return $created;
    }

    /** @return array<int, array{0: string, 1: ?SalesQuote}> */
    private static function candidatos(SalesLead $lead, array $activos, Carbon $now, Carbon $hoyLocal): array
    {
        $out = [];
        $hecho = fn (string $tipo, ?int $quoteId) => SalesFollowup::where('sales_lead_id', $lead->id)->where('tipo', $tipo)
            ->when($quoteId, fn ($q) => $q->where('sales_quote_id', $quoteId))->exists();
        $tipos = config('ventas.seguimientos.tipos');
        $abierto = ! SalesLead::etapaCerrada($lead->etapa);

        if ($abierto) {
            foreach ($lead->quotes->where('estado', 'enviada') as $q) {
                if (! $q->enviada_at) {
                    continue;
                }
                $vence = $q->valida_hasta ? Carbon::parse($q->valida_hasta->format('Y-m-d'), self::tz()) : null;
                if (in_array('vencimiento', $activos, true) && $vence && $vence->gt($hoyLocal)
                    && $vence->lte($hoyLocal->copy()->addDays((int) $tipos['vencimiento']['dias'])) && ! $hecho('vencimiento', $q->id)) {
                    $out[] = ['vencimiento', $q];
                    continue;
                }
                if ($hecho('vencimiento', $q->id)) {
                    continue;   // ya se le recordó el vencimiento: no insistir con la misma cotización
                }
                // días calendario desde que se marcó como enviada (en hora de Chile)
                $dias = (int) round(Carbon::parse($q->enviada_at->copy()->timezone(self::tz())->format('Y-m-d'), self::tz())->diffInDays($hoyLocal));
                if (in_array('cotizacion_2', $activos, true) && $dias >= (int) $tipos['cotizacion_2']['dias'] && ! $hecho('cotizacion_2', $q->id)) {
                    $out[] = ['cotizacion_2', $q];
                } elseif (in_array('cotizacion_1', $activos, true) && $dias >= (int) $tipos['cotizacion_1']['dias']
                    && (! in_array('cotizacion_2', $activos, true) || $dias < (int) $tipos['cotizacion_2']['dias'])
                    && ! $hecho('cotizacion_1', $q->id) && ! $hecho('cotizacion_2', $q->id)) {
                    $out[] = ['cotizacion_1', $q];
                }
            }
        }

        if (in_array('reactivacion', $activos, true) && $lead->consentimiento_at) {
            $r = $tipos['reactivacion'];
            $reciente = SalesFollowup::where('sales_lead_id', $lead->id)->where('tipo', 'reactivacion')
                ->where('created_at', '>=', $now->copy()->subDays((int) $r['repetir_dias']))->exists();
            $enCurso = $lead->quotes->whereIn('estado', ['borrador', 'por_aprobar', 'lista', 'enviada'])->isNotEmpty();
            if (! $reciente && ! $enCurso) {
                $ultimo = collect([$lead->ultimo_contacto_at, $lead->updated_at, $lead->created_at])->filter()->max();
                $inactivo = $abierto && $ultimo && $ultimo->lte($now->copy()->subDays((int) $r['dias_inactivo']));
                $perdido = $lead->etapa === 'perdido' && $lead->cerrado_at && $lead->cerrado_at->lte($now->copy()->subDays((int) $r['dias_perdido']));
                if ($inactivo || $perdido) {
                    $out[] = ['reactivacion', null];
                }
            }
        }

        return $out;
    }

    /* ───────── envío ───────── */

    /** Motivo por el que ya no corresponde enviar, o null si se puede. */
    public static function validar(SalesFollowup $f): ?string
    {
        $lead = $f->lead;
        if (! $lead) {
            return 'El prospecto ya no existe.';
        }
        $tipo = config("ventas.seguimientos.tipos.{$f->tipo}");
        if (! $tipo || ! SalesTemplate::activo($f->tipo)) {
            return 'Este tipo de seguimiento está desactivado.';
        }
        $correo = self::correo($lead);
        if (! $correo) {
            return 'El prospecto ya no tiene el correo como canal de contacto.';
        }
        if (SalesSuppression::bloqueado($correo)) {
            return 'La persona se dio de baja.';
        }
        if ($lead->seguimiento_pausado) {
            return 'Los seguimientos de este prospecto están pausados.';
        }
        if (! empty($tipo['consentimiento']) && ! $lead->consentimiento_at) {
            return 'Falta el consentimiento del cliente.';
        }
        $owner = User::find($lead->list?->owner_id);
        if (! $owner || ! $owner->isActive() || ! $owner->hasModule('ventas')) {
            return 'La persona a cargo no está activa en Ventas.';
        }
        if ($f->tipo === 'reactivacion') {
            return $lead->updated_at && $f->created_at && $lead->updated_at->gt($f->created_at) ? 'El prospecto tuvo movimiento después de programarlo.' : null;
        }
        if (SalesLead::etapaCerrada($lead->etapa)) {
            return 'El prospecto ya está cerrado.';
        }
        $q = $f->quote;
        if (! $q || $q->estado !== 'enviada') {
            return 'La cotización ya no está en estado Enviada.';
        }
        if ($f->tipo === 'vencimiento' && $q->valida_hasta && $q->valida_hasta->format('Y-m-d') < now(self::tz())->format('Y-m-d')) {
            return 'La cotización ya venció.';
        }

        return null;
    }

    /** Asunto y cuerpo finales (con lo que haya editado el vendedor). */
    public static function contenido(SalesFollowup $f): array
    {
        $lead = $f->lead;
        $owner = User::find($lead?->list?->owner_id);
        $t = SalesTemplate::resolve($f->tipo, $owner?->id);
        $vars = self::vars($lead, $f->quote, $owner);

        return [
            'asunto' => $f->asunto ?? self::render($t['asunto'], $vars),
            'cuerpo' => $f->cuerpo ?? self::render($t['cuerpo'], $vars),
            'owner' => $owner,
        ];
    }

    public static function enviar(SalesFollowup $f, ?User $actor = null): bool
    {
        $c = self::contenido($f);
        $lead = $f->lead;
        $correo = self::correo($lead);
        try {
            Mail::to($correo)->send(new SeguimientoCliente(
                $c['asunto'], $c['cuerpo'], self::remitente($c['owner']), $c['owner']?->email, $c['owner']?->name, self::bajaUrl($correo, $lead->uuid),
            ));
        } catch (\Throwable $e) {
            Log::warning('Seguimiento no enviado', ['seguimiento' => $f->uuid, 'error' => class_basename($e)]);
            $f->forceFill(['estado' => 'error', 'motivo' => 'El servidor de correo rechazó el envío. Se puede reintentar con "Enviar ahora".'])->save();

            return false;
        }
        $f->forceFill(['estado' => 'enviado', 'enviado_at' => now(), 'motivo' => null])->save();
        Audit::log('ventas.seguimiento_enviado', $c['owner'], array_filter(['prospecto' => $lead->uuid, 'tipo' => $f->tipo, 'folio' => $f->quote?->folio]), $actor);

        return true;
    }

    /** Envía lo que ya está a la hora, dentro del horario hábil. */
    public static function procesar(?Carbon $now = null): array
    {
        $now ??= now();
        $res = ['enviados' => 0, 'omitidos' => 0, 'errores' => 0, 'postergados' => 0];
        if (! self::enVentana($now)) {
            return $res;
        }
        $hoy = $now->copy()->timezone(self::tz())->startOfDay()->utc();
        $due = SalesFollowup::where('estado', 'pendiente')->where('programado_para', '<=', $now)
            ->orderBy('programado_para')->limit((int) config('ventas.seguimientos.por_pasada', 40))->with(['lead.list', 'quote'])->get();
        foreach ($due as $f) {
            if (SalesFollowup::where('sales_lead_id', $f->sales_lead_id)->where('estado', 'enviado')->where('enviado_at', '>=', $hoy)->exists()) {
                $f->forceFill(['programado_para' => self::proximoDia($now)])->save();
                $res['postergados']++;

                continue;
            }
            if ($motivo = self::validar($f)) {
                $f->forceFill(['estado' => 'omitido', 'motivo' => $motivo])->save();
                $res['omitidos']++;

                continue;
            }
            self::enviar($f) ? $res['enviados']++ : $res['errores']++;
        }

        return $res;
    }

    /* ───────── acuse de recibo y baja ───────── */

    /** Acuse inmediato de una entrada del buzón (si está activo y la persona eligió el correo). */
    public static function acuse(SalesInbox $entry, ?string $nombre = null): bool
    {
        if ($entry->contacto_canal !== 'correo' || ! $entry->contacto_dato || ! SalesTemplate::activo('acuse') || SalesSuppression::bloqueado($entry->contacto_dato)) {
            return false;
        }
        $t = SalesTemplate::resolve('acuse', null);
        $primer = trim((string) strtok(trim((string) $nombre), ' '));
        $vars = self::vars(null, null, null, ['nombre' => $primer !== '' ? mb_convert_case($primer, MB_CASE_TITLE) : null, 'sitio' => config("buzon.sitios.{$entry->sitio}.nombre")]);
        [$replyTo, $replyName] = self::responderAcuse();
        Mail::to($entry->contacto_dato)->queue(new SeguimientoCliente(
            self::render($t['asunto'], $vars), self::render($t['cuerpo'], $vars), self::remitente(null), $replyTo, $replyName, self::bajaUrl($entry->contacto_dato),
        ));
        $entry->forceFill(['acuse_at' => now()])->save();
        Audit::log('ventas.acuse', null, ['sitio' => $entry->sitio]);

        return true;
    }

    /** @return array{0: ?string, 1: ?string} */
    public static function responderAcuse(): array
    {
        if ($c = config('ventas.seguimientos.responder_acuse')) {
            return [$c, (string) config('empresa.nombre')];
        }
        $sup = User::active()->orderBy('id')->get()->first(fn (User $u) => $u->isSalesSupervisor());

        return [$sup?->email, $sup?->name];
    }

    /** La persona pidió no recibir más correos: se guarda la huella y, si se sabe de qué prospecto es, se marca. */
    public static function baja(string $huella, ?string $leadUuid): ?SalesLead
    {
        SalesSuppression::firstOrCreate(['huella' => $huella], ['origen' => 'enlace']);
        $lead = $leadUuid ? SalesLead::where('uuid', $leadUuid)->with('list')->first() : null;
        if ($lead && $lead->contacto_dato && hash_equals(SalesSuppression::huella($lead->contacto_dato), $huella)) {
            $lead->forceFill(['contacto_canal' => 'no_contactar', 'contacto_dato' => null, 'consentimiento_at' => null, 'consentimiento_version' => null,
                'saludo_nombre' => null, 'saludo_institucion' => null])->save();
            SalesFollowup::where('sales_lead_id', $lead->id)->where('estado', 'pendiente')->update(['estado' => 'cancelado', 'motivo' => 'La persona se dio de baja.', 'updated_at' => now()]);
            Audit::log('ventas.baja', null, ['prospecto' => $lead->uuid]);

            return $lead;
        }
        Audit::log('ventas.baja', null, []);

        return null;
    }
}
