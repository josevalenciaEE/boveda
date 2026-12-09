<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DataList;
use App\Models\DataListAccess;
use App\Models\User;
use App\Support\Audit;
use App\Support\Modules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Asignar módulos: qué secciones ve y usa cada persona. Quitar un módulo no borra datos:
 * la persona deja de ver la sección y sus datos se conservan (cifrados) por si se le vuelve a asignar.
 */
class ModuleController extends Controller
{
    public function index(): View
    {
        $users = User::whereIn('status', [User::STATUS_ACTIVE, User::STATUS_INVITED, User::STATUS_SUSPENDED])
            ->orderByDesc('is_admin')->orderBy('name')->get();

        return view('admin.modulos.index', ['users' => $users, 'modules' => Modules::all()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'modulos' => ['present', 'array'],
            'modulos.*' => ['array'],
            'modulos.*.*' => ['nullable', 'string'],
            // rol dentro del módulo Ventas
            'ventas_rol' => ['nullable', 'array'],
            'ventas_rol.*' => ['nullable', 'in:vendedor,supervisor'],
        ]);
        $me = $request->user();
        $changed = 0;

        foreach (User::whereIn('id', array_keys($data['modulos']))->get() as $user) {
            $wanted = array_values(array_intersect(array_keys(Modules::all()), (array) ($data['modulos'][$user->id] ?? [])));
            // los módulos de administración solo se asignan a cuentas con rol Administrador
            $wanted = array_values(array_filter($wanted, fn ($k) => Modules::allowedFor($k, (bool) $user->is_admin)));
            $before = $user->moduleKeys();
            $roleBefore = $user->salesRole();
            $role = in_array('ventas', $wanted, true) ? ($data['ventas_rol'][$user->id] ?? $user->sales_role ?? 'vendedor') : $user->sales_role;
            if ($wanted === $before && $role === ($user->sales_role ?? $role)) {
                continue;
            }
            $user->forceFill(['modules' => $wanted, 'sales_role' => $role])->save();
            $roleAfter = $user->salesRole();
            if ($wanted !== $before) {
                Audit::log('usuario.modulos', $user, [
                    'agregados' => array_values(array_diff($wanted, $before)),
                    'quitados' => array_values(array_diff($before, $wanted)),
                ], $me);
            }
            if ($roleAfter !== $roleBefore) {
                Audit::log('usuario.rol_ventas', $user, ['rol_de' => $roleBefore, 'rol_a' => $roleAfter], $me);
                // Las bases Leads solo se comparten con supervisores: quien deja de serlo pierde el acceso.
                // Quien pasa a serlo recibe las llaves cuando un vendedor o supervisor abra Ventas (sellado en su navegador).
                if ($roleAfter !== 'supervisor') {
                    DataListAccess::where('user_id', $user->id)
                        ->whereIn('data_list_id', DataList::where('kind', 'leads')->where('owner_id', '!=', $user->id)->select('id'))
                        ->delete();
                }
            }
            $changed++;
        }

        return redirect()->route('admin.modulos')->with('ok', $changed ? "Se actualizaron los módulos de {$changed} persona(s)." : 'No hubo cambios.');
    }
}
