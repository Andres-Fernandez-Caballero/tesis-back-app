<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fase 4 (A1): en producción los links (mails, redirecciones) usan siempre APP_URL.
        if ($this->app->isProduction()) {
            \Illuminate\Support\Facades\URL::forceRootUrl(config('app.url'));

            // Detrás de la CDN de Hostinger Laravel recibe http: el esquema sale de APP_URL.
            if (str_starts_with((string) config('app.url'), 'https://')) {
                \Illuminate\Support\Facades\URL::forceScheme('https');
            }
        }

        // Fase 4 (A2), CU001/CU004: además del límite por IP, un límite por email para que
        // no se pueda probar contraseñas o códigos de una cuenta desde muchas IPs.
        \Illuminate\Support\Facades\RateLimiter::for('credenciales-por-email', function (\Illuminate\Http\Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return $email === ''
                ? \Illuminate\Cache\RateLimiting\Limit::none()
                : \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by($request->route()?->getName().'|'.$email);
        });
    }
}
