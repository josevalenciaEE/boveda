<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VaultController extends Controller
{
    public function index(): View
    {
        return view('boveda.index', ['config' => [
            'keys_url' => route('cuenta.llaves'),
            'auto_lock_minutes' => config('boveda.auto_lock_minutes'),
        ]]);
    }

    /** Material cifrado para desbloquear la bóveda en el navegador (p. ej. tras recargar la página). */
    public function keys(Request $request): JsonResponse
    {
        return response()
            ->json($request->user()->keyMaterial())
            ->header('Cache-Control', 'no-store');
    }
}
