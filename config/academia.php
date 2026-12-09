<?php

/*
|--------------------------------------------------------------------------
| Integración con la Academia Efecto Educativo
|--------------------------------------------------------------------------
| La Academia (efectoeducativoacademia.com) envía por su cron los cambios de sus cuentas: datos de contacto,
| avance en cursos, certificados, insignias y colegios. Llegan legibles desde ese servidor y se CIFRAN AL
| RECIBIRLOS para la persona responsable y la llave de la organización (igual que el buzón por webhook): la
| versión legible no se guarda. Cuando la responsable abre «Bases de datos», su navegador los incorpora a las
| bases «Academia · …» (que crea la primera vez) y la entrada se borra del servidor.
|
| Configurar con: php artisan academia:conexion  (crea la llave y define la responsable; ver DESPLIEGUE.md)
*/

return [
    // Huella SHA-256 de la llave de conexión (la llave se muestra una sola vez al crearla)
    'token' => strtolower((string) env('ACADEMIA_TOKEN_HASH', '')),

    // Correo de la cuenta de la Bóveda que recibe e incorpora los datos (necesita el módulo Bases de datos)
    'responsable' => mb_strtolower(trim((string) env('ACADEMIA_RESPONSABLE', ''))),

    // Días que una entrada puede esperar sin incorporarse; luego se elimina (la Academia puede reenviar todo)
    'conservar_dias' => (int) env('ACADEMIA_CONSERVAR_DIAS', 90),

    // Máximo de cambios por envío
    'lote_max' => 500,
];
