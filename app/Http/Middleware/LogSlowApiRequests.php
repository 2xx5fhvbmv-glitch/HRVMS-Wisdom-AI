<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Logs every mobile API request slower than SLOW_API_MS (default 1000 ms) to storage/logs/slow-api-*.log:
 * route, time, query count and the slowest query. Measurement only; it never changes the response.
 */
class LogSlowApiRequests
{
    private static int $queries = 0;
    private static array $slowest = [0.0, ''];
    private static ?int $listeningApp = null;

    public function handle(Request $request, Closure $next)
    {
        if (self::$listeningApp !== spl_object_id(app())) { // one listener per app instance, not per request
            self::$listeningApp = spl_object_id(app());
            DB::listen(function ($q) {
                self::$queries++;
                if ($q->time > self::$slowest[0]) {
                    self::$slowest = [$q->time, $q->sql];
                }
            });
        }
        self::$queries = 0;
        self::$slowest = [0.0, ''];
        $start = microtime(true);

        $response = $next($request);
        $queries = self::$queries;
        $slowest = self::$slowest;

        $ms = (int) round((microtime(true) - $start) * 1000);
        if ($ms >= (int) config('logging.slow_api_ms', 1000)) {
            try {
                Log::channel('slow_api')->info('slow api', [
                    'method' => $request->method(),
                    'route' => optional($request->route())->uri() ?? $request->path(),
                    'ms' => $ms,
                    'queries' => $queries,
                    'slowest_query_ms' => (int) $slowest[0],
                    'slowest_query' => mb_substr($slowest[1], 0, 300),
                    'status' => $response->getStatusCode(),
                    // a grievance call never names its caller: the time would match an anonymous case
                    'user' => str_contains($request->path(), 'grievance') ? null : optional($request->user('api'))->id,
                ]);
            } catch (\Throwable $e) {
                // logging must never break the request
            }
        }
        return $response;
    }
}
