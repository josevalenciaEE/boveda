<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CalendarInvitation;
use App\Models\User;
use App\Notifications\InvitacionCalendarioResuelta;
use App\Notifications\CuentaEliminada;
use App\Notifications\CuentaReactivada;
use App\Notifications\CuentaSuspendida;
use App\Services\InvitationService;
use App\Support\AccountGuards;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;
use RuntimeException;

/**
 * Administración de perfiles. El administrador gestiona cuentas (nombre, correo, rol, estado),
 * nunca contraseñas ni contenido de la bóveda: no puede verlos.
 */
class UserController extends Controller
{
    public function index(): View
    {
        $users = User::orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'invited' THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->withCount('ownedItems')
            ->get();

        $requests = CalendarInvitation::where('status', CalendarInvitation::PENDING)->with('requester:id,name')->oldest()->get();

        return view('admin.usuarios.index', ['users' => $users, 'calendarRequests' => $requests]);
    }

    /** Aprueba invitar a una persona externa a la agenda de un usuario: crea su cuenta y envía la activación. */
    public function approveCalendarInvitation(Request $request, CalendarInvitation $invitation, InvitationService $invitations): RedirectResponse
    {
        if ($invitation->status !== CalendarInvitation::PENDING) {
            return back()->withErrors(['general' => 'La solicitud ya fue resuelta.']);
        }
        $existing = User::findByEmail($invitation->email);
        try {
            if (! $existing || $existing->status === User::STATUS_INVITED) {
                $invitations->invite($invitation->name, $invitation->email, false, $request->user());
            }
        } catch (RuntimeException $e) {
            return back()->withErrors(['general' => $e->getMessage()]);
        }
        $user = User::findByEmail($invitation->email);
        $invitation->forceFill([
            'status' => CalendarInvitation::APPROVED, 'user_id' => $user?->id,
            'resolved_by' => $request->user()->id, 'resolved_at' => now(),
        ])->save();
        Audit::log('calendario.invitacion_aprobada', $invitation->requester, ['invitado' => $invitation->name], $request->user());
        $invitation->requester?->notify(new InvitacionCalendarioResuelta($invitation->name, true));

        return back()->with('ok', $existing && $existing->isActive()
            ? "{$invitation->name} ya tenía cuenta activa: {$invitation->requester?->name} completará el acceso al abrir su calendario."
            : "Se envió la invitación a {$invitation->email}. Al activar su cuenta podrá ver la agenda de {$invitation->requester?->name}.");
    }

    public function rejectCalendarInvitation(Request $request, CalendarInvitation $invitation): RedirectResponse
    {
        if ($invitation->status !== CalendarInvitation::PENDING) {
            return back()->withErrors(['general' => 'La solicitud ya fue resuelta.']);
        }
        $invitation->forceFill(['status' => CalendarInvitation::REJECTED, 'resolved_by' => $request->user()->id, 'resolved_at' => now()])->save();
        Audit::log('calendario.invitacion_rechazada', $invitation->requester, ['invitado' => $invitation->name], $request->user());
        $invitation->requester?->notify(new InvitacionCalendarioResuelta($invitation->name, false));

        return back()->with('ok', "Se rechazó la invitación de {$invitation->name}.");
    }

    public function store(Request $request, InvitationService $invitations): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'is_admin' => ['nullable', 'boolean'],
        ]);

        try {
            $invitations->invite($data['name'], $data['email'], (bool) ($data['is_admin'] ?? false), $request->user());
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['email' => $e->getMessage()]);
        }

        return back()->with('ok', "Se envió la invitación a {$data['email']}. Debe activarla dentro de ".config('boveda.invitation_ttl_hours').' horas.');
    }

    public function edit(User $user): View
    {
        return view('admin.usuarios.editar', ['u' => $user]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $me = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'is_admin' => ['nullable', 'boolean'],
        ]);
        $makeAdmin = (bool) ($data['is_admin'] ?? false);

        $other = User::findByEmail($data['email']);
        if ($other && $other->id !== $user->id) {
            return back()->withInput()->withErrors(['email' => 'Ya existe otra cuenta con ese correo.']);
        }
        if ($user->is_admin && ! $makeAdmin) {
            if ($user->id === $me->id) {
                return back()->withInput()->withErrors(['is_admin' => 'No puedes quitarte el rol de administrador a ti mismo.']);
            }
            if (AccountGuards::isLastActiveAdmin($user)) {
                return back()->withInput()->withErrors(['is_admin' => 'Debe quedar al menos un administrador activo.']);
            }
        }

        $changes = [];
        foreach (['name' => $data['name'], 'email' => $data['email'], 'is_admin' => $makeAdmin] as $field => $value) {
            if ($user->{$field} != $value) {
                $changes[] = $field;
            }
        }
        // al ascender a administrador con módulos ya asignados, se suman solo los de administración
        // (se respetan los módulos normales que se le hayan quitado)
        if ($makeAdmin && ! $user->is_admin && is_array($user->modules)) {
            $adminOnly = array_keys(array_filter(\App\Support\Modules::all(), fn ($m) => $m['admin'] && $m['default']));
            $user->modules = array_values(array_unique(array_merge($user->modules, $adminOnly)));
        }
        $user->fill(['name' => $data['name'], 'email' => $data['email'], 'is_admin' => $makeAdmin])->save();
        Audit::log('usuario.editado', $user, ['campos' => $changes], $me);

        return redirect()->route('admin.usuarios')->with('ok', "Se actualizó el perfil de {$user->name}.");
    }

    public function suspend(Request $request, User $user): RedirectResponse
    {
        $me = $request->user();
        if ($user->id === $me->id) {
            return back()->withErrors(['general' => 'No puedes suspender tu propia cuenta.']);
        }
        if (AccountGuards::isLastActiveAdmin($user)) {
            return back()->withErrors(['general' => 'No puedes suspender al único administrador activo.']);
        }
        if (! $user->isActive()) {
            return back()->withErrors(['general' => 'Solo se pueden suspender cuentas activas.']);
        }

        $user->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        AccountGuards::closeSessions($user);
        Audit::log('usuario.suspendido', $user, [], $me);
        $user->notify(new CuentaSuspendida);

        return back()->with('ok', "Se suspendió a {$user->name}. Su sesión abierta se cerró.");
    }

    public function reactivate(Request $request, User $user): RedirectResponse
    {
        if ($user->status !== User::STATUS_SUSPENDED) {
            return back()->withErrors(['general' => 'La cuenta no está suspendida.']);
        }
        $user->forceFill(['status' => User::STATUS_ACTIVE])->save();
        Audit::log('usuario.reactivado', $user, [], $request->user());
        $user->notify(new CuentaReactivada);

        return back()->with('ok', "Se reactivó a {$user->name}.");
    }

    public function resend(Request $request, User $user, InvitationService $invitations): RedirectResponse
    {
        if ($user->status !== User::STATUS_INVITED) {
            return back()->withErrors(['general' => 'Solo se reenvía la invitación a cuentas que aún no se activan.']);
        }
        try {
            $invitations->invite($user->name, $user->email, $user->is_admin, $request->user());
        } catch (RuntimeException $e) {
            return back()->withErrors(['general' => $e->getMessage()]);
        }

        return back()->with('ok', "Se reenvió la invitación a {$user->email}. El enlace anterior dejó de funcionar.");
    }

    /** Supresión definitiva (Ley 21.719): borra la cuenta y sus productos; la auditoría se conserva sin el vínculo. */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $me = $request->user();
        if ($user->id === $me->id) {
            return back()->withErrors(['general' => 'No puedes eliminar tu propia cuenta desde aquí.']);
        }
        if (AccountGuards::isLastActiveAdmin($user)) {
            return back()->withErrors(['general' => 'No puedes eliminar al único administrador activo.']);
        }
        if (AccountGuards::isOnlyOrganizationKeyHolder($user)) {
            return back()->withErrors(['general' => "{$user->name} es el único custodio de la llave de recuperación de la organización. Si se elimina, nadie podrá recuperar cuentas. La entrega de custodia a otro administrador llega en la próxima fase."]);
        }

        if ($blocker = AccountGuards::salesBlocker($user)) {
            return back()->withErrors(['general' => $blocker]);
        }

        $name = $user->name;
        $email = $user->email;
        $items = $user->ownedItems()->count();
        $wasActive = $user->status !== User::STATUS_INVITED;

        DB::transaction(function () use ($user, $me, $items) {
            Audit::log('usuario.eliminado', $user, ['productos' => $items], $me);
            AccountGuards::closeSessions($user);
            $user->delete(); // cascada: productos, accesos compartidos, invitaciones, consentimientos, dispositivos
        });

        if ($wasActive) {
            Notification::route('mail', $email)->notify(new CuentaEliminada($name, porAdmin: true));
        }

        return redirect()->route('admin.usuarios')->with('ok', "Se eliminó la cuenta de {$name} y sus {$items} producto(s).");
    }
}
