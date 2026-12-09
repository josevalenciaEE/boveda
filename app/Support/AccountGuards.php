<?php

namespace App\Support;

use App\Models\OrganizationKey;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Reglas que protegen la continuidad de la organización al suspender o eliminar cuentas. */
final class AccountGuards
{
    public static function isLastActiveAdmin(User $user): bool
    {
        return $user->is_admin && $user->isActive()
            && User::active()->where('is_admin', true)->count() <= 1;
    }

    public static function isOnlyOrganizationKeyHolder(User $user): bool
    {
        $org = OrganizationKey::current();
        if (! $org) {
            return false;
        }
        $holders = $org->holders()->pluck('user_id');

        return $holders->count() === 1 && (int) $holders->first() === (int) $user->id;
    }

    /** Motivo por el que la cuenta no puede eliminarse, o null si se puede. */
    public static function deletionBlocker(User $user): ?string
    {
        if (self::isLastActiveAdmin($user)) {
            return 'Eres el único administrador activo. Asigna el rol de administrador a otra persona antes de eliminar tu cuenta.';
        }
        if (self::isOnlyOrganizationKeyHolder($user)) {
            return 'Eres el único custodio de la llave de recuperación de la organización. Si eliminas tu cuenta, nadie podrá recuperar accesos. La entrega de custodia a otro administrador llega en la próxima fase.';
        }

        return self::salesBlocker($user, true);
    }

    /** Prospectos de Ventas que se perderían al eliminar la cuenta (su base Leads se borra con ella). */
    public static function salesBlocker(User $user, bool $self = false): ?string
    {
        $n = (int) \App\Models\DataList::where('owner_id', $user->id)->where('kind', 'leads')->sum('record_count');
        if ($n === 0) {
            return null;
        }
        $quien = $self ? 'Tienes' : $user->name.' tiene';

        return "{$quien} {$n} prospecto(s) en Ventas. Un supervisor (o un administrador con la llave de la organización) debe reasignarlos antes de eliminar la cuenta.";
    }

    public static function closeSessions(User $user, ?string $exceptSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }
        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->when($exceptSessionId, fn ($q) => $q->where('id', '!=', $exceptSessionId))
            ->delete();
    }
}
