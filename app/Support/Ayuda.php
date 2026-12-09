<?php

namespace App\Support;

use App\Models\HelpArticle;
use App\Models\User;
use Illuminate\Support\Collection;

/** Reglas del asistente de ayuda: perfiles de cada persona, qué preguntas ve y limpieza de lo que escribe. */
final class Ayuda
{
    /** Perfiles de esta persona ahora (se recalcula en cada consulta: un cambio de rol se nota de inmediato). */
    public static function perfiles(User $u): array
    {
        $p = ['todos'];
        if ($u->is_admin) {
            $p[] = 'admin';
        }
        if ($rol = $u->salesRole()) {
            $p[] = $rol;   // supervisor | vendedor
        }
        if ($u->is_admin && $u->holdsOrganizationKey()) {
            $p[] = 'custodio';
        }

        return $p;
    }

    public static function visiblePara(HelpArticle $a, array $perfiles, array $modulos): bool
    {
        return $a->activo
            && array_intersect($a->perfiles ?? [], $perfiles) !== []
            && ($a->modulo === null || $a->modulo === '' || in_array($a->modulo, $modulos, true));
    }

    /** @return Collection<int, HelpArticle> */
    public static function visibles(User $u): Collection
    {
        $perfiles = self::perfiles($u);
        $modulos = $u->moduleKeys();

        return HelpArticle::where('activo', true)->orderBy('orden')->orderBy('id')->get()
            ->filter(fn (HelpArticle $a) => self::visiblePara($a, $perfiles, $modulos))->values();
    }

    /** Lo que se guarda de una pregunta sin respuesta: sin correos, números largos ni RUT. */
    public static function limpiar(string $texto): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $texto));
        $t = preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '[correo]', $t);
        $t = preg_replace('/\b\d{1,2}\.?\d{3}\.?\d{3}-?[\dkK]\b/u', '[rut]', $t);
        $t = preg_replace('/\+?\d[\d\s().-]{5,}\d/u', '[número]', $t);

        return mb_substr($t, 0, (int) config('ayuda.max_texto', 300));
    }

    /** Huella para agrupar la misma pregunta escrita de formas parecidas (minúsculas, sin tildes ni signos). */
    public static function huella(string $texto): string
    {
        $t = mb_strtolower($texto);
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $t = trim(preg_replace('/[^a-z0-9]+/', ' ', $t));

        return hash('sha256', $t);
    }
}
