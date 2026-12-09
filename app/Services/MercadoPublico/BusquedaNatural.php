<?php

namespace App\Services\MercadoPublico;

/**
 * Traduce una pregunta en español ("¿Quién compra notebooks?") a una búsqueda estructurada:
 * producto + pestaña de análisis. Sin LLM ni claves externas: solo heurísticas de texto.
 * Lógica idéntica a ChileCompraController::interpretarBusquedaNatural() de DidaxiaHub, separada en su
 * propia clase para poder probarla.
 */
final class BusquedaNatural
{
    private const STOPWORDS = [
        'donde', 'se', 'vende', 'vendio', 'venden', 'compra', 'compran', 'comprado', 'mas', 'menos',
        'el', 'la', 'los', 'las', 'un', 'una', 'unos', 'unas', 'de', 'del', 'en', 'por', 'para', 'con',
        'que', 'cual', 'cuales', 'cuanto', 'cuanta', 'cuantos', 'cuantas', 'quien', 'quienes', 'hay',
        'existe', 'existen', 'sobre', 'es', 'son', 'esta', 'estan', 'zona', 'region', 'regiones',
        'comuna', 'comunas', 'territorio', 'adjudica', 'adjudican', 'gana', 'ganan', 'empresa', 'empresas',
        'proveedor', 'proveedores', 'comprador', 'compradores', 'institucion', 'instituciones',
    ];

    /** @return array{producto: string, intent: string} intent: basicas|territoriales|compradores|competitivas */
    public static function interpretar(string $texto): array
    {
        $textoOriginal = trim($texto);
        $textoLowerSinTilde = self::quitarTildes(mb_strtolower($textoOriginal, 'UTF-8'));

        $intent = 'basicas';
        if (preg_match('/\b(donde|region|regiones|comuna|comunas|zona|territorio)\b/u', $textoLowerSinTilde)) {
            $intent = 'territoriales';
        } elseif (preg_match('/\b(compra|compran|comprador|compradores|institucion|instituciones|municipalidad|hospital|organismo)\b/u', $textoLowerSinTilde)) {
            $intent = 'compradores';
        } elseif (preg_match('/\b(adjudica|adjudican|gana|ganan|proveedor|proveedores|empresa|empresas)\b/u', $textoLowerSinTilde)) {
            $intent = 'competitivas';
        }

        $textoLower = mb_strtolower($textoOriginal, 'UTF-8');
        $palabras = preg_split('/\s+/u', $textoLower);
        $palabrasFinal = [];
        foreach ($palabras as $p) {
            $limpio = preg_replace('/[^\p{L}\p{N}]/u', '', $p);
            if ($limpio === '') {
                continue;
            }
            $limpioSinTilde = self::quitarTildes($limpio);
            if (in_array($limpioSinTilde, self::STOPWORDS, true)) {
                continue;
            }
            $palabrasFinal[] = self::singularizar($limpio);
        }

        $producto = trim(implode(' ', $palabrasFinal));

        return [
            'producto' => $producto !== '' ? $producto : $textoOriginal,
            'intent' => $intent,
        ];
    }

    public static function singularizar(string $palabra): string
    {
        if (mb_strlen($palabra) > 4 && str_ends_with($palabra, 'es')) {
            return mb_substr($palabra, 0, -2);
        }
        if (mb_strlen($palabra) > 3 && str_ends_with($palabra, 's')) {
            return mb_substr($palabra, 0, -1);
        }

        return $palabra;
    }

    /**
     * IMPORTANTE: forma de ARREGLO de strtr(). La forma de dos strings opera byte a byte y rompe UTF-8
     * ("áéíóúÁÉÍÓÚñÑüÜ" son 28 bytes y "aeiouAEIOUnNuU" solo 14: el mapeo queda desalineado).
     */
    public static function quitarTildes(string $s): string
    {
        return strtr($s, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
            'ñ' => 'n', 'Ñ' => 'N', 'ü' => 'u', 'Ü' => 'U',
        ]);
    }
}
