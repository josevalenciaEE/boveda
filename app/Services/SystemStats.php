<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Invitation;
use App\Models\ItemAccess;
use App\Models\OrganizationKey;
use App\Models\User;
use App\Models\VaultItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Información del servidor, de la aplicación y de la actividad, para auditoría y gerencia. */
class SystemStats
{
    public function server(): array
    {
        $free = $this->safe(fn () => disk_free_space(base_path()));
        $total = $this->safe(fn () => disk_total_space(base_path()));

        return [
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'sapi' => PHP_SAPI,
            'software' => $_SERVER['SERVER_SOFTWARE'] ?? '—',
            'os' => PHP_OS_FAMILY,
            'memory_limit' => ini_get('memory_limit') ?: '—',
            'memory_peak' => $this->bytes(memory_get_peak_usage(true)),
            'max_execution_time' => ((int) ini_get('max_execution_time')).' s',
            'upload_max' => ini_get('upload_max_filesize') ?: '—',
            'post_max' => ini_get('post_max_size') ?: '—',
            'opcache' => $this->safe(fn () => function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false)) ? 'Activo' : 'Inactivo',
            'timezone' => config('app.timezone').' (fechas mostradas en '.config('boveda.zona_horaria').')',
            'server_time' => now()->timezone(config('boveda.zona_horaria'))->format('d-m-Y H:i:s'),
            'disk_free' => $free !== null ? $this->bytes($free) : 'No disponible',
            'disk_total' => $total !== null ? $this->bytes($total) : 'No disponible',
            'disk_used_pct' => ($free !== null && $total) ? round(100 - $free / $total * 100, 1) : null,
            'extensions' => collect(['openssl', 'pdo_mysql', 'pdo_sqlite', 'mbstring', 'fileinfo', 'intl', 'curl'])
                ->mapWithKeys(fn ($e) => [$e => extension_loaded($e)])->all(),
        ];
    }

    public function app(): array
    {
        $driver = DB::connection()->getDriverName();

        return [
            'env' => app()->environment(),
            'debug' => (bool) config('app.debug'),
            'url' => config('app.url'),
            'https' => str_starts_with((string) config('app.url'), 'https://'),
            'db_driver' => $driver,
            'db_version' => $this->safe(fn () => match ($driver) {
                'sqlite' => DB::selectOne('select sqlite_version() as v')->v,
                'mysql', 'mariadb' => DB::selectOne('select version() as v')->v,
                default => '—',
            }) ?? '—',
            'db_size' => $this->safe(fn () => $this->bytes(match ($driver) {
                'sqlite' => filesize(config('database.connections.sqlite.database')),
                'mysql', 'mariadb' => (int) DB::selectOne('select SUM(data_length + index_length) as s from information_schema.tables where table_schema = database()')->s,
                default => 0,
            })) ?? '—',
            'session' => config('session.driver').' · '.config('session.lifetime').' min · '.(config('session.secure') ? 'solo HTTPS' : 'HTTP y HTTPS').(config('session.encrypt') ? ' · cifrada' : ''),
            'queue' => config('queue.default'),
            'mail' => config('mail.default'),
            'cache' => config('cache.default'),
            'kdf' => number_format(config('boveda.kdf_iterations'), 0, ',', '.').' iteraciones PBKDF2',
            'retention' => config('boveda.audit_retention_days').' días',
            'jobs_pending' => $this->safe(fn () => Schema::hasTable('jobs') ? DB::table('jobs')->count() : null),
            'jobs_oldest' => $this->safe(fn () => Schema::hasTable('jobs') ? DB::table('jobs')->min('created_at') : null),
            'jobs_failed' => $this->safe(fn () => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null),
            'last_prune' => Cache::get('boveda.podar.ultima'),
            'logs_size' => $this->bytes($this->dirSize(storage_path('logs'))),
        ];
    }

    public function activity(): array
    {
        $since30 = now()->subDays(30);

        return [
            'users' => User::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
            'admins' => User::active()->where('is_admin', true)->count(),
            'items' => VaultItem::count(),
            'shares' => ItemAccess::count(),
            'logins30' => AuditLog::where('event', 'login.exitoso')->where('created_at', '>=', $since30)->count(),
            'active30' => AuditLog::where('event', 'login.exitoso')->where('created_at', '>=', $since30)->distinct()->count('user_id'),
            'failed30' => AuditLog::whereIn('event', ['login.fallido', 'login.bloqueado'])->where('created_at', '>=', $since30)->count(),
            'inactive90' => User::active()->where(fn ($q) => $q->whereNull('last_login_at')->orWhere('last_login_at', '<', now()->subDays(90)))->count(),
            'pending_invites' => Invitation::whereNull('used_at')->where('expires_at', '>', now())->count(),
            'expired_invites' => User::where('status', User::STATUS_INVITED)->whereDoesntHave('invitations', fn ($q) => $q->whereNull('used_at')->where('expires_at', '>', now()))->count(),
            'audit_rows' => AuditLog::count(),
            'audit_oldest' => AuditLog::min('created_at'),
            'incidents_open' => Incident::where('status', '!=', 'cerrado')->count(),
            'org_key' => OrganizationKey::current() !== null,
        ];
    }

    /** Inicios de sesión exitosos y fallidos por día (14 días), para el gráfico. */
    public function dailyLogins(int $days = 14): array
    {
        $tz = config('boveda.zona_horaria');
        $from = now()->timezone($tz)->startOfDay()->subDays($days - 1);
        $rows = AuditLog::whereIn('event', ['login.exitoso', 'login.fallido'])
            ->where('created_at', '>=', $from->clone()->utc())
            ->get(['event', 'created_at']);

        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $series[$from->clone()->addDays($i)->format('Y-m-d')] = ['ok' => 0, 'bad' => 0];
        }
        foreach ($rows as $r) {
            $d = Carbon::parse($r->created_at)->timezone($tz)->format('Y-m-d');
            if (isset($series[$d])) {
                $series[$d][$r->event === 'login.exitoso' ? 'ok' : 'bad']++;
            }
        }

        return $series;
    }

    /** Revisión de controles: lo que un auditor preguntaría primero. */
    public function checks(array $app, array $activity, array $server): array
    {
        $prod = $app['env'] === 'production';
        $oldestJob = $app['jobs_oldest'] ? now()->timestamp - (int) $app['jobs_oldest'] : 0;

        return [
            ['ok' => ! ($prod && $app['debug']), 'title' => 'Modo depuración desactivado en producción', 'hint' => 'APP_DEBUG=false'],
            ['ok' => ! $prod || $app['https'], 'title' => 'Sitio servido con HTTPS', 'hint' => 'APP_URL debe comenzar con https://'],
            ['ok' => ! $prod || config('session.secure'), 'title' => 'Cookie de sesión solo por HTTPS', 'hint' => 'SESSION_SECURE_COOKIE=true'],
            ['ok' => ! $prod || $app['mail'] !== 'log', 'title' => 'Correos de alerta habilitados', 'hint' => 'MAIL_MAILER=smtp'],
            ['ok' => $activity['admins'] >= 2, 'title' => 'Al menos dos administradores activos', 'hint' => 'Evita depender de una sola persona'],
            ['ok' => $activity['org_key'], 'title' => 'Llave de recuperación de la organización creada', 'hint' => 'La crea el primer administrador al activarse'],
            ['ok' => (int) $app['jobs_failed'] === 0, 'title' => 'Sin correos fallidos en la cola', 'hint' => 'Revisa la tabla failed_jobs y la configuración SMTP'],
            ['ok' => $oldestJob < 600, 'title' => 'La cola de correos se procesa', 'hint' => 'Si hay correos esperando más de 10 minutos, revisa la tarea cron cada minuto'],
            ['ok' => $app['last_prune'] && Carbon::parse($app['last_prune'])->gt(now()->subDays(2)), 'title' => 'Limpieza de datos vencidos al día (boveda:podar)', 'hint' => 'Tarea cron diaria; aplica los plazos de conservación declarados'],
            ['ok' => ($server['disk_used_pct'] ?? 0) < 90, 'title' => 'Espacio en disco suficiente', 'hint' => 'Menos de 90% usado'],
            ['ok' => filled(config('empresa.email_datos')) && filled(config('empresa.rut')), 'title' => 'Datos del responsable publicados en la política', 'hint' => 'php artisan empresa:configurar'],
            ['ok' => $activity['incidents_open'] === 0, 'title' => 'Sin incidentes de seguridad abiertos', 'hint' => 'Auditoría → Seguridad → Incidentes'],
        ];
    }

    private function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return null;
        }
    }

    private function dirSize(string $dir): int
    {
        $total = 0;
        foreach (glob($dir.'/*') ?: [] as $f) {
            $total += is_file($f) ? (int) filesize($f) : 0;
        }

        return $total;
    }

    public function bytes(int|float $b): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($b >= 1024 && $i < count($u) - 1) {
            $b /= 1024;
            $i++;
        }

        return number_format($b, $i ? 1 : 0, ',', '.').' '.$u[$i];
    }
}
