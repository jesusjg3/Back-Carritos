<?php

use App\Exceptions\DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        channels: __DIR__.'/../routes/channels.php',
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'is_active' => \App\Http\Middleware\CheckActiveUser::class,
            'driver_access' => \App\Http\Middleware\CheckDriverAccess::class,
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'permission' => \App\Http\Middleware\CheckPermission::class,
        ]);

        // Configurar CORS para todas las rutas API (Nota: statefulApi habilitaba Sanctum, lo cual interfiere con JWT en localhost)
        // $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        // `error` is what most clients read, `message` what Laravel validation clients read: send both.
        $exceptions->render(fn (DomainException $exception) => response()->json([
            'error' => $exception->getMessage(),
            'message' => $exception->getMessage(),
        ], $exception->httpStatus()));

        $exceptions->render(fn (ModelNotFoundException $exception) => response()->json([
            'error' => DomainException::RESOURCE_NOT_FOUND_MESSAGE,
            'message' => DomainException::RESOURCE_NOT_FOUND_MESSAGE,
        ], 404));

        $exceptions->render(function (Throwable $throwable, Request $request) {
            $keepsFrameworkResponse = $throwable instanceof HttpExceptionInterface
                || $throwable instanceof ValidationException
                || $throwable instanceof AuthenticationException
                || $throwable instanceof AuthorizationException;

            if ($keepsFrameworkResponse || !($request->is('api/*') || $request->expectsJson())) {
                return null;
            }

            // The full detail is already logged by the default reporter; clients only get a generic message.
            return response()->json([
                'error' => DomainException::GENERIC_SERVER_ERROR_MESSAGE,
                'message' => DomainException::GENERIC_SERVER_ERROR_MESSAGE,
            ], 500);
        });
    })->create();
