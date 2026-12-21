<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Detrás de un proxy inverso (HTTPS → HTTP interno) confiar en
        // X-Forwarded-* para que Laravel sepa que la petición es HTTPS
        // y genere los enlaces de CSS/JS con https:// (si no, el
        // navegador bloquea el CSS por contenido mixto).
        $middleware->trustProxies(at: '*');
        $middleware->alias([
            'barber' => \App\Http\Middleware\EnsureBarber::class,
        ]);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
