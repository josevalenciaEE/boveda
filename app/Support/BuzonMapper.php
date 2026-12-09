<?php

namespace App\Support;

/**
 * Traduce los campos de un formulario externo (WPForms u otro) a los del buzón, por la etiqueta y el tipo de cada
 * campo. Así el formulario del sitio puede tener sus propios nombres ("Nombre del colegio", "Tu WhatsApp"…) sin
 * configurar nada; lo que no se reconoce se agrega al mensaje como "Etiqueta: valor".
 */
class BuzonMapper
{
    /** Reglas en orden: la primera que calza gana (por eso "institución" va antes que "nombre"). */
    private const RULES = [
        'consentimiento' => ['acepto', 'autorizo', 'consiento', 'consentimiento', 'politica de privacidad', 'terminos'],
        'canal' => ['como prefieres', 'como quieres', 'contactemos', 'medio de contacto', 'canal', 'prefiere ser contactado', 'via de contacto'],
        'institucion' => ['institucion', 'colegio', 'establecimiento', 'escuela', 'liceo', 'universidad', 'empresa', 'organizacion', 'municipalidad', 'slep', 'fundacion'],
        'cargo' => ['cargo', 'puesto', 'rol', 'funcion'],
        'correo' => ['correo', 'email', 'e-mail', 'mail'],
        'whatsapp' => ['whatsapp', 'telefono', 'celular', 'movil', 'fono', 'phone'],
        'pais' => ['pais', 'country'],
        'interes' => ['interes', 'producto', 'servicio', 'solucion', 'programa', 'curso'],
        'mensaje' => ['mensaje', 'comentario', 'consulta', 'cuentanos', 'detalle', 'pregunta', 'necesidad'],
        'nombre' => ['nombre', 'name', 'apellido'],
    ];

    private const TYPES = [
        'email' => 'correo', 'phone' => 'whatsapp', 'name' => 'nombre', 'textarea' => 'mensaje', 'gdpr-checkbox' => 'consentimiento',
    ];

    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return preg_replace('/\s+/', ' ', $s);
    }

    /**
     * @param  array<int, array{etiqueta?: string, tipo?: string, valor?: mixed}>  $campos
     * @return array{nombre: string, institucion: string, cargo: string, correo: string, whatsapp: string, pais: string,
     *               interes: string, mensaje: string, canal: string, consentimiento: bool}
     */
    public static function map(array $campos): array
    {
        $out = array_fill_keys(['nombre', 'institucion', 'cargo', 'correo', 'whatsapp', 'pais', 'interes', 'mensaje', 'canal'], '');
        $out['consentimiento'] = false;
        $extra = [];

        foreach ($campos as $c) {
            $label = (string) ($c['etiqueta'] ?? '');
            $type = (string) ($c['tipo'] ?? '');
            $value = is_array($c['valor'] ?? null) ? implode(', ', array_filter(array_map('strval', $c['valor']))) : trim((string) ($c['valor'] ?? ''));
            if ($value === '') {
                continue;
            }
            $key = self::keyFor($label, $type);
            if ($key === 'consentimiento') {
                $out['consentimiento'] = true;
            } elseif ($key && $out[$key] === '') {
                $out[$key] = mb_substr($value, 0, $key === 'mensaje' ? 3000 : 300);
            } elseif ($key === 'nombre' && $out['nombre'] !== '') {
                $out['nombre'] = mb_substr($out['nombre'].' '.$value, 0, 300);   // "Nombre" + "Apellido" por separado
            } else {
                $extra[] = ($label !== '' ? $label : 'Dato').': '.mb_substr($value, 0, 500);
            }
        }
        if ($extra) {
            $out['mensaje'] = mb_substr(trim($out['mensaje']."\n".implode("\n", $extra)), 0, 4000);
        }
        $out['canal'] = self::canal($out['canal'], $out['correo'], $out['whatsapp']);

        return $out;
    }

    private static function keyFor(string $label, string $type): ?string
    {
        $l = self::norm($label);
        foreach (self::RULES as $key => $words) {
            foreach ($words as $w) {
                if ($l !== '' && str_contains($l, $w)) {
                    return $key;
                }
            }
        }

        return self::TYPES[$type] ?? null;
    }

    /** Canal elegido: lo que diga el campo "¿Cómo prefieres…?", o el primero que tenga dato (correo, luego WhatsApp). */
    private static function canal(string $value, string $correo, string $whatsapp): string
    {
        $v = self::norm($value);
        $canal = match (true) {
            str_contains($v, 'whats') => 'whatsapp',
            str_contains($v, 'llam') || str_contains($v, 'telef') || str_contains($v, 'fono') => 'telefono',
            str_contains($v, 'correo') || str_contains($v, 'mail') => 'correo',
            default => '',
        };
        if ($canal === 'correo' && $correo === '' || $canal !== '' && $canal !== 'correo' && $whatsapp === '') {
            $canal = '';
        }

        return $canal ?: ($correo !== '' ? 'correo' : ($whatsapp !== '' ? 'whatsapp' : ''));
    }

    /** Código de país a partir de lo escrito ("Chile", "perú", "PR"); null si no está entre los configurados. */
    public static function pais(string $value): ?string
    {
        $v = self::norm($value);
        foreach (config('ventas.paises') as $code => $name) {
            if ($v === strtolower($code) || $v === self::norm($name)) {
                return $code;
            }
        }

        return null;
    }
}
