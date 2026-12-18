<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Resort;
use App\Services\Policy\StarterPacks;
use Illuminate\Http\Request;

/** Super-admin: preview (dry run) and apply an industry starter pack to a resort. AdminSecurity audits the apply. */
class StarterPackController extends Controller
{
    private function input(Request $request): array
    {
        $request->validate(['pack' => 'required|in:' . implode(',', array_keys(StarterPacks::PACKS)), 'force' => 'nullable|boolean']);
        return [(string) $request->pack, $request->boolean('force')];
    }

    public function preview(Request $request, $resort_id)
    {
        $resort = Resort::findOrFail($resort_id);
        [$pack, $force] = $this->input($request);
        return response()->json(['success' => true, 'plan' => StarterPacks::plan($resort->id, $pack, $force)]);
    }

    public function apply(Request $request, $resort_id)
    {
        $resort = Resort::findOrFail($resort_id);
        [$pack, $force] = $this->input($request);
        $plan = StarterPacks::apply($resort->id, $pack, $force);
        $n = count(array_filter($plan, fn ($c) => in_array($c['action'], ['add', 'overwrite', 'remove'], true)));
        return response()->json(['success' => true, 'msg' => "Starter pack applied: {$n} change(s).", 'plan' => $plan]);
    }
}
