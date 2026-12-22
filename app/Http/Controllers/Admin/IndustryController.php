<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Policy\StarterPacks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Client CR 7: Super Admin > Industries. A list the super admin keeps; an industry may suggest a starter pack, which is
 * only pre-selected on the client's permissions page — choosing an industry never applies anything.
 */
class IndustryController extends Controller
{
    public function index()
    {
        $industries = DB::table('industries')->orderBy('name')->get()
            ->each(fn ($i) => $i->clients = DB::table('resorts')->where('industry_id', $i->id)->whereNull('deleted_at')->count());
        return view('admin.industries.index', ['industries' => $industries, 'packs' => array_map(fn ($p) => $p['label'], StarterPacks::PACKS)]);
    }

    public function save(Request $request, $id = null)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('industries', 'name')->ignore($id)],
            'starter_pack' => ['nullable', Rule::in(array_keys(StarterPacks::PACKS))],
            'is_active' => 'nullable|boolean',
        ]);
        $row = ['name' => trim($data['name']), 'starter_pack' => $data['starter_pack'] ?? null, 'is_active' => $request->boolean('is_active', true), 'updated_at' => now()];
        if ($id) {
            abort_unless(DB::table('industries')->where('id', $id)->update($row) || DB::table('industries')->where('id', $id)->exists(), 404);
        } else {
            DB::table('industries')->insert($row + ['created_at' => now()]);
        }
        return redirect()->route('admin.industries.index')->with('success', 'Industry saved.');
    }
}
