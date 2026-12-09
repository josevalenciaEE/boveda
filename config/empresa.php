<?php

/*
|--------------------------------------------------------------------------
| Datos de la empresa (marca blanca)
|--------------------------------------------------------------------------
| Todo lo que cambia entre una instalación y otra vive aquí y en el .env.
| Se completa con: php artisan empresa:configurar
| Los campos marcados (14 ter) alimentan la página pública de privacidad
| exigida por el art. 14 ter de la Ley 19.628 reformada por la Ley 21.719.
*/

return [
    'nombre' => env('EMPRESA_NOMBRE', 'Mi Empresa'),
    'rut' => env('EMPRESA_RUT'),                                  // (14 ter b)
    'representante_legal' => env('EMPRESA_REPRESENTANTE'),       // (14 ter b)
    'encargado_datos' => env('EMPRESA_ENCARGADO_DATOS'),          // (14 ter b)
    'direccion' => env('EMPRESA_DIRECCION'),                     // (14 ter c)
    'email_datos' => env('EMPRESA_EMAIL_DATOS'),                 // (14 ter c) canal para ejercer derechos

    // Proveedor de hosting y ubicación de servidores (14 ter, transferencias internacionales)
    'proveedor_hosting' => env('EMPRESA_PROVEEDOR_HOSTING', 'Hostinger'),
    'ubicacion_servidores' => env('EMPRESA_UBICACION_SERVIDORES', 'Los servidores del proveedor de hosting se ubican fuera de Chile. El proveedor ofrece garantías contractuales de protección de datos; el detalle está disponible a solicitud.'),

    'logo' => env('EMPRESA_LOGO', '/branding/logo.svg'),
    'color' => env('EMPRESA_COLOR', '#1f5fbf'),

    // Versión de la política de tratamiento: al cambiarla, se vuelve a pedir aceptación
    'politica_version' => env('EMPRESA_POLITICA_VERSION', '1.0'),
    'politica_fecha' => env('EMPRESA_POLITICA_FECHA', '2026-12-01'),
];
