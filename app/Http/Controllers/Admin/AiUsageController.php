<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Super-admin "AI Usage": calls, cache hits, tokens and cost per resort for one month, by feature (ai_usage). Read-only; Resorts › View (CheckAdminModuleAccess 'ai-usage'). */
class AiUsageController extends Controller
{
    public function index(Request $request)
    {
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('month')) ? $request->query('month') : now()->format('Y-m');
        $from = Carbon::createFromFormat('Y-m-d', $month . '-01')->startOfDay();

        $rows = DB::table('ai_usage')
            ->whereBetween('created_at', [$from, $from->copy()->endOfMonth()])
            ->selectRaw('resort_id, feature, SUM(cache_hit = 0) calls, SUM(cache_hit = 1) cache_hits, SUM(status = \'error\') errors,
                SUM(prompt_tokens) prompt_tokens, SUM(completion_tokens) completion_tokens, SUM(cached_tokens) cached_tokens, SUM(cost_usd) cost_usd')
            ->groupBy('resort_id', 'feature')->orderBy('feature')->get()
            ->groupBy(fn ($r) => (int) $r->resort_id);

        $names = DB::table('resorts')->whereIn('id', $rows->keys())->pluck('resort_name', 'id');

        return view('admin.ai_usage.index', compact('rows', 'names', 'month'));
    }
}
