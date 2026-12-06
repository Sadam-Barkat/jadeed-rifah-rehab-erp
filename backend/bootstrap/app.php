<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// cPanel: /api/index.php → pathInfo is /login (prefix must be empty)
// Local: /index.php → keep default "api" prefix
$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$apiPrefix = str_contains($scriptName, '/api/') ? '' : 'api';

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: $apiPrefix,
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
            \App\Http\Middleware\EnsureDatabaseReady::class,
        ]);

        $middleware->alias([
            'module' => \App\Http\Middleware\EnsureModuleAccess::class,
            'admin' => \App\Http\Middleware\EnsureAdminRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApiRequest = function (Request $request): bool {
            return $request->expectsJson()
                || $request->is('api/*')
                || str_starts_with($request->path(), 'api/')
                || str_starts_with($request->getBasePath(), '/api')
                || str_contains((string) $request->header('Accept', ''), 'application/json');
        };

        $isDbBusy = function (\Throwable $e): bool {
            $message = $e->getMessage();

            return str_contains($message, 'Too many connections')
                || str_contains($message, 'SQLSTATE[08004]')
                || str_contains($message, 'SQLSTATE[HY000] [1040]')
                || str_contains($message, 'server has gone away')
                || str_contains($message, 'Connection refused');
        };

        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $isApiRequest($request));

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApiRequest) {
            if ($isApiRequest($request)) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            return null;
        });

        $exceptions->render(function (\Throwable $e, Request $request) use ($isApiRequest, $isDbBusy) {
            if (! $isApiRequest($request)) {
                return null;
            }

            if ($e instanceof ValidationException || $e instanceof AuthenticationException) {
                return null;
            }

            if ($isDbBusy($e)) {
                return response()->json([
                    'message' => 'Database is busy. Please try again.',
                    'code' => 'DB_BUSY',
                ], 503);
            }

            if ($e instanceof HttpExceptionInterface) {
                $message = $e->getMessage() ?: 'Request failed';

                return response()->json(['message' => $message], $e->getStatusCode());
            }

            if (! config('app.debug')) {
                return response()->json([
                    'message' => 'Server error. Please try again later.',
                ], 500);
            }

            return null;
        });
    })->create();
