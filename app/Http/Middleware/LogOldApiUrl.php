<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Put on an API address that has a newer twin: writes one line a day per address to storage/logs/old-api-urls.log,
 * so the owner can see whether the mobile app still calls it. Address only, nothing about the caller.
 */
class LogOldApiUrl
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $address = $request->method() . ' ' . $request->route()->uri();
            if (Cache::add('old_api_url:' . now()->toDateString() . ':' . $address, 1, now()->addDay())) {
                Log::channel('old_api_urls')->info($address);
            }
        } catch (\Throwable $e) {
            // logging must never break the request
        }
        return $next($request);
    }
}
