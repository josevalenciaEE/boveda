<?php

/*
| index.php para Hostinger: va en public_html/ y apunta al proyecto,
| que vive FUERA de public_html (así .env, vendor y storage nunca quedan expuestos).
| Reemplaza RUTA_PROYECTO por la ruta absoluta del proyecto (ver DESPLIEGUE.md, paso 5), p. ej.:
|   sed -i "s#RUTA_PROYECTO#/home/u123456789/boveda-empresa#" index.php
*/

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

$base = 'RUTA_PROYECTO';

if (file_exists($maintenance = $base.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $base.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $base.'/bootstrap/app.php';
$app->usePublicPath(__DIR__);

$app->handleRequest(Request::capture());
