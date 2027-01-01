<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Client CR Part 2: Super Admin > Groups. A group owns several organizations; each organization's HR can then charge part
 * of an employee's cost to another organization of the same group (Payroll > Cost Sharing). Nothing else is shared.
 */
class CompanyGroupController extends Controller
{
    public function index()
    {
        $groups = DB::table('company_groups')->orderBy('name')->get();
        $orgs = DB::table('resorts')->whereNull('deleted_at')->orderBy('resort_name')->get(['id', 'resort_name', 'company_group_id']);
        $groups->each(fn ($g) => $g->orgs = $orgs->where('company_group_id', $g->id)->pluck('resort_name')->all());
        return view('admin.company_groups.index', compact('groups', 'orgs'));
    }

    public function save(Request $request, $id = null)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120', Rule::unique('company_groups', 'name')->ignore($id)]]);
        $row = ['name' => trim($data['name']), 'updated_at' => now()];
        if ($id) {
            abort_unless(DB::table('company_groups')->where('id', $id)->exists(), 404);
            DB::table('company_groups')->where('id', $id)->update($row);
        } else {
            DB::table('company_groups')->insert($row + ['created_at' => now()]);
        }
        return redirect()->route('admin.company_groups.index')->with('success', 'Group saved.');
    }

    /** Put an organization in a group (or take it out). Splits that would now cross groups are removed. */
    public function assign(Request $request)
    {
        $data = $request->validate([
            'resort_id' => ['required', 'integer', Rule::exists('resorts', 'id')->whereNull('deleted_at')],
            'company_group_id' => ['nullable', 'integer', 'exists:company_groups,id'],
        ]);
        $rid = (int) $data['resort_id'];
        $gid = $data['company_group_id'] ?? null;

        DB::transaction(function () use ($rid, $gid) {
            DB::table('resorts')->where('id', $rid)->update(['company_group_id' => $gid]);
            $sameGroup = $gid ? DB::table('resorts')->where('company_group_id', $gid)->pluck('id')->all() : [];
            DB::table('employee_cost_splits')
                ->where(fn ($q) => $q->where('resort_id', $rid)->whereNotIn('target_resort_id', $sameGroup))
                ->orWhere(fn ($q) => $q->where('target_resort_id', $rid)->whereNotIn('resort_id', $sameGroup))
                ->delete();
        });
        return redirect()->route('admin.company_groups.index')->with('success', 'Organization group updated.');
    }
}
