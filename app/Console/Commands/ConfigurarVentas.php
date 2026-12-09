<?php

namespace App\Console\Commands;

use App\Models\DataList;
use App\Models\DataListAccess;
use App\Models\SalesLead;
use App\Models\User;
use App\Support\Audit;
use App\Support\EnvWriter;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\note;
use function Laravel\Prompts\select;
use function Laravel\Prompts\table;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

/**
 * Asistente del módulo Ventas para una empresa nueva: monedas, países, plazos y quién vende o supervisa.
 * Con --estado solo muestra un diagnóstico (bases selladas, sellos pendientes, prospectos por persona).
 *
 * No toca datos cifrados: las bases Leads se crean y sellan en el navegador de cada persona al abrir Ventas.
 */
class ConfigurarVentas extends Command
{
    protected $signature = 'ventas:configurar {--estado : Solo muestra el diagnóstico del módulo}';

    protected $description = 'Configura el módulo Ventas (monedas, países, roles) o muestra su estado';

    public function handle(): int
    {
        if ($this->option('estado')) {
            return $this->status();
        }

        note('1/3 · Monedas y países');
        $monedas = text('Monedas que usan (códigos ISO separados por coma)', default: implode(',', config('ventas.monedas')),
            validate: fn ($v) => preg_match('/^\s*[A-Za-z]{3}(\s*,\s*[A-Za-z]{3})*\s*$/', $v) ? null : 'Usa códigos de 3 letras, p. ej. CLP,USD');
        $lista = array_values(array_unique(array_map(fn ($m) => strtoupper(trim($m)), explode(',', $monedas))));
        $defecto = select('Moneda por defecto', array_combine($lista, $lista), default: in_array(config('ventas.moneda_defecto'), $lista, true) ? config('ventas.moneda_defecto') : $lista[0]);
        $paisesActual = implode(',', array_map(fn ($c, $n) => "$c:$n", array_keys(config('ventas.paises')), config('ventas.paises')));
        $paises = text('Países donde venden (CÓDIGO:Nombre separados por coma; el primero es el de por defecto)', default: $paisesActual,
            validate: fn ($v) => preg_match('/^\s*[A-Za-z]{2}:[^,]+(\s*,\s*[A-Za-z]{2}:[^,]+)*\s*$/u', $v) ? null : 'Formato: CL:Chile,PE:Perú');

        note('2/3 · Seguimiento');
        $dias = text('Días que se proponen para el próximo seguimiento', default: (string) config('ventas.seguimiento_dias'),
            validate: fn ($v) => ctype_digit($v) && (int) $v >= 1 && (int) $v <= 60 ? null : 'Entre 1 y 60');
        $nombreBase = text('Nombre de la base de cada vendedor', default: (string) config('ventas.nombre_base'), required: true);

        (new EnvWriter(base_path('.env')))->set([
            'VENTAS_MONEDAS' => implode(',', $lista),
            'VENTAS_MONEDA_DEFECTO' => $defecto,
            'VENTAS_PAISES' => preg_replace('/\s*,\s*/', ',', trim($paises)),
            'VENTAS_SEGUIMIENTO_DIAS' => $dias,
            'VENTAS_NOMBRE_BASE' => $nombreBase,
        ]);
        info('Configuración de Ventas guardada en .env. Los campos propios de la ficha se editan en config/ventas.php → campos.');

        note('3/3 · Quién vende y quién supervisa');
        $users = User::active()->orderBy('name')->get();
        if ($users->isEmpty()) {
            warning('Aún no hay cuentas activas. Invita al equipo y vuelve a ejecutar este asistente, o asígnalo en Asignar módulos.');

            return self::SUCCESS;
        }
        if (confirm('¿Asignar ahora el módulo Ventas y los roles?', default: true)) {
            $label = fn (User $u) => $u->name.($u->is_admin ? ' (administrador)' : '');
            $ventas = multiselect('Personas con el módulo Ventas', $users->mapWithKeys(fn ($u) => [$u->id => $label($u)])->all(),
                default: $users->filter(fn ($u) => $u->hasModule('ventas'))->pluck('id')->all(), hint: 'Espacio para marcar, Enter para continuar');
            $sups = $ventas ? multiselect('¿Quiénes son supervisores? (ven y reasignan los prospectos de todos)', $users->whereIn('id', $ventas)->mapWithKeys(fn ($u) => [$u->id => $label($u)])->all(),
                default: $users->whereIn('id', $ventas)->filter(fn ($u) => $u->sales_role === 'supervisor')->pluck('id')->all()) : [];
            foreach ($users as $u) {
                $before = [$u->moduleKeys(), $u->salesRole()];
                $mods = array_values(array_unique(array_filter([...$u->moduleKeys(), ...(in_array($u->id, $ventas) ? ['ventas'] : [])], fn ($k) => $k !== 'ventas' || in_array($u->id, $ventas))));
                $u->forceFill(['modules' => $mods, 'sales_role' => in_array($u->id, $sups) ? 'supervisor' : 'vendedor'])->save();
                if ($before[1] !== $u->salesRole()) {
                    Audit::log('usuario.rol_ventas', $u, ['rol_de' => $before[1], 'rol_a' => $u->salesRole(), 'origen' => 'consola']);
                    if ($u->salesRole() !== 'supervisor') {
                        DataListAccess::where('user_id', $u->id)->whereIn('data_list_id', DataList::where('kind', 'leads')->where('owner_id', '!=', $u->id)->select('id'))->delete();
                    }
                }
            }
            info('Roles guardados. Cada persona debe abrir Ventas una vez (con su contraseña maestra) para crear su base Leads.');
        }
        if (! User::active()->get()->contains(fn ($u) => $u->isSalesSupervisor())) {
            warning('No hay supervisores: nadie más que cada vendedor verá sus prospectos. Para reasignar quedará solo la llave de la organización.');
        }

        return $this->status();
    }

    /** Diagnóstico: sin datos personales, solo nombres del equipo, roles y conteos. */
    private function status(): int
    {
        $team = User::whereIn('status', [User::STATUS_ACTIVE, User::STATUS_SUSPENDED])->orderBy('name')->get()->filter->hasModule('ventas');
        if ($team->isEmpty()) {
            warning('Nadie tiene el módulo Ventas. Asígnalo en Asignar módulos o con: php artisan ventas:configurar');

            return self::SUCCESS;
        }
        $supIds = $team->filter->isSalesSupervisor()->pluck('id');
        $rows = $team->map(function (User $u) use ($supIds) {
            $base = DataList::where('owner_id', $u->id)->where('kind', 'leads')->first();
            $missing = $base ? $supIds->reject(fn ($id) => $id === $u->id || DataListAccess::where('data_list_id', $base->id)->where('user_id', $id)->exists())->count() : null;

            return [
                $u->name.($u->isActive() ? '' : ' (suspendida)'),
                ucfirst($u->salesRole()),
                $base ? 'Sí' : 'Aún no abre Ventas',
                $base ? (string) SalesLead::where('data_list_id', $base->id)->count() : '—',
                $base ? ($missing ? "Faltan {$missing} supervisor(es)" : 'Completo').($base->org_key ? '' : ' · sin organización') : '—',
            ];
        })->values()->all();
        table(['Persona', 'Rol', 'Base Leads', 'Prospectos', 'Sellos'], $rows);
        info('Los sellos faltantes se completan solos cuando el dueño de la base o un supervisor abre Ventas.');

        return self::SUCCESS;
    }
}
