<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use App\Models\ApplicantOfferContract;
use App\Models\Applicant_form_data;
use App\Models\ApplicantWiseStatus;
use App\Models\Vacancies;
use App\Models\Resort;
use App\Jobs\TaEmailSent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class OfferLetterResponseController extends Controller
{
    public function show($token)
    {
        $offer = ApplicantOfferContract::where('token', $token)
            ->where('type', 'offer_letter')
            ->first();

        if (!$offer) {
            return view('resorts.offer_letter.show', [
                'error' => 'Invalid offer letter link.',
                'offer' => null,
            ]);
        }

        if ($offer->isTokenExpired()) {
            return $this->expiredPage();
        }

        $applicant = Applicant_form_data::find($offer->applicant_id);
        $resort = Resort::find($offer->resort_id);

        $vacancy = Vacancies::join('resort_positions as t1', 't1.id', '=', 'vacancies.position')
            ->join('resort_departments as t2', 't2.id', '=', 't1.dept_id')
            ->where('vacancies.id', $applicant->Parent_v_id ?? 0)
            ->selectRaw('t1.position_title as position, t2.name as department')
            ->first();

        return view('resorts.offer_letter.show', [
            'error' => null,
            'offer' => $offer,
            'applicant' => $applicant,
            'resort' => $resort,
            'vacancy' => $vacancy,
            'token' => $token,
        ]);
    }

    public function accept($token)
    {
        $offer = ApplicantOfferContract::where('token', $token)
            ->where('type', 'offer_letter')
            ->first();

        if (!$offer) {
            return redirect()->route('resort.offer.letter.show', $token)
                ->with('error', 'Invalid offer letter link.');
        }

        if ($offer->isTokenExpired()) {
            return $this->expiredPage();
        }

        if ($offer->status === 'Accepted') {
            return redirect()->route('resort.offer.letter.show', $token)
                ->with('info', 'You have already accepted this offer letter.');
        }

        if ($offer->status === 'Rejected') {
            return redirect()->route('resort.offer.letter.show', $token)
                ->with('error', 'This offer letter has already been rejected.');
        }

        if ($stale = $this->staleResponse($offer, $token)) {
            return $stale;
        }

        // TA audit H6 (rule 7): the reply counts only while the applicant is still waiting on this offer — both
        // updates from the expected status in one transaction, as ContractResponseController::accept does.
        DB::beginTransaction();
        $updated = ApplicantOfferContract::where('id', $offer->id)->where('status', $offer->status)
            ->update(['status' => 'Accepted', 'responded_at' => Carbon::now()]);
        $moved = $updated ? ApplicantWiseStatus::where('id', $offer->applicant_status_id)->where('status', 'Offer Letter Sent')
            ->update(['status' => 'Offer Letter Accepted']) : 0;
        if (!$moved) {
            DB::rollBack();
            return $this->noLongerValid($token);
        }
        DB::commit();

        // F8 ledger: the candidate accepted this exact offer (hash of what they were shown).
        \App\Services\AcknowledgementService::record([
            'resort_id' => $offer->resort_id, 'subject_type' => 'offer-letter', 'subject_id' => $offer->id,
            'document' => $offer->generated_html ?: ($offer->file_path . '|' . $offer->id),
            'signature_name' => 'Applicant #' . $offer->applicant_id,
        ]);

        // Send offer letter email with download link
        $this->sendOfferLetterEmail($offer);

        return redirect()->route('resort.offer.letter.show', $token)
            ->with('success', 'Offer letter accepted successfully! You will receive your contract shortly.');
    }

    public function reject(Request $request, $token)
    {
        $offer = ApplicantOfferContract::where('token', $token)
            ->where('type', 'offer_letter')
            ->first();

        if (!$offer) {
            return redirect()->route('resort.offer.letter.show', $token)
                ->with('error', 'Invalid offer letter link.');
        }

        if ($offer->isTokenExpired()) {
            return $this->expiredPage();
        }

        if ($offer->status === 'Rejected') {
            return redirect()->route('resort.offer.letter.show', $token)
                ->with('info', 'You have already rejected this offer letter.');
        }

        if ($offer->status === 'Accepted') {
            return redirect()->route('resort.offer.letter.show', $token)
                ->with('error', 'This offer letter has already been accepted.');
        }

        if ($stale = $this->staleResponse($offer, $token)) {
            return $stale;
        }

        $request->validate([
            'rejection_reason' => 'nullable|string|max:1000',
        ]);

        // TA audit H6 (rule 7): same guard as accept().
        DB::beginTransaction();
        $updated = ApplicantOfferContract::where('id', $offer->id)->where('status', $offer->status)->update([
            'status' => 'Rejected',
            'rejection_reason' => $request->rejection_reason ? preg_replace('/[\x00-\x1F\x7F]/u', '', $request->rejection_reason) : null,
            'responded_at' => Carbon::now(),
        ]);
        $moved = $updated ? ApplicantWiseStatus::where('id', $offer->applicant_status_id)->where('status', 'Offer Letter Sent')
            ->update(['status' => 'Offer Letter Rejected']) : 0;
        if (!$moved) {
            DB::rollBack();
            return $this->noLongerValid($token);
        }
        DB::commit();

        return redirect()->route('resort.offer.letter.show', $token)
            ->with('success', 'Offer letter has been declined.');
    }

    /**
     * Audit run-4: an old offer link must not move the applicant back — once a newer
     * offer or a contract was issued for this applicant, this link is closed.
     */
    private function staleResponse($offer, $token)
    {
        $superseded = ApplicantOfferContract::where('applicant_id', $offer->applicant_id)
            ->where('resort_id', $offer->resort_id)->where('id', '>', $offer->id)->exists();
        return $superseded ? $this->noLongerValid($token) : null;
    }

    private function noLongerValid($token)
    {
        return redirect()->route('resort.offer.letter.show', $token)
            ->with('error', 'This offer letter link is no longer valid. Please contact HR or use the most recent email from HR.');
    }

    /** N18: the candidate's copy, keyed by the link token (the file itself is private). */
    public function download($token)
    {
        $offer = ApplicantOfferContract::where('token', $token)->where('type', 'offer_letter')->first();
        abort_if(!$offer || !$offer->file_path, 404);
        if ($offer->isTokenExpired()) {
            return $this->expiredPage();
        }
        return $offer->downloadResponse();
    }

    private function expiredPage()
    {
        return response()->view('resorts.offer_letter.show', ['error' => ApplicantOfferContract::EXPIRED_MESSAGE, 'offer' => null], 410);
    }

    private function sendOfferLetterEmail($offer)
    {
        try {
            $applicant = Applicant_form_data::find($offer->applicant_id);
            if (!$applicant || !$applicant->email) return;

            $resort = Resort::find($offer->resort_id);
            $candidateName = ucfirst($applicant->first_name) . ' ' . ucfirst($applicant->last_name);
            $resortName = $resort->resort_name ?? '';
            $downloadLink = route('resort.offer.letter.download', $offer->token);

            $vacancy = Vacancies::join('resort_positions as t1', 't1.id', '=', 'vacancies.position')
                ->where('vacancies.id', $applicant->Parent_v_id ?? 0)
                ->value('t1.position_title');

            $subject = "Your Offer Letter - {$resortName}";
            $body = "
                <p>Dear {$candidateName},</p>
                <p>Thank you for accepting the offer. Please find your offer letter below.</p>
                <table style='width:100%;border-collapse:collapse;margin:16px 0;'>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Position</td><td style='padding:8px;border:1px solid #ddd;'>" . ($vacancy ?? '-') . "</td></tr>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Organization</td><td style='padding:8px;border:1px solid #ddd;'>{$resortName}</td></tr>
                </table>
                <p><a href='{$downloadLink}' target='_blank' style='display:inline-block;padding:12px 24px;background:#004552;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;'>Download Offer Letter</a></p>
                <p>&nbsp;</p>
                <p>Regards,</p>
                <p>HR Team</p>
                <p>{$resortName}</p>
            ";

            TaEmailSent::dispatch($applicant->email, $subject, ['mainbody' => $body], $offer->resort_id);
        } catch (\Exception $e) {
            \Log::warning("Failed to send offer letter email: " . $e->getMessage());
        }
    }
}
