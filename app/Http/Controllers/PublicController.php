<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\View\View;

class PublicController extends Controller
{
    /** Color de marca como hoja de estilo (compatible con la política CSP sin estilos en línea). */
    public function brandCss(): Response
    {
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) config('empresa.color')) ? config('empresa.color') : '#1f5fbf';

        return response(":root{--brand:{$color};}", 200, [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /** Política de tratamiento de datos personales (art. 14 ter, Ley 19.628 reformada). */
    public function privacy(): View
    {
        return view('legal.privacidad');
    }
}
