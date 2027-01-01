<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\LabelOverrides;
use App\Services\Policy\PolicyAdmin;
use App\Services\Policy\PolicySimulator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Mobile / integrations: the dry-run simulator (HR head only) and the resort's display labels (everyone). */
class PolicyToolsController extends Controller
{
    public function simulate(Request $request)
    {
        $user = Auth::guard('api')->user();
        abort_unless(PolicyAdmin::isHrHead($user), 403, 'Only the HR head can run policy simulations.');
        $request->validate(['drafts' => 'nullable|array', 'chain' => 'nullable|array', 'employee_ids' => 'nullable|array']);
        return response()->json(['success' => true, 'data' => PolicySimulator::simulate((int) $user->resort_id, (array) $request->input('drafts', []),
            $request->input('chain'), (array) $request->input('employee_ids', []))]);
    }

    public function labels()
    {
        $resortId = (int) Auth::guard('api')->user()->resort_id;
        $map = LabelOverrides::map($resortId);
        return response()->json(['success' => true, 'data' => [
            'ranks' => array_map(fn ($r) => $r['label'], LabelOverrides::ranks($resortId)),
            'modules' => DB::table('modules')->where('status', 'Active')->pluck('module_name', 'id')->map(fn ($n, $id) => $map['module'][$id] ?? $n),
            'pages' => (object) $map['page'],
        ]]);
    }
}
