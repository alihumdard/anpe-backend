<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permission' => \App\Http\Middleware\EnsurePermission::class,
        ]);

        // Without this, an unauthenticated API call is answered by building
        // a redirect to a "login" route. This application is API-only and
        // defines none, so the redirect threw and the caller got a 500.
        // Returning null keeps the exception unredirected, so it surfaces as
        // the 401 the renderer below produces.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A signed-out call to a protected endpoint answered 500, not 401:
        // Laravel's handler builds a redirect to a "login" route before it
        // renders anything, and an API-only app defines no such route, so
        // the redirect itself threw. Section 8.1 asks for clear error codes,
        // and the client cannot tell "sign in again" from "the server broke"
        // when both arrive as a 500.
        $exceptions->render(function (AuthenticationException $e, Request $request): ?JsonResponse {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json(
                ['message' => 'Authentification requise.'],
                401,
            );
        });
    })->create();
