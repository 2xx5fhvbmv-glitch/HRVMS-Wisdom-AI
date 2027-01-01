<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;

/** Shop N5: a shopkeeper HR switched off is signed out at once (open session or "remember me" cookie). */
class ActiveShopkeeper
{
    public function handle($request, Closure $next)
    {
        $shopkeeper = Auth::guard('shopkeeper')->user();
        if (!$shopkeeper || $shopkeeper->is_active) {
            return $next($request);
        }

        Auth::guard('shopkeeper')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $request->expectsJson()
            ? response()->json(['success' => false, 'msg' => 'This account is switched off.', 'message' => 'This account is switched off.'], 401)
            : redirect()->route('shopkeeper.loginindex');
    }
}
