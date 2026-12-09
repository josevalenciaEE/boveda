<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\OrganizationKey;
use App\Models\User;
use App\Support\AuditEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Detecta patrones de ataque y riesgos de configuración a partir de la bitácora.
 * Cada alerta propone registrar un incidente (Ley 21.719: todo incidente se evalúa y se registra).
 */
class SecurityMonitor
{
    /** Umbrales (ajustables) */
    public const IP_FAILS_PER_HOUR = 10;
    public const ACCOUNT_FAILS_PER_DAY = 5;
    public const DENIED_PER_DAY = 3;
    public const INVALID_LINKS_PER_DAY = 5;
    public const CSRF_PER_DAY = 10;

    /** Conteos de eventos de seguridad en una ventana. */
    public function counts(Carbon $since): array
    {
        $rows = AuditLog::query()
            ->whereIn('event', AuditEvents::ofCategory('seguridad'))
            ->where('created_at', '>=', $since)
            ->selectRaw('event, COUNT(*) as n')
            ->groupBy('event')
            ->pluck('n', 'event');

        return collect(AuditEvents::ofCategory('seguridad'))->mapWithKeys(fn ($e) => [$e => (int) ($rows[$e] ?? 0)])->all();
    }

    /** @return array<int, array{key:string, severity:string, title:string, detail:string, action:string}> */
    public function alerts(): array
    {
        $alerts = [];
        $hour = now()->subHour();
        $day = now()->subDay();

        // 1. Fuerza bruta desde una IP
        $byIp = AuditLog::where('event', 'login.fallido')->where('created_at', '>=', $hour)
            ->whereNotNull('ip_address')->selectRaw('ip_address, COUNT(*) as n')->groupBy('ip_address')
            ->havingRaw('COUNT(*) >= ?', [self::IP_FAILS_PER_HOUR])->get();
        foreach ($byIp as $row) {
            $alerts[] = $this->alert('fuerza-bruta-'.$row->ip_address, 'alta',
                "Posible ataque de fuerza bruta desde {$row->ip_address}",
                "{$row->n} intentos de acceso fallidos en la última hora desde la misma dirección IP.",
                'Revisa si la IP pertenece a la empresa. Si no, bloquéala en el firewall de Hostinger (hPanel → Seguridad).');
        }

        // 2. Cuentas atacadas
        $byUser = AuditLog::where('event', 'login.fallido')->where('created_at', '>=', $day)->whereNotNull('user_id')
            ->selectRaw('user_id, MAX(user_label) as who, COUNT(*) as n')->groupBy('user_id')
            ->havingRaw('COUNT(*) >= ?', [self::ACCOUNT_FAILS_PER_DAY])->get();
        foreach ($byUser as $row) {
            $alerts[] = $this->alert('cuenta-atacada-'.$row->user_id, 'media',
                "Intentos repetidos contra la cuenta de {$this->name($row->who)}",
                "{$row->n} intentos fallidos en las últimas 24 horas.",
                'Confirma con la persona si fue ella. Si no, pídele cambiar su contraseña maestra.');
        }

        // 3. Contraseña correcta pero 2FA fallido: la contraseña podría estar comprometida
        $twoFa = AuditLog::where('event', 'login.fallido')->where('created_at', '>=', $day)->whereNotNull('user_id')
            ->where('meta', 'like', '%2fa%') // compatible con JSON de MySQL/MariaDB y SQLite
            ->selectRaw('user_id, MAX(user_label) as who, COUNT(*) as n')->groupBy('user_id')
            ->havingRaw('COUNT(*) >= 2')->get();
        foreach ($twoFa as $row) {
            $alerts[] = $this->alert('2fa-'.$row->user_id, 'alta',
                "La contraseña de {$this->name($row->who)} podría estar comprometida",
                "Se ingresó su contraseña maestra correcta, pero falló el código de Google Authenticator {$row->n} veces en 24 horas.",
                'Contacta a la persona de inmediato y pídele cambiar su contraseña maestra desde Mi perfil.');
        }

        // 4. Recuperación con 2FA fallido
        $rec = AuditLog::where('event', 'recuperacion.2fa_fallido')->where('created_at', '>=', $day)->count();
        if ($rec >= 2) {
            $alerts[] = $this->alert('recuperacion-2fa', 'alta', 'Intentos de recuperación de cuenta con código incorrecto',
                "{$rec} intentos en 24 horas. Alguien con acceso a un correo podría estar intentando tomar una cuenta.",
                'Revisa la bitácora filtrando por “Código 2FA incorrecto en recuperación”.');
        }

        // 5. Accesos denegados (posible escalamiento de privilegios)
        $denied = AuditLog::where('event', 'acceso.denegado')->where('created_at', '>=', $day)
            ->selectRaw('COALESCE(user_label, ip_address) as who, COUNT(*) as n')->groupByRaw('COALESCE(user_label, ip_address)')
            ->havingRaw('COUNT(*) >= ?', [self::DENIED_PER_DAY])->get();
        foreach ($denied as $row) {
            $alerts[] = $this->alert('denegado-'.md5((string) $row->who), 'alta',
                "Accesos denegados repetidos: {$this->name($row->who)}",
                "{$row->n} intentos de entrar a recursos sin permiso en 24 horas.",
                'Verifica si se trata de un error de navegación o de un intento de acceder a datos ajenos.');
        }

        // 6. Enlaces inválidos y tokens de seguridad
        $links = AuditLog::where('event', 'enlace.invalido')->where('created_at', '>=', $day)->count();
        if ($links >= self::INVALID_LINKS_PER_DAY) {
            $alerts[] = $this->alert('enlaces', 'media', 'Uso frecuente de enlaces inválidos',
                "{$links} enlaces de invitación o recuperación inválidos en 24 horas: podría ser un intento de adivinarlos.",
                'Revisa las IP de origen en la bitácora.');
        }
        $csrf = AuditLog::where('event', 'csrf.invalido')->where('created_at', '>=', $day)->count();
        if ($csrf >= self::CSRF_PER_DAY) {
            $alerts[] = $this->alert('csrf', 'media', 'Solicitudes con token de seguridad inválido',
                "{$csrf} en 24 horas. Puede deberse a sesiones vencidas o a intentos de falsificar solicitudes.",
                'Revisa las IP de origen en la bitácora.');
        }
        $limits = AuditLog::where('event', 'limite.excedido')->where('created_at', '>=', $day)->count();
        if ($limits > 0) {
            $alerts[] = $this->alert('limites', $limits >= 10 ? 'alta' : 'media', 'Se superaron límites de solicitudes',
                "{$limits} veces en 24 horas. Suele indicar automatización o ataque.",
                'Revisa las IP de origen en la bitácora.');
        }

        // 7. Solicitudes de recuperación asistida pendientes
        $help = AuditLog::where('event', 'recuperacion.ayuda_solicitada')->where('created_at', '>=', now()->subDays(7))->count();
        if ($help > 0) {
            $alerts[] = $this->alert('ayuda', 'media', "{$help} solicitud(es) de recuperación asistida en los últimos 7 días",
                'Antes de restaurar un acceso, confirma la identidad de la persona por un canal distinto al correo.',
                'Contacta a las personas que lo solicitaron.');
        }

        // 8. Riesgos de configuración
        if (app()->environment('production') && config('app.debug')) {
            $alerts[] = $this->alert('debug', 'critica', 'El modo depuración está activo en producción',
                'APP_DEBUG=true puede mostrar información interna del servidor ante un error.',
                'Pon APP_DEBUG=false en el archivo .env y ejecuta php artisan config:cache.');
        }
        if (app()->environment('production') && config('mail.default') === 'log') {
            $alerts[] = $this->alert('correo', 'alta', 'Los correos no se están enviando',
                'El correo está en modo "log": las alertas de seguridad e invitaciones no llegan a las personas.',
                'Configura el SMTP con php artisan empresa:configurar.');
        }
        if (User::active()->where('is_admin', true)->count() < 2) {
            $alerts[] = $this->alert('un-admin', 'media', 'Hay un solo administrador activo',
                'Si esa persona pierde su acceso, nadie podrá gestionar cuentas.',
                'Asigna el rol de administrador a una segunda persona de confianza.');
        }
        $org = OrganizationKey::current();
        if ($org && $org->holders()->count() < 2) {
            $alerts[] = $this->alert('custodia', 'media', 'La llave de recuperación tiene un solo custodio',
                'Si esa persona pierde su acceso, no se podrán recuperar cuentas de forma asistida.',
                'Planifica la entrega de custodia a un segundo administrador.');
        }

        // 9. Incidentes con notificaciones pendientes
        foreach (Incident::where('status', '!=', 'cerrado')->get() as $inc) {
            if ($pending = $inc->pendingNotices()) {
                $alerts[] = $this->alert('incidente-'.$inc->id, 'alta',
                    "Incidente #{$inc->id} con notificación pendiente a: ".implode(' y ', $pending),
                    $inc->title,
                    'Informa sin dilación indebida y registra la fecha en el incidente.', false);
            }
        }

        $order = ['critica' => 0, 'alta' => 1, 'media' => 2, 'baja' => 3];
        usort($alerts, fn ($a, $b) => $order[$a['severity']] <=> $order[$b['severity']]);

        return $alerts;
    }

    /** Intentos fallidos por IP en 7 días (top 10). */
    public function topFailingIps(): array
    {
        return AuditLog::whereIn('event', ['login.fallido', 'login.bloqueado', 'recuperacion.2fa_fallido', 'acceso.denegado', 'enlace.invalido', 'csrf.invalido', 'limite.excedido'])
            ->where('created_at', '>=', now()->subDays(7))->whereNotNull('ip_address')
            ->select('ip_address', DB::raw('COUNT(*) as n'), DB::raw('MAX(created_at) as last'))
            ->groupBy('ip_address')->orderByDesc('n')->limit(10)->get()->all();
    }

    private function alert(string $key, string $severity, string $title, string $detail, string $action, bool $canRegister = true): array
    {
        return compact('key', 'severity', 'title', 'detail', 'action', 'canRegister');
    }

    private function name(?string $label): string
    {
        return $label ? trim(explode('<', $label)[0]) : 'desconocido';
    }
}
