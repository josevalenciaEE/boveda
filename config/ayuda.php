<?php

/*
|--------------------------------------------------------------------------
| Ayuda: asistente de la bóveda (1.9.0)
|--------------------------------------------------------------------------
| Banco de preguntas y respuestas que el administrador mantiene en Administración → ChatBot. Cada pregunta se
| muestra a uno o más perfiles (y, si se indica, solo a quien tiene un módulo). El perfil se calcula en el momento:
| si a alguien se le da el rol Administrador, ve desde ese instante las preguntas de administrador.
*/

return [
    'perfiles' => [
        'todos' => 'Todos',
        'admin' => 'Administrador',
        'supervisor' => 'Supervisor de Ventas',
        'vendedor' => 'Vendedor',
        'custodio' => 'Custodio de la llave de la organización',
    ],

    // categorías, en orden, con las páginas donde se sugieren primero
    'categorias' => [
        'Primeros pasos' => [],
        'Acceso y seguridad' => [],
        'Mi cuenta' => ['/perfil'],
        'Mis claves' => ['/boveda'],
        'Bases de datos' => ['/bases-de-datos'],
        'Calendario' => ['/calendario'],
        'Mercado Público' => ['/mercado-publico', '/admin/mercado-publico'],
        'Ventas' => ['/ventas'],
        'Cotizaciones y catálogo' => ['/ventas#cotizaciones', '/ventas#catalogo'],
        'Buzón y seguimientos' => ['/ventas#bandeja', '/ventas#seguimientos'],
        'Usuarios y módulos' => ['/admin/usuarios', '/admin/modulos'],
        'Auditoría y Ley 21.719' => ['/admin/auditoria', '/privacidad'],
        'ChatBot' => ['/admin/chatbot'],
        'Problemas frecuentes' => [],
    ],

    // preguntas sin respuesta: se guardan sin el nombre de quien pregunta, con correos y números enmascarados
    'conservar_dias' => (int) env('AYUDA_CONSERVAR_DIAS', 90),
    'max_texto' => 300,
];
