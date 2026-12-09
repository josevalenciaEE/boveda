<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad. La CSP estricta es la principal defensa de la bóveda:
 * si se inyecta un script, podría leer la llave de bóveda en memoria.
 * En local se omite la CSP para permitir el servidor de desarrollo de Vite.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;

        $h->set('X-Content-Type-Options', 'nosniff');
        // El formulario del buzón se incrusta solo en los dominios configurados (config/buzon.php)
        $ancestors = (array) $request->attributes->get('frame_ancestors', []);
        if ($ancestors) {
            $h->remove('X-Frame-Options');
        } else {
            $h->set('X-Frame-Options', 'DENY');
        }
        $h->set('Referrer-Policy', $ancestors ? 'strict-origin' : 'no-referrer');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $h->set('Cross-Origin-Opener-Policy', 'same-origin');

        if (! app()->environment('local')) {
            $h->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src 'self'",
                "style-src 'self'",
                "img-src 'self' data:",
                "font-src 'self'",
                "connect-src 'self'",
                "form-action 'self'",
                'frame-ancestors '.($ancestors ? implode(' ', $ancestors) : "'none'"),
                "base-uri 'none'",
                "object-src 'none'",
            ]));
        }

        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Las páginas autenticadas no deben quedar en caché del navegador ni de proxies
        if ($request->user()) {
            $h->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
