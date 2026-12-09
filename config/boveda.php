<?php

/*
|--------------------------------------------------------------------------
| Parámetros de seguridad de la bóveda
|--------------------------------------------------------------------------
*/

return [
    // PBKDF2-SHA256 en el navegador. Subirlo afecta solo a cuentas nuevas o que cambien contraseña.
    'kdf_iterations' => (int) env('BOVEDA_KDF_ITERATIONS', 600000),

    'invitation_ttl_hours' => (int) env('BOVEDA_INVITACION_HORAS', 72),
    'recovery_ttl_minutes' => (int) env('BOVEDA_RECUPERACION_MINUTOS', 60),

    // Inicio de sesión
    'login_max_attempts' => (int) env('BOVEDA_LOGIN_INTENTOS', 5),
    'login_decay_minutes' => (int) env('BOVEDA_LOGIN_BLOQUEO_MINUTOS', 15),
    'two_factor_window_minutes' => 5,    // tiempo para ingresar el código tras la contraseña

    // Bloqueo automático de la bóveda en el navegador por inactividad
    'auto_lock_minutes' => (int) env('BOVEDA_AUTOBLOQUEO_MINUTOS', 15),

    // Zona horaria para mostrar fechas en correos (la base de datos guarda UTC)
    'zona_horaria' => env('BOVEDA_ZONA_HORARIA', 'America/Santiago'),

    // Ruta absoluta de la carpeta pública cuando no es <proyecto>/public (p. ej. public_html en Hostinger)
    'public_path' => env('BOVEDA_PUBLIC_PATH'),

    // Conservación (Ley 21.719: plazo declarado en la política)
    'audit_retention_days' => (int) env('BOVEDA_AUDITORIA_DIAS', 365),

    // Solicitudes de derechos del titular (Ley 21.719, art. 11: 30 días corridos, prorrogables una vez por 30)
    'solicitudes' => [
        'plazo_dias' => (int) env('BOVEDA_SOLICITUD_PLAZO_DIAS', 30),
        'prorroga_dias' => (int) env('BOVEDA_SOLICITUD_PRORROGA_DIAS', 30),
        // constancia de solicitudes cerradas (folio, tipo, identificadores, resumen); luego se eliminan
        'conservar_dias' => (int) env('BOVEDA_SOLICITUD_CONSERVAR_DIAS', 730),
    ],

    // Adjuntos de tareas del calendario (se guardan cifrados y se eliminan al vencer)
    'adjuntos' => [
        'dias' => (int) env('BOVEDA_ADJUNTOS_DIAS', 14),
        'max_mb' => (int) env('BOVEDA_ADJUNTOS_MAX_MB', 10),
        'max_por_tarea' => (int) env('BOVEDA_ADJUNTOS_POR_TAREA', 5),
        // extensiones permitidas (se valida en el navegador antes de cifrar; ejecutables, scripts, HTML, SVG y ZIP quedan fuera)
        'extensiones' => ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'csv', 'txt'],
    ],
];
