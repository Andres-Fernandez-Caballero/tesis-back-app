<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Fase 4 (A1/A2): X-Forwarded-* solo se acepta de los proxies listados en TRUSTED_PROXIES
        // (por ejemplo, el balanceador de producción). Sin la variable no se confía en ninguno:
        // así nadie falsea su IP para esquivar el límite de intentos ni cambia el host de los links.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
        $middleware->trustHosts(); // en producción solo se acepta el host de APP_URL
        $middleware->appendToGroup('api', \App\Http\Middleware\RejectBannedUsers::class);
        // Usuario ya logueado que entra a /login: llevarlo a su panel según el rol
        $middleware->redirectUsersTo(function (\Illuminate\Http\Request $request) {
            $user = $request->user();

            return match (true) {
                (bool) $user?->hasRole(\App\Enums\Role::ADMIN->value) => '/admin',
                (bool) $user?->hasAnyRole([\App\Enums\Role::SPA_OWNER->value, \App\Enums\Role::MASSAGE_THERAPIST->value]) => '/app',
                default => '/',
            };
        });
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
