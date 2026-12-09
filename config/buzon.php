<?php

/*
|--------------------------------------------------------------------------
| Buzón de prospectos (módulo Ventas, fase C)
|--------------------------------------------------------------------------
| Formulario público que se incrusta en los sitios web de la empresa (WordPress u otro) con un <iframe>.
| Los datos se cifran en el navegador del visitante para los supervisores de Ventas y la llave de la
| organización: ni el sitio web ni este servidor pueden leer el nombre, la institución o el mensaje.
| Solo quedan legibles el país, el canal de contacto elegido (su dato, cifrado con APP_KEY) y el consentimiento.
|
| Sitios permitidos: variable BUZON_SITIOS del .env, uno por sitio separados por ";":
|     clave|Nombre visible|dominio1 dominio2
| La clave va en la dirección del formulario (/formulario/clave) y como origen del prospecto.
| Agregar o revisar sitios: php artisan buzon:sitios  (ver DESPLIEGUE.md → paso 12)
*/

$sitios = [];
foreach (array_filter(array_map('trim', explode(';', (string) env('BUZON_SITIOS', '')))) as $linea) {
    [$clave, $nombre, $dominios] = array_pad(array_map('trim', explode('|', $linea, 3)), 3, '');
    $clave = strtolower(preg_replace('/[^a-z0-9-]/i', '', $clave));
    if ($clave === '') {
        continue;
    }
    $sitios[$clave] = [
        'nombre' => $nombre !== '' ? $nombre : $clave,
        'dominios' => array_values(array_filter(preg_split('/[\s,]+/', $dominios), fn ($d) => str_starts_with($d, 'https://'))),
    ];
}

// Llaves de conexión para formularios propios (WPForms…) por webhook: BUZON_TOKENS="clave:sha256;…".
// Solo se guarda el hash; la llave se muestra una vez con: php artisan buzon:sitios --token=clave
$tokens = [];
foreach (array_filter(array_map('trim', explode(';', (string) env('BUZON_TOKENS', '')))) as $par) {
    [$clave, $hash] = array_pad(explode(':', $par, 2), 2, '');
    if ($clave !== '' && strlen($hash) === 64) {
        $tokens[strtolower($clave)] = strtolower($hash);
    }
}

return [
    'sitios' => $sitios,
    'tokens' => $tokens,

    // Página de la política de privacidad que se enlaza en el consentimiento del formulario
    'politica_url' => env('BUZON_POLITICA_URL') ?: rtrim((string) env('APP_URL'), '/').'/privacidad',

    // Opciones de "Interés" separadas por coma (vacío = texto libre)
    'intereses' => array_values(array_filter(array_map('trim', explode(',', (string) env('BUZON_INTERESES', ''))))),

    // Días que un prospecto puede quedar sin asignar en la bandeja; luego se elimina (proporcionalidad)
    'conservar_dias' => (int) env('BUZON_CONSERVAR_DIAS', 60),

    // Envíos por dirección IP: por minuto y por día
    'limite_minuto' => (int) env('BUZON_LIMITE_MINUTO', 5),
    'limite_dia' => (int) env('BUZON_LIMITE_DIA', 30),

    // Segundos mínimos entre que se abre el formulario y se envía (los robots envían al instante)
    'segundos_minimos' => 3,
];
