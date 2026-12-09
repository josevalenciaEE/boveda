<?php

namespace App\Console\Commands;

use App\Models\Calendar;
use App\Models\Task;
use App\Models\TaskAssignee;
use App\Models\User;
use App\Notifications\ResumenTareas;
use Illuminate\Console\Command;

/**
 * Resumen diario opcional (cada persona lo activa en su calendario): tareas de hoy y atrasadas
 * de su agenda o asignadas a ella. Solo horas y cantidades; el contenido va cifrado.
 */
class ResumenCalendario extends Command
{
    protected $signature = 'boveda:resumen-calendario {--forzar : Enviar aunque ya se haya enviado hoy}';

    protected $description = 'Envía el resumen diario de tareas a quienes lo activaron';

    public function handle(): int
    {
        // El resumen de Ventas sale con la misma tarea programada (tiene su propia marca de "una vez al día")
        if (\App\Support\Modules::exists('ventas')) {
            $this->call('ventas:resumen', $this->option('forzar') ? ['--forzar' => true] : []);
        }

        $tz = config('boveda.zona_horaria');
        // Una vez por día de Chile, aunque la tarea programada quede mal configurada y corra más seguido
        $marca = 'boveda.resumen-calendario.'.now($tz)->format('Y-m-d');
        if (! $this->option('forzar') && ! \Illuminate\Support\Facades\Cache::add($marca, true, now()->addHours(36))) {
            $this->info('El resumen de hoy ya se envió.');

            return self::SUCCESS;
        }
        $start = now($tz)->startOfDay()->utc();
        $end = now($tz)->endOfDay()->utc();
        $sent = 0;

        User::active()->where('calendar_digest', true)->each(function (User $user) use ($tz, $start, $end, &$sent) {
            $calendarId = Calendar::where('owner_id', $user->id)->value('id');
            $assigned = TaskAssignee::where('user_id', $user->id)->pluck('task_id');
            $mine = fn ($q) => $q->where('calendar_id', $calendarId ?? 0)->orWhereIn('id', $assigned);

            $today = Task::where($mine)->whereNotIn('status', Task::CLOSED)
                ->whereBetween('starts_at', [$start, $end])->orderBy('starts_at')->get();
            $overdue = Task::where($mine)->whereNotIn('status', Task::CLOSED)
                ->whereRaw('COALESCE(ends_at, starts_at) < ?', [$start])->count();
            if ($today->isEmpty() && ! $overdue) {
                return;
            }
            $times = $today->map(fn (Task $t) => $t->all_day ? 'todo el día' : $t->starts_at->timezone($tz)->format('H:i'))->all();
            $user->notify(new ResumenTareas($times, $overdue));
            $sent++;
        });

        $this->info("Resúmenes enviados: {$sent}");

        return self::SUCCESS;
    }
}
