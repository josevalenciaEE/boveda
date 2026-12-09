<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureDeviceToken;
use App\Http\Middleware\EnsureModule;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Audit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [SecurityHeaders::class]);
        $middleware->alias(['activo' => EnsureUserIsActive::class, 'admin' => EnsureAdmin::class, 'modulo' => EnsureModule::class, 'dispositivo' => EnsureDeviceToken::class]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => route($request->user()?->homeRoute() ?? 'login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Señales de seguridad para Auditoría → Seguridad (no altera la respuesta)
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            $event = match ($e->getStatusCode()) {
                403 => 'acceso.denegado',
                419 => 'csrf.invalido',
                429 => 'limite.excedido',
                default => null,
            };
            if ($event) {
                Audit::quiet($event, $request->user(), ['ruta' => $request->method().' '.$request->path()]);
            }

            return null;
        });
    })->create();
