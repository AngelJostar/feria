<?php

use App\Http\Middleware\VerifyAccountSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(HandleCors::class);
        $middleware->redirectGuestsTo(fn () => route('login', ['returnTo' => '/seguridad']));
        $middleware->web(append: [VerifyAccountSession::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['currentPassword', 'newPassword', 'confirmPassword', 'apiKey', 'entitySecret']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/mobile/*') || $request->expectsJson(),
        );
    })->create();
