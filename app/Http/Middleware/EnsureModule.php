<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Uso: ->middleware('modulo:calendario'). Sin el módulo asignado, 403 (queda en Auditoría → Seguridad). */
class EnsureModule
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $user = $request->user();
        abort_unless($user && $user->hasModule($module), 403, 'No tienes acceso a este módulo. Pídeselo a un administrador.');

        return $next($request);
    }
}
