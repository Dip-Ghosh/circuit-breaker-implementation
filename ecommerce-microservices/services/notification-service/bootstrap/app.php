<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\InternalOnly;
use App\Http\Middleware\RequireRole;
use App\Shared\Exceptions\ServiceException;
use App\Shared\Resilience\CircuitOpenException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->trustProxies(at: '*');
        $middleware->alias([
            'jwt' => AuthenticateJwt::class,
            'role' => RequireRole::class,
            'internal' => InternalOnly::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);

        $exceptions->render(function (ServiceException $e) {
            return response()->json(array_filter([
                'message' => $e->getMessage(),
                'errors' => $e->errors ?: null,
            ]), $e->status);
        });

        $exceptions->render(fn (CircuitOpenException $e) => response()->json([
            'message' => 'A dependency is temporarily unavailable. Please try again shortly.',
        ], 503));

        $exceptions->dontReport([ServiceException::class]);
    })->create();
