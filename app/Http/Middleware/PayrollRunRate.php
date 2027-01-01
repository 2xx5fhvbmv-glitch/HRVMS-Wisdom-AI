<?php

namespace App\Http\Middleware;

use App\Models\Payroll;
use App\Models\ResortSiteSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Settings audit M3: while a payroll run is opened, calculated, approved or exported, every read of the exchange rate
 * and currency gives the run's own (stored when the run was made), not today's setting.
 */
class PayrollRunRate
{
    public function handle(Request $request, Closure $next)
    {
        $id = $request->route('payroll_id') ?? $request->route('payrollId') ?? $request->route('id')
            ?? $request->input('payroll_id') ?? $request->input('payrollId');
        if (is_string($id) && !ctype_digit($id)) {
            $id = base64_decode($id, true);   // some links carry the id encoded
        }
        $run = is_scalar($id) && ctype_digit((string) $id)
            ? Payroll::where('resort_id', Auth::guard('resort-admin')->user()->resort_id ?? 0)->find($id) : null;

        return ResortSiteSettings::withRun($run, fn () => $next($request));
    }
}
