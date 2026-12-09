<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\AvisoProspecto;
use App\Support\Seguimientos;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Enlace "date de baja" de los correos al cliente. Firmado (no se puede fabricar para otro correo) y sin sesión.
 * GET muestra la confirmación (los antivirus de correo abren enlaces: no basta con abrirlo); POST confirma,
 * también desde el botón "Cancelar suscripción" del cliente de correo (List-Unsubscribe-Post).
 */
class BajaController extends Controller
{
    public function show(Request $request, string $h): Response
    {
        abort_unless(preg_match('/^[0-9a-f]{64}$/', $h), 404);

        return response()->view('buzon.baja', ['hecho' => false, 'accion' => $request->fullUrl()])->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request, string $h): Response
    {
        abort_unless(preg_match('/^[0-9a-f]{64}$/', $h), 404);
        $p = $request->query('p');
        $lead = Seguimientos::baja($h, is_string($p) && preg_match('/^[0-9a-f-]{36}$/', $p) ? $p : null);
        if ($lead && ($owner = User::find($lead->list?->owner_id)) && $owner->isActive() && ($owner->sales_alerts ?? true)) {
            $owner->notify(new AvisoProspecto('baja', '', $lead->resumen(), $lead->enlace()));
        }

        return response()->view('buzon.baja', ['hecho' => true, 'accion' => null])->header('Cache-Control', 'no-store');
    }
}
