<?php

/*
|--------------------------------------------------------------------------
| Mercado Público (API de ChileCompra)
|--------------------------------------------------------------------------
| El ticket se solicita gratis en https://api.mercadopublico.cl y es propio de cada instalación.
| Se lee aquí (no con env() en el código) para que funcione con `php artisan config:cache`.
*/

return [
    'ticket' => env('CHILECOMPRA_TICKET'),

    'base_url' => 'https://api.mercadopublico.cl/servicios/v1/publico/',

    // Cuota diaria por ticket. La API no informa cuánto queda: se cuenta cada llamada saliente.
    'limite_diario' => (int) env('CHILECOMPRA_LIMITE_DIARIO', 10000),

    // Cuota que el procesador de históricos deja siempre libre para la sincronización diaria.
    'margen_seguridad' => (int) env('CHILECOMPRA_MARGEN_SEGURIDAD', 1500),

    // Pausa entre llamadas de detalle (límite de ráfaga HTTP 429, no documentado) y espera antes del único reintento.
    'pausa_ms' => (int) env('CHILECOMPRA_PAUSA_MS', 150),
    'reintento_429_ms' => (int) env('CHILECOMPRA_REINTENTO_MS', 1500),

    // La API entrega fechas en hora de Chile; la base de datos de la bóveda guarda UTC.
    'zona_horaria' => env('BOVEDA_ZONA_HORARIA', 'America/Santiago'),
];
