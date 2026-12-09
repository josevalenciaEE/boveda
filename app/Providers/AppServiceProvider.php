<?php

namespace App\Providers;

use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // En Hostinger la carpeta pública es public_html, fuera del proyecto (ver DESPLIEGUE.md)
        if ($path = config('boveda.public_path')) {
            $this->app->usePublicPath($path);
        }
    }

    public function boot(): void
    {
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }
    }
}
