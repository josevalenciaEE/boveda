<?php

use Illuminate\Support\Facades\Schedule;

/*
| En Hostinger se recomienda configurar dos tareas cron en hPanel en lugar de schedule:run
| (ver DESPLIEGUE.md): una cada minuto para la cola de correos, una diaria para boveda:podar y otra diaria
| (07:30) para boveda:resumen-calendario.
| Estas definiciones sirven en servidores donde schedule:run sí está disponible.
*/
Schedule::command('boveda:podar')->dailyAt('03:15');
Schedule::command('boveda:resumen-calendario')->timezone(config('boveda.zona_horaria'))->dailyAt('07:30');
// Mercado Público (ChileCompra). En Hostinger se configuran como tareas cron en hPanel (ver DESPLIEGUE.md).
$zona = config('boveda.zona_horaria');
Schedule::command('mercado:sincronizar')->timezone($zona)->dailyAt('23:30');
Schedule::command('mercado:alertas')->timezone($zona)->dailyAt('08:30');
Schedule::command('mercado:recordatorios')->timezone($zona)->dailyAt('09:00');
Schedule::command('mercado:historicos')->everyThirtyMinutes()->withoutOverlapping(120);
Schedule::command('ventas:seguimientos')->everyThirtyMinutes()->withoutOverlapping(30);
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();
