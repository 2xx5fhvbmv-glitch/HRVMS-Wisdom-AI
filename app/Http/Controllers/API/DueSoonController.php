<?php

namespace App\Http\Controllers\API;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Models\Payroll;
use App\Models\PayrollConfig;
use App\Models\ResortAdmin;
use App\Services\Wisdom\ComputedDatasets;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * GET hr/due-soon?days=30 — deadlines in the next N days (today included), nearest first.
 * Route sits in the check.rank:HR,GM,HOD,EXCOM group. HR/GM (Common::hasFullDataAccess) see the
 * whole resort; HOD/EXCOM elsewhere see their own department (Common::getScopedDepartmentIds).
 * Payroll item only for payroll users (Common::canAccessPayroll).
 */
class DueSoonController extends Controller
{
    const DOCS = ['visa' => 'Visa', 'work_permit' => 'Work permit', 'insurance' => 'Medical insurance', 'medical' => 'Work permit medical'];

    public function index(Request $request)
    {
        $user = Auth::guard('api')->user();
        $emp = $user?->GetEmployee;
        if (!$emp) {
            return response()->json(['success' => false, 'status' => false, 'message' => 'Unauthorized'], 401);
        }

        $resortId = (int) $user->resort_id;
        $days = max(1, min(365, (int) $request->query('days', 30)));
        $from = Carbon::today()->toDateString();
        $to = Carbon::today()->addDays($days)->toDateString();
        $deptIds = Common::getScopedDepartmentIds($emp);   // null = whole resort
        $inWindow = fn ($d) => $d !== null && $d >= $from && $d <= $to;

        $items = [];   // [id, kind, title, action, due_date, employees.id|null, open]

        // Immigration documents — the expat-documents screen's own rules, via the Wisdom computed dataset.
        // L6: only people the Visa module is open to (HR, GM, Finance) see expat document dates.
        $docRows = !Common::canAccessVisa($emp) ? [] : array_filter(ComputedDatasets::expatDocuments($resortId, $deptIds),
            fn ($r) => $inWindow($r['visa_expiry']) || $inWindow($r['work_permit_expiry']) || $inWindow($r['insurance_expiry']) || $inWindow($r['medical_expiry']));
        $empIdByCode = $docRows
            ? DB::table('employees')->where('resort_id', $resortId)->whereNull('deleted_at')->whereIn('Emp_id', array_column($docRows, 'employee_id'))->pluck('id', 'Emp_id')
            : collect();
        foreach ($docRows as $r) {
            $id = $empIdByCode[$r['employee_id']] ?? null;
            if (!$id) {
                continue;
            }
            foreach (self::DOCS as $key => $label) {
                $d = $r[$key . '_expiry'];
                if ($inWindow($d)) {
                    $items[] = ["document-{$id}-{$key}", 'document', $label, 'expires', $d, $id, ['module' => 'visa', 'id' => $id]];
                }
            }
        }

        // Contract end + probation end (active staff, same scope).
        $scoped = fn () => DB::table('employees')->where('resort_id', $resortId)->whereNull('deleted_at')->where('status', 'Active')
            ->when($deptIds !== null, fn ($q) => $q->whereIn('Dept_id', $deptIds ?: [0]));
        foreach ($scoped()->whereBetween('contract_end_date', [$from, $to])->get(['id', 'contract_end_date']) as $e) {
            $d = Carbon::parse($e->contract_end_date)->toDateString();
            $items[] = ["contract-{$e->id}", 'contract', 'Contract', 'ends', $d, $e->id, ['module' => 'employee', 'id' => $e->id]];
        }
        foreach ($scoped()->whereIn('probation_status', ['Active', 'Extended'])->whereBetween('probation_end_date', [$from, $to])->get(['id', 'probation_end_date']) as $e) {
            $d = Carbon::parse($e->probation_end_date)->toDateString();
            $items[] = ["probation-{$e->id}", 'probation', 'Probation', 'ends', $d, $e->id, ['module' => 'probation', 'id' => $e->id]];
        }

        // Current payroll period close, unless that period's Permanent run is already locked.
        if (Common::canAccessPayroll($emp)) {
            $period = Common::getCurrentCutoffPeriod(PayrollConfig::where('resort_id', $resortId)->value('cutoff_day') ?? 1);
            $start = $period['start']->toDateString();
            $end = $period['end']->toDateString();
            $run = Payroll::where('resort_id', $resortId)->where('payroll_category', 'Permanent')
                ->where('start_date', $start)->where('end_date', $end)->first(['id', 'status']);
            if ($inWindow($end) && ($run->status ?? null) !== 'locked') {
                $title = 'Payroll ' . $period['start']->format('d M') . ' – ' . $period['end']->format('d M Y');
                $items[] = ["payroll-{$start}", 'payroll', $title, 'closes', $end, null, ['module' => 'payroll', 'id' => $run->id ?? null]];
            }
        }

        // Employee cards in one pass.
        $empIds = array_values(array_unique(array_filter(array_column($items, 5))));
        $people = $empIds
            ? DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->where('e.resort_id', $resortId)->whereIn('e.id', $empIds)
                ->get(['e.id', 'ra.id as user_id', 'ra.first_name', 'ra.last_name', 'ra.gender'])->keyBy('id')
            : collect();
        $pictures = $people->isNotEmpty() ? Common::getResortUserPicturesBatch($people->pluck('user_id')->all()) : [];
        $default = url(config('settings.default_picture'));

        $data = collect($items)->unique(0)->sortBy(fn ($i) => $i[4] . '|' . $i[0])->values()->map(function ($i) use ($people, $pictures, $default) {
            $p = $i[5] ? ($people[$i[5]] ?? null) : null;
            return [
                'id'       => $i[0],
                'kind'     => $i[1],
                'title'    => $i[2],
                'action'   => $i[3],
                'due_date' => $i[4],
                'employee' => $p ? [
                    'user_id'         => (int) $p->user_id,
                    'name'            => trim($p->first_name . ' ' . $p->last_name),
                    'gender'          => $p->gender,
                    'profile_picture' => $pictures[$p->user_id] ?? $default,
                ] : null,
                'open'     => $i[6],
            ];
        });

        return response()->json(['success' => true, 'status' => true, 'days' => $days, 'data' => $data]);
    }
}
