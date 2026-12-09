<?php

/*
|--------------------------------------------------------------------------
| Módulos de la plataforma
|--------------------------------------------------------------------------
| El administrador decide en "Asignar módulos" qué módulos ve cada persona.
| Para agregar un módulo futuro basta con sumarlo aquí y proteger sus rutas con
| el middleware `modulo:<clave>`.
|
|  - admin: solo puede asignarse a cuentas con rol Administrador.
|  - default: se asigna a las cuentas nuevas (las de administrador reciben además los de admin).
|  - route: nombre de la ruta de inicio del módulo (para la barra lateral y el inicio tras ingresar).
*/

return [
    'claves' => [
        'nombre' => 'Mis claves de aplicación',
        'descripcion' => 'Contraseñas y accesos de productos, compartidos de forma cifrada.',
        'route' => 'boveda',
        'icono' => 'i-vault',
        'admin' => false,
        'default' => true,
    ],
    'calendario' => [
        'nombre' => 'Calendario',
        'descripcion' => 'Agenda personal, tareas con responsables y adjuntos.',
        'route' => 'calendario',
        'icono' => 'i-calendar',
        'admin' => false,
        'default' => true,
    ],
    'listas' => [
        'nombre' => 'Bases de datos',
        'descripcion' => 'Listas de contactos cifradas, importación y exportación.',
        'route' => 'listas',
        'icono' => 'i-db',
        'admin' => false,
        'default' => true,
    ],
    'mercado_publico' => [
        'nombre' => 'Mercado Público',
        'descripcion' => 'Licitaciones de ChileCompra: búsqueda, análisis de mercado, alertas y exportación.',
        'route' => 'mercado.buscar',
        'icono' => 'i-tender',
        'admin' => false,
        // solo para quienes el administrador lo habilite en "Asignar módulos"
        'default' => false,
    ],
    'ventas' => [
        'nombre' => 'Ventas',
        'descripcion' => 'Prospectos cifrados, tablero por etapa, seguimientos y reasignación. Rol vendedor o supervisor.',
        'route' => 'ventas',
        'icono' => 'i-sales',
        'admin' => false,
        // solo para quienes el administrador lo habilite (y les elija rol) en "Asignar módulos"
        'default' => false,
    ],
    'usuarios' => [
        'nombre' => 'Usuarios',
        'descripcion' => 'Invitar, editar, suspender y eliminar cuentas; aprobar invitaciones externas.',
        'route' => 'admin.usuarios',
        'icono' => 'i-users',
        'admin' => true,
        'default' => true,
    ],
    'auditoria' => [
        'nombre' => 'Auditoría',
        'descripcion' => 'Bitácora, estadísticas del servidor y seguridad (Ley 21.719).',
        'route' => 'admin.auditoria.bitacora',
        'icono' => 'i-audit',
        'admin' => true,
        'default' => true,
    ],
];
