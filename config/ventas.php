<?php

/*
|--------------------------------------------------------------------------
| Módulo Ventas (prospectos y embudo comercial)
|--------------------------------------------------------------------------
| Todo lo que cambia entre una empresa y otra está aquí y en el .env, para que
| otra instalación se adapte sin tocar código. Ver DESPLIEGUE.md → "Módulo Ventas".
|
| Los datos de cada prospecto (nombre, institución, contacto, notas) se cifran en el
| navegador dentro de la base "Leads" del vendedor. El servidor solo conoce lo de abajo:
| etapa, puntaje, temperatura, país, monto, fechas y el canal de contacto elegido.
*/

$lista = fn (string $env, string $default) => array_values(array_filter(array_map('trim', explode(',', (string) env($env, $default)))));
$paises = function (array $items): array {
    $out = [];
    foreach ($items as $p) {
        [$code, $name] = array_pad(explode(':', $p, 2), 2, null);
        $out[strtoupper(trim($code))] = trim($name ?? $code);
    }

    return $out;
};

return [
    // Etapas del embudo, en orden. 'cerrada' => true marca el fin (ganado/perdido) y fija la fecha de cierre.
    // Las claves no deben cambiarse una vez en uso; los nombres sí.
    'etapas' => [
        'nuevo' => ['nombre' => 'Nuevo', 'cerrada' => false],
        'contactado' => ['nombre' => 'Contactado', 'cerrada' => false],
        'cotizado' => ['nombre' => 'Cotizado', 'cerrada' => false],
        'negociacion' => ['nombre' => 'Negociación', 'cerrada' => false],
        'ganado' => ['nombre' => 'Ganado', 'cerrada' => true, 'ganado' => true],
        'perdido' => ['nombre' => 'Perdido', 'cerrada' => true],
    ],

    'temperaturas' => ['frio' => 'Frío', 'tibio' => 'Tibio', 'caliente' => 'Caliente'],

    'origenes' => [
        'manual' => 'Ingreso manual',
        'importacion' => 'Importación (Bases de datos)',
        'web' => 'Chat del sitio web',
        'whatsapp' => 'WhatsApp',
        'mercado_publico' => 'Mercado Público',
        'referido' => 'Referido',
        'evento' => 'Evento o feria',
    ],

    'motivos_perdida' => [
        'precio' => 'Precio',
        'competencia' => 'Eligió a la competencia',
        'presupuesto' => 'Sin presupuesto',
        'sin_respuesta' => 'Dejó de responder',
        'no_califica' => 'No calificaba',
        'otro' => 'Otro',
    ],

    // Canal por el que el cliente eligió ser contactado (decisión D4). Solo ese dato queda legible
    // para el servidor, cifrado con la llave del sistema, para los seguimientos automáticos.
    'canales_contacto' => [
        'correo' => 'Correo',
        'whatsapp' => 'WhatsApp',
        'telefono' => 'Teléfono',
        'no_contactar' => 'No contactar',
    ],

    // Monedas aceptadas (códigos ISO 4217) y la que se propone por defecto
    'monedas' => $lista('VENTAS_MONEDAS', 'CLP,USD,PEN'),
    'moneda_defecto' => env('VENTAS_MONEDA_DEFECTO', 'CLP'),

    // Países donde se vende (código ISO 3166 de 2 letras => nombre). El primero se propone por defecto.
    'paises' => $paises($lista('VENTAS_PAISES', 'CL:Chile,PE:Perú,PR:Puerto Rico')),

    // Campos propios de la base "Leads" (además de los estándar: nombre, apellido, cargo, empresa, correo,
    // teléfono, celular, comuna, región, país, etiquetas y comentarios). Se cifran como el resto de la ficha.
    // Para otra empresa: cambie nombres y opciones; agregue campos con una clave nueva que empiece con "c_".
    // No reutilice una clave con otro significado. Tipos: text, number, date, select, email, tel, url, bool.
    'campos' => [
        ['key' => 'c_institucion_tipo', 'label' => 'Tipo de institución', 'type' => 'select',
            'options' => ['Colegio', 'Universidad', 'Instituto o CFT', 'Municipalidad o SLEP', 'Empresa', 'Fundación u ONG', 'Otro']],
        ['key' => 'c_productos_interes', 'label' => 'Productos de interés', 'type' => 'text'],
        ['key' => 'c_cantidad_estimada', 'label' => 'Cantidad estimada (licencias, equipos…)', 'type' => 'number'],
        ['key' => 'c_plazo_compra', 'label' => 'Plazo de compra', 'type' => 'select',
            'options' => ['Inmediato', '1 a 3 meses', '3 a 6 meses', 'Más de 6 meses', 'Sin definir']],
        ['key' => 'c_origen_detalle', 'label' => 'Detalle del origen (página, campaña, evento)', 'type' => 'text'],
        ['key' => 'c_resumen_conversacion', 'label' => 'Resumen de la conversación', 'type' => 'text'],
    ],

    // Días que se proponen para el próximo seguimiento al crear o contactar un prospecto
    'seguimiento_dias' => (int) env('VENTAS_SEGUIMIENTO_DIAS', 3),

    // Versión del texto de consentimiento de contacto (cámbiela si cambia el texto)
    'consentimiento_version' => env('VENTAS_CONSENTIMIENTO_VERSION', '1.0'),

    // Nombre de la base de datos de cada vendedor (se le agrega el nombre de la persona)
    'nombre_base' => env('VENTAS_NOMBRE_BASE', 'Leads'),

    // Impuesto de las cotizaciones según el país del prospecto (se puede marcar "exento" en cada cotización).
    // Formato del .env: PAIS:NOMBRE:PORCENTAJE separados por coma.
    'impuestos' => (function (string $raw) {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $item) {
            [$pais, $nombre, $pct] = array_pad(explode(':', $item, 3), 3, '0');
            $out[strtoupper(trim($pais))] = ['nombre' => trim($nombre), 'pct' => (float) str_replace(',', '.', $pct)];
        }

        return $out;
    })((string) env('VENTAS_IMPUESTOS', 'CL:IVA:19,PE:IGV:18,PR:IVU:11.5')),

    // Cotizaciones: datos del emisor y textos del PDF (modelo de la empresa). Todo editable por .env.
    'cotizacion' => [
        'prefijo' => env('VENTAS_COT_PREFIJO', 'COT'),
        'validez_dias' => (int) env('VENTAS_COT_VALIDEZ_DIAS', 30),
        // descuento total (respecto del precio de lista) desde el cual un supervisor debe aprobar
        'aprobacion_sobre_pct' => (float) env('VENTAS_COT_APROBACION_PCT', 10),
        'razon_social' => env('VENTAS_COT_RAZON_SOCIAL', env('EMPRESA_NOMBRE', 'Mi Empresa')),
        'rut' => env('VENTAS_COT_RUT', env('EMPRESA_RUT')),
        'email' => env('VENTAS_COT_EMAIL', env('EMPRESA_EMAIL_DATOS')),
        'telefono' => env('VENTAS_COT_TELEFONO'),
        'direccion' => env('VENTAS_COT_DIRECCION', env('EMPRESA_DIRECCION')),
        'ciudad' => env('VENTAS_COT_CIUDAD'),
        'web' => env('VENTAS_COT_WEB'),
        // imagen del encabezado (SVG, PNG o JPG servido por la bóveda); vacío = el logo de la empresa
        'logo' => env('VENTAS_COT_LOGO') ?: env('EMPRESA_LOGO', '/branding/logo.svg'),
        // colores de las franjas y títulos (#RRGGBB)
        'color' => env('VENTAS_COT_COLOR', '#1f3a5f'),
        'acento' => env('VENTAS_COT_ACENTO', '#f5b335'),
        // texto que se propone en "Observaciones" (condiciones de pago, datos bancarios…); \n = salto de línea
        'observaciones' => str_replace('\\n', "\n", (string) env('VENTAS_COT_OBSERVACIONES', '')),
    ],

    // Prospectos que se pueden reasignar en una sola operación
    'max_reasignacion' => 500,

    /*
    | Seguimientos automáticos al cliente (1.7.0). Salen por correo, a nombre del vendedor, desde la casilla de
    | MAIL_FROM_ADDRESS; las respuestas llegan al correo del vendedor (Reply-To). Cada tipo se activa en
    | Ventas → Seguimientos (texto base, supervisores); cada vendedor puede tener su propia versión del texto.
    | Variables: {nombre} {institucion} {vendedor} {vendedor_correo} {empresa} {folio} {total} {vence} {sitio}.
    | Lo que va entre [[ y ]] se omite si alguna variable de adentro está vacía.
    */
    'seguimientos' => [
        // hora (Chile) a la que sale la cola del día; se arma a las 07:30 junto con el resumen diario
        'hora' => (int) env('VENTAS_SEGUIMIENTO_HORA', 11),
        // ventana para "Enviar ahora" y reintentos: días hábiles (1 = lunes) y horas
        'dias' => [1, 2, 3, 4, 5],
        'desde' => 9,
        'hasta' => 18,
        // máximo de correos por pasada (Gmail permite ~500 al día)
        'por_pasada' => (int) env('VENTAS_SEGUIMIENTO_POR_PASADA', 40),
        // a quién responden los acuses de recibo (aún no hay vendedor); vacío = el primer supervisor
        'responder_acuse' => env('VENTAS_SEGUIMIENTO_RESPONDER_A'),
        'tipos' => [
            'acuse' => [
                'nombre' => 'Acuse de recibo',
                'cuando' => 'Apenas llega un prospecto desde un sitio web que eligió el correo como canal. Sale de inmediato, firmado por la empresa.',
                'cola' => false, 'consentimiento' => false, 'solo_base' => true,
                'asunto' => 'Recibimos tu consulta',
                'cuerpo' => "Hola[[ {nombre}]]:\n\nGracias por escribirnos. Recibimos tu consulta y una persona de nuestro equipo comercial te contactará pronto.\n\nSi quieres agregar algo, puedes responder este correo.\n\nSaludos,\n{empresa}",
            ],
            'cotizacion_1' => [
                'nombre' => 'Seguimiento de cotización (1)',
                'cuando' => 'A los 3 días de marcar la cotización como enviada, si sigue sin respuesta.',
                'dias' => 3, 'cola' => true, 'consentimiento' => false,
                'asunto' => 'Cotización {folio}: ¿pudiste revisarla?',
                'cuerpo' => "Hola[[ {nombre}]]:\n\nHace unos días te enviamos la cotización {folio}[[ para {institucion}]]. Quería saber si pudiste revisarla y si tienes alguna pregunta.\n\nPuedes responder este correo y te contesto a la brevedad.\n\nSaludos,\n{vendedor}\n{empresa}",
            ],
            'cotizacion_2' => [
                'nombre' => 'Seguimiento de cotización (2)',
                'cuando' => 'A los 7 días de marcar la cotización como enviada, si sigue sin respuesta.',
                'dias' => 7, 'cola' => true, 'consentimiento' => false,
                'asunto' => 'Seguimiento de la cotización {folio}',
                'cuerpo' => "Hola[[ {nombre}]]:\n\nTe escribo nuevamente por la cotización {folio}, vigente hasta el {vence}. Si necesitas ajustar cantidades, plazos o productos, puedo preparar una versión nueva.\n\n¿Te acomoda que conversemos esta semana?\n\nSaludos,\n{vendedor}\n{empresa}",
            ],
            'vencimiento' => [
                'nombre' => 'Aviso de vencimiento',
                'cuando' => '5 días antes de que venza una cotización enviada.',
                'dias' => 5, 'cola' => true, 'consentimiento' => false,
                'asunto' => 'Tu cotización {folio} vence el {vence}',
                'cuerpo' => "Hola[[ {nombre}]]:\n\nTe recuerdo que la cotización {folio}[[ para {institucion}]] está vigente hasta el {vence}. Después de esa fecha los precios y la disponibilidad pueden cambiar.\n\nSi quieres avanzar o necesitas más tiempo, responde este correo y lo vemos.\n\nSaludos,\n{vendedor}\n{empresa}",
            ],
            'reactivacion' => [
                'nombre' => 'Reactivación',
                'cuando' => 'Prospectos abiertos sin movimiento en 30 días, o perdidos hace 90 días. Solo con consentimiento y como máximo una vez cada 180 días.',
                'dias_inactivo' => 30, 'dias_perdido' => 90, 'repetir_dias' => 180, 'cola' => true, 'consentimiento' => true,
                'asunto' => '¿Seguimos conversando?',
                'cuerpo' => "Hola[[ {nombre}]]:\n\nHace un tiempo conversamos sobre las soluciones de {empresa}[[ para {institucion}]]. Quería saber si sigue siendo un tema para ustedes o si cambió algo en sus planes.\n\nSi te interesa, puedo enviarte información actualizada o coordinar una reunión breve.\n\nSaludos,\n{vendedor}\n{empresa}",
            ],
        ],
    ],
];
