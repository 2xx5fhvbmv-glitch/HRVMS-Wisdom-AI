<?php

namespace App\Http\Controllers\Resorts\GrievanceAndDisciplinery;

use App\Http\Controllers\Controller;
use App\Helpers\Common;
use App\Models\Employee;
use App\Models\GrievanceAppeal;
use App\Models\GrievanceAppealHearing;
use App\Models\GrievanceCategory;
use App\Models\GrivanceSubmissionModel;
use App\Events\ResortNotificationEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class GrievanceAppealController extends Controller
{
    public $resort;

    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if (!$this->resort) {
            abort(401, 'Unauthenticated.');
        }
    }

    /**
     * Visibility rule for the appeals module (W2-F founder rule 2026-12-12, same as the grievance itself):
     *  - grievance HR / master admin → all appeals in the resort
     *  - anyone else → the appeals they filed, plus appeals on cases they may see
     *    (GM: escalated cases; committee members: their committee's cases) — Common::scopeGrievancesForViewer
     */
    private function visibleAppealsQuery()
    {
        $q = GrievanceAppeal::where('resort_id', $this->resort->resort_id);
        if (Common::isGrievanceHR()) return $q;

        $emp = $this->resort->GetEmployee ?? null;
        if (!$emp) return $q->whereRaw('1 = 0');
        return $q->where(fn ($w) => $w->where('submitted_by', $emp->id)
            ->orWhereHas('grievance', fn ($g) => Common::scopeGrievancesForViewer($g)));
    }

    public function index()
    {
        // Audit run-5: the page gate named a module_pages row that doesn't exist (allowed everyone). HR sees all,
        // anyone else only the appeals they filed (visibleAppealsQuery); someone with no employee record sees nothing.
        abort_unless($this->isHrEquivalent() || ($this->resort->GetEmployee ?? null), 403, 'Unauthorized access');
        $page_title = 'Grievance Appeals';
        return view('resorts.GrievanceAndDisciplinery.appeals.index', compact('page_title'));
    }

    public function list(Request $request)
    {
        if (!$request->ajax()) return response()->json([]);
        // Audit run-5: the page gate named a module_pages row that doesn't exist (allowed everyone). HR sees all,
        // anyone else only the appeals they filed (visibleAppealsQuery); someone with no employee record sees nothing.
        abort_unless($this->isHrEquivalent() || ($this->resort->GetEmployee ?? null), 403, 'Unauthorized access');

        $rows = $this->visibleAppealsQuery()
            ->with(['grievance.category', 'submitter.resortAdmin', 'hearings'])
            ->orderByDesc('id')
            ->get();

        // C1: only the displayed fields go to the browser — the models (submitter relation, grievance with its
        // Employee_id) were serialised into the JSON whole.
        $badge = ['Pending' => 'badge-warning', 'In_Hearing' => 'badge-info', 'Resolved' => 'badge-success',
                  'Rejected' => 'badge-danger', 'Withdrawn' => 'badge-secondary'];
        $data = $rows->map(fn ($r) => [
            'AppealNo'    => $r->appeal_no ?? '—',
            'GrievanceId' => optional($r->grievance)->Grivance_id ?? '—',
            'Category'    => optional(optional($r->grievance)->category)->Category_Name ?? '—',
            'Submitter'   => $this->submitterName($r),
            'SubmittedAt' => $r->submitted_at ? $r->submitted_at->format('d M Y') : ($r->created_at ? $r->created_at->format('d M Y') : '—'),
            'Status'      => '<span class="badge ' . ($badge[$r->status] ?? 'badge-secondary') . '">' . e(str_replace('_', ' ', $r->status)) . '</span>',
            'Hearings'    => $r->hearings->count(),
            'Decision'    => $r->decision ?? '—',
            'Action'      => '<a href="' . route('GrievanceAndDisciplinery.Appeals.Show', base64_encode($r->id)) . '" class="btn btn-info btn-sm" title="Open"><i class="fa fa-eye"></i></a>',
        ]);

        return datatables()->of($data)
            ->rawColumns(['Status', 'Action'])
            ->make(true);
    }

    public function store(Request $request)
    {
        $request->validate([
            'grievance_id' => 'required|integer|exists:grivance_submission_models,id',
            'reason'       => 'required|string|max:2000',
        ]);

        $resortId = $this->resort->resort_id;
        $grievance = GrivanceSubmissionModel::where('id', $request->grievance_id)
            ->where('resort_id', $resortId)
            ->first();
        if (!$grievance) {
            return response()->json(['success' => false, 'message' => 'Grievance not found.'], 404);
        }

        $emp = $this->resort->GetEmployee ?? $this->resort->getEmployee ?? null;

        // Audit run-5 W14: only the employee who raised the grievance (or HR-equivalent) may appeal it.
        $isOwner = $emp && (int) $grievance->Employee_id === (int) $emp->id;
        if (!$isOwner && !($this->isHrEquivalent() && Common::canAccessGrievance($grievance))) {
            return response()->json(['success' => false, 'message' => 'Only the employee who raised this grievance, or HR, can appeal it.'], 403);
        }

        // M9: an appeal is against a decision, so the grievance must have one.
        if (!in_array($grievance->status, ['resolved', 'rejected'], true)) {
            return response()->json(['success' => false, 'message' => 'This grievance is not decided yet. It can be appealed after the decision.'], 422);
        }
        // Idempotency: a single grievance has at most one *active* appeal at
        // a time, and a rejected appeal is final (M9). If one exists, bounce.
        $existing = GrievanceAppeal::where('grievance_id', $grievance->id)
            ->where('resort_id', $resortId)
            ->whereIn('status', ['Pending', 'In_Hearing', 'Rejected'])
            ->first();
        if ($existing) {
            return response()->json([
                'success'   => false,
                'message'   => $existing->status === 'Rejected'
                    ? 'An appeal (' . $existing->appeal_no . ') on this grievance was already rejected. It cannot be appealed again.'
                    : 'An active appeal (' . $existing->appeal_no . ') already exists for this grievance.',
                'appeal_id' => base64_encode($existing->id),
            ], 422);
        }

        DB::beginTransaction();
        try {
            $appeal = GrievanceAppeal::create([
                'resort_id'    => $resortId,
                'grievance_id' => $grievance->id,
                'submitted_by' => optional($emp)->id,
                'submitted_at' => now(),
                'status'       => 'Pending',
                'reason'       => $request->reason,
            ]);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Appeal store failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not file appeal.'], 500);
        }

        $this->notifyHrAndGm($appeal, 'Appeal Filed', 'A new appeal (' . $appeal->appeal_no . ') has been filed.');

        return response()->json([
            'success'   => true,
            'message'   => 'Appeal filed successfully (' . $appeal->appeal_no . ').',
            'appeal_id' => base64_encode($appeal->id),
            'redirect_url' => route('GrievanceAndDisciplinery.Appeals.Show', base64_encode($appeal->id)),
        ]);
    }

    public function show($id)
    {
        // Audit run-5: the page gate named a module_pages row that doesn't exist (allowed everyone). HR sees all,
        // anyone else only the appeals they filed (visibleAppealsQuery); someone with no employee record sees nothing.
        abort_unless($this->isHrEquivalent() || ($this->resort->GetEmployee ?? null), 403, 'Unauthorized access');
        $decoded = base64_decode($id, true);
        if ($decoded === false || !is_numeric($decoded)) abort(404);

        $appeal = $this->visibleAppealsQuery()
            ->with(['grievance.category', 'submitter.resortAdmin', 'hearings'])
            ->where('id', (int) $decoded)
            ->first();
        if (!$appeal) abort(404, 'Appeal not found or not accessible.');

        $page_title = 'Appeal ' . $appeal->appeal_no;
        $submitterName = $this->submitterName($appeal);
        $employees = Employee::where('resort_id', $this->resort->resort_id)
            ->with('resortAdmin')
            ->get();

        return view('resorts.GrievanceAndDisciplinery.appeals.show', compact('page_title', 'appeal', 'employees', 'submitterName'));
    }

    public function storeHearing(Request $request, $id)
    {
        $request->validate([
            'hearing_date' => 'required|date_format:d/m/Y',
            'hearing_time' => 'nullable|string|max:8',
            'location'     => 'nullable|string|max:255',
            'participants' => 'nullable|array',
            // exists:employees,id only proves the row exists somewhere,
            // never that it belongs to this resort — scope it.
            'participants.*' => [
                'integer',
                Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id),
            ],
        ]);
        $appeal = $this->loadAppealForWrite($id);
        if (in_array($appeal->status, ['Resolved', 'Rejected', 'Withdrawn'], true)) {
            return response()->json(['success' => false, 'message' => 'Appeal is already closed.'], 422);
        }

        $hearing = GrievanceAppealHearing::create([
            'appeal_id'    => $appeal->id,
            'hearing_date' => Carbon::createFromFormat('d/m/Y', $request->hearing_date)->format('Y-m-d'),
            'hearing_time' => $request->hearing_time,
            'location'     => $request->location,
            'status'       => 'Scheduled',
            'participants' => array_values(array_filter($request->participants ?? [])),
        ]);

        // Move the appeal into "In_Hearing" once the first hearing is scheduled.
        if ($appeal->status === 'Pending') {
            $appeal->update(['status' => 'In_Hearing']);
        }

        // Notify each scheduled participant.
        $msg = 'You are scheduled for hearing #' . $hearing->sequence_no . ' of appeal ' . $appeal->appeal_no
            . ' on ' . Common::formatDate($hearing->hearing_date) . '.';
        foreach ($hearing->participants ?? [] as $empId) {
            $this->fireBellNotification($empId, 'Hearing Scheduled', $msg, $appeal->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Hearing scheduled.',
            'hearing' => $hearing->fresh(),
        ]);
    }

    public function updateHearingStatus(Request $request, $id)
    {
        $request->validate([
            'hearing_id' => 'required|integer|exists:grievance_appeal_hearings,id',
            'status'     => 'required|in:Scheduled,Completed,Cancelled,Rescheduled',
            'outcome_notes' => 'nullable|string|max:5000',
        ]);
        $appeal = $this->loadAppealForWrite($id);
        if (in_array($appeal->status, ['Resolved', 'Rejected', 'Withdrawn'], true)) {
            return response()->json(['success' => false, 'message' => 'Appeal is already closed.'], 422);
        }
        $hearing = GrievanceAppealHearing::where('id', $request->hearing_id)
            ->where('appeal_id', $appeal->id)
            ->firstOrFail();

        $patch = ['status' => $request->status];
        if ($request->filled('outcome_notes')) $patch['outcome_notes'] = $request->outcome_notes;
        if ($request->status === 'Completed') $patch['completed_at'] = now();
        $hearing->update($patch);

        // Same recipients as storeHearing()'s "Hearing Scheduled" notice —
        // every participant on this hearing — just for the cancel/reschedule
        // statuses, which never notified anyone before.
        if (in_array($request->status, ['Cancelled', 'Rescheduled'], true)) {
            $msg = 'Hearing #' . $hearing->sequence_no . ' of appeal ' . $appeal->appeal_no
                . ' has been ' . strtolower($request->status) . '.';
            foreach ($hearing->participants ?? [] as $empId) {
                $this->fireBellNotification($empId, 'Hearing ' . $request->status, $msg, $appeal->id);
            }
        }

        return response()->json(['success' => true, 'message' => 'Hearing updated.']);
    }

    public function decide(Request $request, $id)
    {
        $request->validate([
            'decision'       => 'required|in:Upheld,Overturned,Modified',
            'final_status'   => 'nullable|in:Resolved,Rejected',
            'decision_notes' => 'nullable|string|max:5000',
        ]);
        $appeal = $this->loadAppealForWrite($id);
        if (in_array($appeal->status, ['Resolved', 'Rejected', 'Withdrawn'], true)) {
            return response()->json(['success' => false, 'message' => 'Appeal is already closed.'], 422);
        }

        // M9: the outcome decides the final status. Upheld = the first decision stands, so the appeal is rejected;
        // Overturned / Modified = the appeal succeeds.
        $finalStatus = $request->decision === 'Upheld' ? 'Rejected' : 'Resolved';
        if ($request->filled('final_status') && $request->final_status !== $finalStatus) {
            return response()->json(['success' => false, 'message' => 'The final status does not match the decision. "' . $request->decision . '" closes the appeal as ' . $finalStatus . '.'], 422);
        }

        DB::transaction(function () use ($appeal, $request, $finalStatus) {
            $appeal->update([
                'status'         => $finalStatus,
                'decision'       => $request->decision,
                'decision_at'    => now(),
                'decided_by'     => optional(Auth::guard('resort-admin')->user())->id,
                'decision_notes' => $request->decision_notes,
            ]);
            // The grievance shows the outcome; it stays closed (reopening is a separate feature). A rejected grievance
            // whose rejection was overturned or changed counts as resolved.
            $grievance = ['outcome_type' => 'Appeal ' . $request->decision];
            if ($finalStatus === 'Resolved') {
                $grievance['status'] = 'resolved';
            }
            GrivanceSubmissionModel::where('id', $appeal->grievance_id)->where('resort_id', $appeal->resort_id)->toBase()->update($grievance); // toBase: updated_at stays the day it was closed
        });

        // Notify the submitter + HR/GM.
        if ($appeal->submitted_by) {
            $this->fireBellNotification(
                $appeal->submitted_by,
                'Appeal Decision',
                'Your appeal ' . $appeal->appeal_no . ' has been ' . $appeal->status . ' (' . $appeal->decision . ').',
                $appeal->id
            );
        }
        $this->notifyHrAndGm($appeal, 'Appeal Closed', 'Appeal ' . $appeal->appeal_no . ' has been ' . $appeal->status . '.');

        return response()->json(['success' => true, 'message' => 'Decision recorded.']);
    }

    public function withdraw($id)
    {
        // Audit run-4: the submitter may withdraw their own appeal — the
        // HR gate is skipped here; the submitter-or-HR check below applies.
        $appeal = $this->loadAppealForWrite($id, false);
        if (in_array($appeal->status, ['Resolved', 'Rejected', 'Withdrawn'], true)) {
            return response()->json(['success' => false, 'message' => 'Appeal is already closed.'], 422);
        }
        // Only the submitter (or HR-equivalent) may withdraw.
        $emp = $this->resort->GetEmployee ?? $this->resort->getEmployee ?? null;
        $isSubmitter = $emp && $appeal->submitted_by == $emp->id;
        if (!$isSubmitter && !$this->isHrEquivalent()) {
            return response()->json(['success' => false, 'message' => 'Only the submitter or HR can withdraw an appeal.'], 403);
        }

        $appeal->update(['status' => 'Withdrawn', 'decision_at' => now()]);
        $this->notifyHrAndGm($appeal, 'Appeal Withdrawn', 'Appeal ' . $appeal->appeal_no . ' has been withdrawn.');

        return response()->json(['success' => true, 'message' => 'Appeal withdrawn.']);
    }

    /**
     * Helper: load an appeal by base64 id, scoped to the viewer + write
     * permission. Aborts with the right HTTP code on failure.
     */
    private function loadAppealForWrite($id, bool $hrOnly = true): GrievanceAppeal
    {
        // Audit run-3 M2 / run-5: the old page check named a module_pages row that doesn't exist (allowed everyone) — removed.
        // Deciding an appeal or setting its hearing is HR's (or the GM's / master admin's) — isHrEquivalent().
        abort_unless(!$hrOnly || $this->isHrEquivalent(), 403, 'Only HR can decide appeals or set hearings.');
        $decoded = base64_decode($id, true);
        if ($decoded === false || !is_numeric($decoded)) abort(404);
        // W2-F: only an appeal this viewer may see (the GM acts on appeals of cases escalated to them).
        $appeal = $this->visibleAppealsQuery()
            ->where('id', (int) $decoded)
            ->first();
        if (!$appeal) abort(404, 'Appeal not found.');
        return $appeal;
    }

    /**
     * Audit 2026-12-23 C1: an appeal on a confidential/anonymous grievance shows its submitter only to the
     * submitter and to whoever the grievance identity was disclosed to — the grievance's own masking rule
     * (Common::canViewGrievanceIdentity). Was printed to HR and every committee member.
     */
    private function submitterName(GrievanceAppeal $appeal): string
    {
        $viewerId = (int) optional($this->resort->GetEmployee)->id;
        $grievance = $appeal->grievance;
        $isSubmitter = $viewerId && (int) $appeal->submitted_by === $viewerId;
        if ($grievance && !$isSubmitter && !Common::canViewGrievanceIdentity($grievance, $viewerId)) {
            return 'Confidential';
        }
        $admin = optional(optional($appeal->submitter)->resortAdmin);
        $name = trim(($admin->first_name ?? '') . ' ' . ($admin->last_name ?? ''));
        return $name !== '' ? $name : '—';
    }

    /** Grievance HR (W2-F: HR-dept EXCOM/HOD/Manager, rank 3 / HR staff with the page, master admin) or the GM. */
    private function isHrEquivalent(): bool
    {
        return Common::isGrievanceHR() || (int) optional($this->resort->GetEmployee)->rank === 8;
    }

    private function fireBellNotification($empId, $title, $message, $requestId = null): void
    {
        try {
            event(new ResortNotificationEvent(Common::nofitication(
                $this->resort->resort_id,
                10,
                $title,
                $message,
                $requestId,
                $empId,
                'Grievance Appeal'
            )));
        } catch (\Exception $e) {
            \Log::warning('Appeal notify failed (emp ' . $empId . '): ' . $e->getMessage());
        }
    }

    private function notifyHrAndGm(GrievanceAppeal $appeal, $title, $message): void
    {
        // HR staff and the HR head (M9: the head was missed), and the GM.
        $recipients = array_merge(Common::getResortHrEmployeeIds($appeal->resort_id), Employee::where('resort_id', $appeal->resort_id)
            ->where('rank', 8)
            ->where('status', 'Active')
            ->pluck('id')
            ->toArray());
        foreach (array_unique($recipients) as $rid) {
            $this->fireBellNotification($rid, $title, $message, $appeal->id);
        }
    }
}
