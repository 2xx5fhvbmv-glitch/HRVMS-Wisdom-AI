<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * Thrown when someone edits attendance / overtime of a payroll cycle that is closed
 * (Common::attendanceLockReason). Not an error: rendered as a 422 with the reason.
 */
class AttendancePeriodLockedException extends RuntimeException implements ShouldntReport
{
    public function render($request)
    {
        if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json(['success' => false, 'status' => false, 'message' => $this->getMessage(), 'msg' => $this->getMessage()], 422);
        }
        return back()->withErrors(['attendance' => $this->getMessage()])->with('error', $this->getMessage());
    }
}
