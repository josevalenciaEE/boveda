<?php

namespace App\Support;

use App\Models\User;

/** Catálogo de módulos (config/modulos.php) y reglas de asignación. */
final class Modules
{
    /** @return array<string, array{nombre: string, descripcion: string, route: string, icono: string, admin: bool, default: bool}> */
    public static function all(): array
    {
        return config('modulos');
    }

    public static function exists(string $key): bool
    {
        return array_key_exists($key, self::all());
    }

    /** ¿Puede tener este módulo una cuenta con este rol? */
    public static function allowedFor(string $key, bool $isAdmin): bool
    {
        return self::exists($key) && ($isAdmin || ! self::all()[$key]['admin']);
    }

    /** Módulos por defecto para una cuenta nueva o sin asignación explícita. */
    public static function defaults(bool $isAdmin): array
    {
        return array_keys(array_filter(self::all(), fn ($m, $k) => $m['default'] && self::allowedFor($k, $isAdmin), ARRAY_FILTER_USE_BOTH));
    }

    /** Módulos efectivos: los asignados (o por defecto), filtrados por rol y por los que siguen existiendo. */
    public static function of(User $user): array
    {
        $assigned = is_array($user->modules) ? $user->modules : self::defaults((bool) $user->is_admin);

        return array_values(array_filter(array_keys(self::all()), fn ($k) => in_array($k, $assigned, true) && self::allowedFor($k, (bool) $user->is_admin)));
    }

    /** Página de inicio: el primer módulo asignado, o Mi perfil si no tiene ninguno. */
    public static function homeRoute(User $user): string
    {
        $first = self::of($user)[0] ?? null;

        return $first ? self::all()[$first]['route'] : 'perfil';
    }
}
