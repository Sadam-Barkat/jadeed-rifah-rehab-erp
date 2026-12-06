<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Shared hosting often hits MySQL "Too many connections".
 * Warm the connection with short retries before handling the request.
 */
class EnsureDatabaseReady
{
    public function handle(Request $request, Closure $next): Response
    {
        $last = null;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                DB::connection()->getPdo();

                return $next($request);
            } catch (Throwable $e) {
                $last = $e;
                if (! $this->isBusyConnection($e) || $attempt === 3) {
                    break;
                }

                DB::purge();
                usleep(250000 * $attempt);
            }
        }

        if ($last && $this->isBusyConnection($last)) {
            return response()->json([
                'message' => 'Database is busy. Please try again.',
                'code' => 'DB_BUSY',
            ], 503);
        }

        throw $last;
    }

    private function isBusyConnection(Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Too many connections')
            || str_contains($message, 'SQLSTATE[08004]')
            || str_contains($message, 'SQLSTATE[HY000] [1040]')
            || str_contains($message, 'server has gone away')
            || str_contains($message, 'Connection refused');
    }
}
