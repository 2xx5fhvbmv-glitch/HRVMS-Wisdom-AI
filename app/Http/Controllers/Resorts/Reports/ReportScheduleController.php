<?php

namespace App\Http\Controllers\Resorts\Reports;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Http\Controllers\Controller;
use App\Services\Reports\ReportDistribution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Wave B: Reports › Scheduled reports — schedules of predefined reports (frequency, format, recipients) and the archive
 * of past runs. Anyone with Reports access manages their own schedules; full-access users (HR/GM) see the resort's.
 */
class ReportScheduleController extends Controller
{
    public function index(Request $request)
    {
        $this->gate();
        $admin = Auth::guard('resort-admin')->user();
        $full = Common::hasFullDataAccess();
        $schedules = DB::table('report_schedules')->where('resort_id', $admin->resort_id)
            ->when(!$full, fn ($q) => $q->where('created_by', $admin->id))->orderByDesc('id')->get();
        $runs = DB::table('report_runs')->where('resort_id', $admin->resort_id)
            ->whereIn('report_schedule_id', $schedules->pluck('id')->push(0))->orderByDesc('id')->limit(100)->get();
        $employees = DB::table('employees as e')->join('resort_admins as a', 'a.id', '=', 'e.Admin_Parent_id')
            ->where('e.resort_id', $admin->resort_id)->whereIn('e.status', ['Active', 'Probationary'])
            ->orderBy('a.first_name')->get(['e.id', 'e.Emp_id', 'a.first_name', 'a.last_name']);
        $prefill = $request->only(['group', 'report']) + ['filters' => json_encode($request->except(['group', 'report']))];
        $page_title = 'Scheduled reports';
        return view('resorts.reports.schedules.index', compact('schedules', 'runs', 'employees', 'prefill', 'page_title'));
    }

    public function store(Request $request)
    {
        $this->gate();
        $admin = Auth::guard('resort-admin')->user();
        $data = $request->validate([
            'report_group'   => 'required|string|max:30',
            'report_key'     => 'required|string|max:100|regex:/^[A-Za-z0-9_\-]+$/',
            'filters'        => 'nullable|json',
            'format'         => ['required', Rule::in(ReportDistribution::FORMATS)],
            'frequency'      => ['required', Rule::in(ReportDistribution::FREQUENCIES)],
            'employee_ids'   => 'nullable|array',
            'employee_ids.*' => [Rule::exists('employees', 'id')->where('resort_id', $admin->resort_id)],
            'emails'         => 'nullable|string|max:2000',
        ]);
        if (!ReportDistribution::exportRoute($data['report_group'])) {
            return back()->withErrors(['report_group' => 'Unknown report group.'])->withInput();
        }
        $emails = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($data['emails'] ?? '')))));
        $recipients = ['employee_ids' => array_map('intval', $data['employee_ids'] ?? []), 'emails' => $emails];
        $resolved = ReportDistribution::recipientEmails((int) $admin->resort_id, $recipients);
        if ($emails && count(ReportDistribution::recipientEmails((int) $admin->resort_id, ['emails' => $emails])) < count(array_unique(array_map('strtolower', $emails)))) {
            return back()->withErrors(['emails' => 'Every email must belong to someone with a login at this organization.'])->withInput();
        }
        if (!$resolved) {
            return back()->withErrors(['employee_ids' => 'Pick at least one recipient.'])->withInput();
        }
        DB::table('report_schedules')->insert([
            'resort_id' => $admin->resort_id, 'created_by' => $admin->id, 'report_group' => $data['report_group'], 'report_key' => $data['report_key'],
            'filters' => $data['filters'] ?? null, 'format' => $data['format'], 'frequency' => $data['frequency'], 'recipients' => json_encode($recipients),
            'active' => true, 'next_run_at' => ReportDistribution::nextRun($data['frequency'], now()), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return redirect()->route('resort.report.schedules.index')->with('success', 'Report scheduled.');
    }

    public function toggle($id)
    {
        $schedule = $this->mine($id);
        DB::table('report_schedules')->where('id', $schedule->id)->update([
            'active' => !$schedule->active, 'updated_at' => now(),
            'next_run_at' => $schedule->active ? $schedule->next_run_at : ReportDistribution::nextRun($schedule->frequency, now()),
        ]);
        return back()->with('success', $schedule->active ? 'Schedule paused.' : 'Schedule resumed.');
    }

    public function destroy($id)
    {
        $schedule = $this->mine($id);
        DB::table('report_schedules')->where('id', $schedule->id)->delete();
        return back()->with('success', 'Schedule deleted. Past runs stay in the archive.');
    }

    public function runNow($id)
    {
        $schedule = $this->mine($id);
        $runId = ReportDistribution::run($schedule);
        $run = DB::table('report_runs')->find($runId);
        return back()->with($run->status === 'done' ? 'success' : 'error', $run->status === 'done' ? 'Report sent to ' . $run->recipient_count . ' recipient(s).' : 'Run failed: ' . $run->error);
    }

    public function download($runId)
    {
        $this->gate();
        $admin = Auth::guard('resort-admin')->user();
        $run = DB::table('report_runs as r')->leftJoin('report_schedules as s', 's.id', '=', 'r.report_schedule_id')
            ->where('r.resort_id', $admin->resort_id)->where('r.id', (int) $runId)->where('r.status', 'done')
            ->first(['r.*', 's.created_by']);
        abort_unless($run && ($run->created_by == $admin->id || Common::hasFullDataAccess()), 404);
        abort_unless(StorageHelper::exists($run->file_path), 404, 'The archived file is no longer available.');
        $content = StorageHelper::get($run->file_path);
        return response()->streamDownload(fn () => print($content), $run->file_name);
    }

    private function gate(): void
    {
        abort_if(Common::checkRouteWisePermission('resort.report.index', config('settings.resort_permissions.view')) == false, 403, 'Unauthorized access');
    }

    private function mine($id): object
    {
        $this->gate();
        $admin = Auth::guard('resort-admin')->user();
        $schedule = DB::table('report_schedules')->where('resort_id', $admin->resort_id)->where('id', (int) $id)->first();
        abort_unless($schedule && ($schedule->created_by == $admin->id || Common::hasFullDataAccess()), 404);
        return $schedule;
    }
}
