<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use App\Models\ApplicantOfferContract;
use App\Models\ApplicantInterViewDetails;
use App\Models\ApplicantWiseStatus;
use App\Models\Applicant_form_data;
use App\Models\ResortAdmin;
use App\Models\Vacancies;
use App\Models\Resort;
use App\Jobs\TaEmailSent;
use Illuminate\Http\Request;
use Carbon\Carbon;

class InterviewInvitationController extends Controller
{
    public function show($token)
    {
        $interview = ApplicantInterViewDetails::where('invitation_token', $token)->first();

        if (!$interview) {
            return view('resorts.interview_invitation.show', [
                'error' => 'Invalid invitation link.',
                'interview' => null,
            ]);
        }

        if (ApplicantOfferContract::expired($interview->token_expires_at)) {
            return $this->expiredPage();
        }

        // Get applicant, vacancy and resort details
        $applicant = Applicant_form_data::find($interview->Applicant_id);
        $resort = Resort::find($interview->resort_id);

        $vacancy = Vacancies::join('resort_positions as t1', 't1.id', '=', 'vacancies.position')
            ->join('resort_departments as t2', 't2.id', '=', 't1.dept_id')
            ->where('vacancies.id', $applicant->Parent_v_id ?? 0)
            ->selectRaw('t1.position_title as position, t2.name as department')
            ->first();

        return view('resorts.interview_invitation.show', [
            'error' => null,
            'interview' => $interview,
            'applicant' => $applicant,
            'resort' => $resort,
            'vacancy' => $vacancy,
            'token' => $token,
        ]);
    }

    public function accept(Request $request, $token)
    {
        $interview = ApplicantInterViewDetails::where('invitation_token', $token)->first();

        if (!$interview) {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'Invalid invitation link.');
        }

        if (ApplicantOfferContract::expired($interview->token_expires_at)) {
            return $this->expiredPage();
        }

        if ($interview->Status === 'Slot Booked') {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('info', 'You have already accepted this invitation.');
        }

        if ($interview->Status === 'Invitation Rejected') {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'This invitation has already been declined.');
        }

        if ($interview->Status !== 'Invitation Sent') {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'This invitation is no longer valid.');
        }
        // TA audit H6 (rule 7): HR rejected the applicant or moved them on since this invitation was sent.
        if ($this->applicantMovedOn($interview)) {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'This invitation is no longer valid. Please contact HR.');
        }

        $updateData = ['Status' => 'Slot Booked'];

        // TA audit M2 (rule 10): with several offered times the candidate must pick exactly one valid time.
        $resortTimes = array_values(array_filter(array_map('trim', explode(',', (string) $interview->ResortInterviewtime)), 'strlen'));
        $applicantTimes = array_map('trim', explode(',', (string) $interview->ApplicantInterviewtime));
        if (count($resortTimes) > 1) {
            $selectedIndex = filter_var($request->input('selected_slot'), FILTER_VALIDATE_INT);
            if ($selectedIndex === false || !isset($resortTimes[$selectedIndex])) {
                return redirect()->route('resort.interview.invitation.show', $token)
                    ->with('error', 'Please choose one of the offered times.');
            }
            $updateData['ResortInterviewtime'] = $resortTimes[$selectedIndex];
            $updateData['ApplicantInterviewtime'] = $applicantTimes[$selectedIndex] ?? $resortTimes[$selectedIndex];
        }

        // Only from 'Invitation Sent' (a second click or a concurrent HR change saves nothing).
        if (!ApplicantInterViewDetails::where('id', $interview->id)->where('Status', 'Invitation Sent')->update($updateData)) {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'This invitation is no longer valid. Please contact HR.');
        }

        // Refresh interview data after update
        $interview->refresh();

        // Send notification email to interviewer
        $this->notifyInterviewer($interview, 'accepted');

        // Send meeting link email to candidate
        $this->sendMeetingLinkToCandidate($interview);

        return redirect()->route('resort.interview.invitation.show', $token)
            ->with('success', 'Interview invitation accepted successfully!');
    }

    public function reject(Request $request, $token)
    {
        $interview = ApplicantInterViewDetails::where('invitation_token', $token)->first();

        if (!$interview) {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'Invalid invitation link.');
        }

        if (ApplicantOfferContract::expired($interview->token_expires_at)) {
            return $this->expiredPage();
        }

        if ($interview->Status === 'Invitation Rejected') {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('info', 'You have already declined this invitation.');
        }

        if ($interview->Status === 'Slot Booked') {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'This invitation has already been accepted and cannot be declined.');
        }

        if ($interview->Status !== 'Invitation Sent') {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'This invitation is no longer valid.');
        }
        // TA audit H6 (rule 7): HR rejected the applicant or moved them on since this invitation was sent.
        if ($this->applicantMovedOn($interview)) {
            return redirect()->route('resort.interview.invitation.show', $token)
                ->with('error', 'This invitation is no longer valid. Please contact HR.');
        }

        $request->validate([
            'rejection_reason' => 'nullable|string|max:1000',
        ]);

        $interview->update([
            'Status' => 'Invitation Rejected',
            'rejection_reason' => $request->rejection_reason ? preg_replace('/[\x00-\x1F\x7F]/u', '', $request->rejection_reason) : null,
        ]);

        // Send notification email to interviewer
        $this->notifyInterviewer($interview, 'declined', $request->rejection_reason);

        return redirect()->route('resort.interview.invitation.show', $token)
            ->with('success', 'Interview invitation declined.');
    }

    /** TA audit H6 (rule 7): the interview's status row is no longer the applicant's current one, or they were rejected. */
    private function applicantMovedOn($interview): bool
    {
        $row = ApplicantWiseStatus::find($interview->ApplicantStatus_id);
        $latestId = ApplicantWiseStatus::where('Applicant_id', $interview->Applicant_id)->max('id');
        return !$row || $row->status === 'Rejected' || (int) $latestId !== (int) $row->id;
    }

    /**
     * Send notification email to the interviewer about candidate's response
     */
    private function notifyInterviewer($interview, $action, $reason = null)
    {
        try {
            $interviewer = $interview->interviewer_id ? ResortAdmin::find($interview->interviewer_id) : null;
            if (!$interviewer || !$interviewer->email) {
                return;
            }

            $applicant = Applicant_form_data::find($interview->Applicant_id);
            $resort = Resort::find($interview->resort_id);
            $candidateName = $applicant ? e(ucfirst($applicant->first_name) . ' ' . ucfirst($applicant->last_name)) : 'Unknown';
            $interviewDate = Carbon::parse($interview->InterViewDate)->format('d M Y');
            $resortName = $resort->resort_name ?? '';

            if ($action === 'accepted') {
                $subject = "Interview Accepted - {$candidateName}";
                $body = "
                    <p>Dear Interviewer,</p>
                    <p>We are pleased to inform you that <strong>{$candidateName}</strong> has <strong style='color:#198754;'>accepted</strong> the interview invitation.</p>
                    <table style='width:100%;border-collapse:collapse;margin:16px 0;'>
                        <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Candidate</td><td style='padding:8px;border:1px solid #ddd;'>{$candidateName}</td></tr>
                        <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Interview Date</td><td style='padding:8px;border:1px solid #ddd;'>{$interviewDate}</td></tr>
                        <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Resort Time</td><td style='padding:8px;border:1px solid #ddd;'>{$interview->ResortInterviewtime}</td></tr>
                    </table>
                    <p>Please proceed with sharing the meeting link for this interview.</p>
                    <p>Regards,<br>HR Team<br>{$resortName}</p>
                ";
            } else {
                $subject = "Interview Declined - {$candidateName}";
                $reasonHtml = $reason ? "<tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Reason</td><td style='padding:8px;border:1px solid #ddd;'>" . nl2br(e($reason)) . "</td></tr>" : '';
                $body = "
                    <p>Dear Interviewer,</p>
                    <p>We regret to inform you that <strong>{$candidateName}</strong> has <strong style='color:#dc3545;'>declined</strong> the interview invitation.</p>
                    <table style='width:100%;border-collapse:collapse;margin:16px 0;'>
                        <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Candidate</td><td style='padding:8px;border:1px solid #ddd;'>{$candidateName}</td></tr>
                        <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Interview Date</td><td style='padding:8px;border:1px solid #ddd;'>{$interviewDate}</td></tr>
                        <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Resort Time</td><td style='padding:8px;border:1px solid #ddd;'>{$interview->ResortInterviewtime}</td></tr>
                        {$reasonHtml}
                    </table>
                    <p>You may wish to reschedule or assign a new candidate for this time slot.</p>
                    <p>Regards,<br>HR Team<br>{$resortName}</p>
                ";
            }

            TaEmailSent::dispatch($interviewer->email, $subject, ['mainbody' => $body], $interview->resort_id);
        } catch (\Exception $e) {
            \Log::warning("Failed to notify interviewer: " . $e->getMessage());
        }
    }

    /**
     * Send meeting link email to candidate after they accept the invitation
     */
    private function sendMeetingLinkToCandidate($interview)
    {
        try {
            $applicant = Applicant_form_data::find($interview->Applicant_id);
            if (!$applicant || !$applicant->email) {
                return;
            }

            $resort = Resort::find($interview->resort_id);
            $candidateName = ucfirst($applicant->first_name) . ' ' . ucfirst($applicant->last_name);
            $interviewDate = Carbon::parse($interview->InterViewDate)->format('d M Y');
            $resortName = $resort->resort_name ?? '';
            $meetingLink = $interview->MeetingLink;

            $meetingLinkHtml = '';
            if ($meetingLink && $meetingLink != '0') {
                $meetingLinkHtml = "<tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Meeting Link</td><td style='padding:8px;border:1px solid #ddd;'><a href='{$meetingLink}' target='_blank'>{$meetingLink}</a></td></tr>";
            }

            $vacancy = Vacancies::join('resort_positions as t1', 't1.id', '=', 'vacancies.position')
                ->where('vacancies.id', $applicant->Parent_v_id ?? 0)
                ->value('t1.position_title');

            $subject = "Interview Confirmed - {$resortName}";
            $body = "
                <p>Dear {$candidateName},</p>
                <p>Thank you for accepting the interview invitation. Your interview has been confirmed.</p>
                <table style='width:100%;border-collapse:collapse;margin:16px 0;'>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Position</td><td style='padding:8px;border:1px solid #ddd;'>" . ($vacancy ?? '-') . "</td></tr>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Interview Date</td><td style='padding:8px;border:1px solid #ddd;'>{$interviewDate}</td></tr>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Your Time</td><td style='padding:8px;border:1px solid #ddd;'>{$interview->ApplicantInterviewtime}</td></tr>
                    {$meetingLinkHtml}
                </table>
                <p>Please join the meeting at the scheduled time using the link above.</p>
                <p>&nbsp;</p>
                <p>Regards,</p>
                <p>HR Team</p>
                <p>{$resortName}</p>
            ";

            TaEmailSent::dispatch($applicant->email, $subject, ['mainbody' => $body], $interview->resort_id);
        } catch (\Exception $e) {
            \Log::warning("Failed to send meeting link to candidate: " . $e->getMessage());
        }
    }

    private function expiredPage()
    {
        return response()->view('resorts.interview_invitation.show', ['error' => ApplicantOfferContract::EXPIRED_MESSAGE, 'interview' => null], 410);
    }
}
