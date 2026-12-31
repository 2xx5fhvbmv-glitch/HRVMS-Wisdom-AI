<?php

namespace App\Http\Controllers\resorts\talentacquisition;

use DB;
use URL;
use Auth;
use Validator;
use Carbon\Carbon;
use App\Models\Resort;
use App\Models\ResortSiteSettings;
use App\Helpers\Common;
use App\Models\Employee;
use App\Models\Vacancies;
use App\Models\ResortAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Models\ResortSection;
use App\Models\ResortDivision;
use App\Models\ResortPosition;
use App\Models\ApplicantStatus;
use App\Models\ApplicationLink;
use App\Models\TaEmailTemplate;
use App\Models\ResortDepartment;
use App\Models\ApplicantLanguage;
use App\Models\Applicant_form_data;
use App\Models\ApplicantWiseStatus;
use App\Models\TAnotificationChild;
use App\Http\Controllers\Controller;
use App\Models\TAnotificationParent;
use App\Events\ResortNotificationEvent;
use App\Models\ApplicantInterViewDetails;
use App\Models\Applicant_form_job_assessment;
use Illuminate\Support\Str;
use App\Jobs\TaEmailSent;
use App\Models\ApplicantOfferContract;
use App\Models\InterviewAssessmentResponseForm;
use App\Models\ApplicantSalaryAllocation;
use App\Models\ResortBudgetCost;
use App\Models\ResortVacantBudgetCost;
class ApplicantsController extends Controller
{
    //
    public $resort;
    protected $type;

    public function __construct()
    {
        $this->type = config('settings.Notifications');
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    /**
     * T-05: document downloads, applicant delete, offer/contract send and
     * salary allocation had no role check at all — any authenticated
     * portal user of any rank/department could call them directly (the
     * UI's $isHrUser button-hiding is cosmetic only). Same
     * Common::hasFullDataAccess() gate used codebase-wide for this
     * "everyone vs HR/GM" decision.
     */
    private function requireHrAccess()
    {
        if (!Common::hasFullDataAccess(optional($this->resort)->GetEmployee)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        return null;
    }

    /**
     * Audit run-5: who holds an interview round. Rounds are keyed by rank (config
     * settings.InterViewRound / PositionInterviewRounds: 3 HR, 2 HOD, 8 GM). The GM round
     * belongs to the resort's GM (rank 8); any other round to the employee of that rank in
     * the vacancy's department — the same person InterviewRequest assigns as interviewer.
     */
    public static function holdsRound($user, $roundRank, $applicant): bool
    {
        $emp = optional($user)->GetEmployee;
        if (!$emp || !$roundRank || (int) $emp->rank !== (int) $roundRank || (int) $emp->resort_id !== (int) $applicant->resort_id) {
            return false;
        }
        if ((int) $roundRank === 8) {
            return true;
        }
        $dept = Vacancies::where('id', $applicant->Parent_v_id)->where('Resort_id', $applicant->resort_id)->value('department');
        return $dept && (int) $emp->Dept_id === (int) $dept;
    }

    /**
     * R11-M4 (round 4): one guard for the by-id applicant endpoints (sidebar, notes, AI analysis, WAI insights):
     * HR/GM (hasFullDataAccess), or someone in the vacancy's department / holding one of its interview rounds.
     */
    private function mayViewApplicant($applicant): bool
    {
        if (Common::hasFullDataAccess()) {
            return true;
        }
        $emp = optional($this->resort)->GetEmployee;
        if (!$emp || !$applicant) {
            return false;
        }
        $dept = Vacancies::where('id', $applicant->Parent_v_id)->where('Resort_id', $applicant->resort_id)->value('department');
        return ($dept && (int) $emp->Dept_id === (int) $dept) || self::holdsRound($this->resort, (int) $emp->rank, $applicant);
    }

    public function VacnacyWiseApplicants(Request $request, $id)
    {
        $page_title="Applicants";
        $currentUserRank = $this->resort->GetEmployee->rank ?? null;
        $userDeptName = \App\Models\ResortDepartment::where('id', $this->resort->GetEmployee->Dept_id ?? 0)->value('name');
        $isHrDepartment = Common::isHRDepartment($this->resort->GetEmployee->Dept_id ?? null);
        $EmailTamplete = TaEmailTemplate::where('Resort_id',$this->resort->resort_id)
        ->orderByDesc("id")
        ->get();

        $offerLetterTemplates = \App\Models\TaDocumentTemplate::where('resort_id', $this->resort->resort_id)
            ->where('type', 'offer_letter')->orderByDesc('is_default')->orderByDesc('id')->get();
        $contractTemplates = \App\Models\TaDocumentTemplate::where('resort_id', $this->resort->resort_id)
            ->where('type', 'contract')->orderByDesc('is_default')->orderByDesc('id')->get();

        return view("resorts.talentacquisition.Applicants.index",compact('EmailTamplete','page_title','id','currentUserRank','isHrDepartment','offerLetterTemplates','contractTemplates'));
    }

    /**
     * WAI Insights — on-demand AI compatibility check for a single applicant.
     * Scores the applicant's CV against the position's Job Description via the
     * Wisdom AI /score_resume (ATS) endpoint and returns a 0-100 match score so
     * HR can gauge fit. Read-only: it does NOT change the applicant's stage.
     */
    public function WaiApplicantInsights(Request $request)
    {
        $resort_id   = $this->resort->resort_id;
        $applicantId = (int) base64_decode($request->id);
        $applicant   = Applicant_form_data::where('resort_id', $resort_id)->find($applicantId);

        if (!$applicant || !$this->mayViewApplicant($applicant)) {   // R11-M4
            return response()->json(['success' => false, 'message' => 'Applicant not found.']);
        }

        // 1) CV file
        if (empty($applicant->curriculum_vitae)) {
            return response()->json(['success' => false, 'message' => 'This applicant has no CV on file to analyse.']);
        }
        $cvBytes = $this->getApplicantFileBytes($applicant->curriculum_vitae);
        if (!$cvBytes) {
            return response()->json(['success' => false, 'message' => 'The applicant CV file could not be read from storage.']);
        }

        // 2) Job Description for this applicant's vacancy position
        $vacancy       = $applicant->Parent_v_id ? Vacancies::find($applicant->Parent_v_id) : null;
        $positionId    = $vacancy->position ?? null;
        $positionTitle = $positionId ? \App\Models\ResortPosition::where('id', $positionId)->value('position_title') : null;
        $jd = $positionId
            ? \App\Models\JobDescription::where('Resort_id', $resort_id)->where('Position_id', $positionId)->latest('id')->first()
            : null;

        if (!$jd || trim(strip_tags($jd->jobdescription ?? '')) === '') {
            return response()->json(['success' => false, 'message' => 'No Job Description is configured for this position'.($positionTitle ? " ({$positionTitle})" : '').'. Add one under Job Descriptions to enable WAI Insights.']);
        }

        // 3) Render the JD HTML to a PDF (the AI ATS endpoint expects PDFs)
        try {
            $jdPdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML(
                '<h2 style="font-family:Arial,sans-serif">'.e($positionTitle ?: 'Job Description').'</h2>'.$jd->jobdescription
            )->output();
        } catch (\Throwable $e) {
            \Log::warning('WAI insights JD->PDF failed: '.$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not prepare the job description for analysis.']);
        }

        // 4) Call the Wisdom AI ATS scorer (JD PDF + CV PDF -> {score}). Same CV + same JD = same answer:
        //    cached per resort by sha256 of both (AiProcessingCache; failures are not cached).
        $url  = rtrim((string) config('services.ai_service.url'), '/') . '/score_resume';
        $data = \App\Services\AiProcessingCache::remember($resort_id, 'ai_service.score_resume',
            hash('sha256', $cvBytes) . '|' . hash('sha256', ($positionTitle ?: '') . '|' . $jd->jobdescription),
            function () use ($url, $jdPdf, $cvBytes) {
                try {
                    $resp = \Illuminate\Support\Facades\Http::withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
                        ->acceptJson()->connectTimeout(5)->timeout(120)
                        ->attach('job_description', $jdPdf, 'job_description.pdf', ['Content-Type' => 'application/pdf'])
                        ->attach('resume', $cvBytes, 'cv.pdf', ['Content-Type' => 'application/pdf'])
                        ->post($url);
                } catch (\Throwable $e) {
                    \Log::warning("WAI score_resume failed (url={$url}): " . $e->getMessage());
                    return ['__error' => 'unavailable'];
                }
                if ($resp->status() >= 400 || !is_array($resp->json())) {
                    \Log::warning("WAI score_resume failed (url={$url}, http={$resp->status()}): " . substr($resp->body(), 0, 300));
                    return ['__error' => 'unavailable'];
                }
                return isset($resp->json()['score']) ? $resp->json() : ['__error' => 'unexpected'];
            }, null, ['feature' => 'ai_service.score_resume', 'provider' => 'ai_service', 'record_call' => true]);

        if (($data['__error'] ?? null) === 'unavailable') {
            return response()->json(['success' => false, 'message' => 'The Wisdom AI service is unavailable right now. Please try again shortly.']);
        }

        $score = isset($data['score']) ? (int) $data['score'] : null;
        if ($score === null) {
            return response()->json(['success' => false, 'message' => 'The AI returned an unexpected response.']);
        }
        $score = max(0, min(100, $score));

        // Cache the latest score on the applicant for quick reference.
        $applicant->Scoring = $score;
        $applicant->save();

        if     ($score >= 75) { $label = 'Strong match';   $color = 'success'; }
        elseif ($score >= 50) { $label = 'Moderate match'; $color = 'warning'; }
        else                  { $label = 'Weak match';     $color = 'danger';  }

        $summary = isset($data['summary']) ? trim((string) $data['summary']) : '';

        return response()->json([
            'success'   => true,
            'score'     => $score,
            'label'     => $label,
            'color'     => $color,
            'summary'   => $summary,
            'applicant' => ucfirst(trim($applicant->first_name.' '.$applicant->last_name)),
            'position'  => $positionTitle ?: '—',
        ]);
    }

    /**
     * Read raw bytes of an applicant upload from whichever storage disk is
     * configured (wasabi/s3/local), mirroring Common::GetApplicantAWSFile's
     * existence fallbacks.
     */
    private function getApplicantFileBytes($path)
    {
        // TA audit M12: through StorageHelper only (was raw Storage::disk / public_path() fallbacks).
        try {
            return $path && \App\Helpers\StorageHelper::exists($path) ? \App\Helpers\StorageHelper::get($path) : null;
        } catch (\Throwable $e) {
            \Log::warning('Applicant file read failed: ' . $e->getMessage());
            return null;
        }
    }

    public function GetVacnacyWiseApplicants(Request $request)
    {
        if($request->ajax())
        {

            $searchTerm = $request->get('searchTerm');

            $config = config('settings.Position_Rank');
            $resort_id =  $this->resort->resort_id;

            $id1  = base64_decode($request->vacanccyId);
            $resort_Location =  Auth::guard('resort-admin')->user()->resort->resort_id;

            $Applicant_form_data1 = Applicant_form_data::join('applicant_wise_statuses as t1', function ($join) {
                            $join->on('t1.Applicant_id', '=', 'applicant_form_data.id')
                                ->whereRaw('t1.id = (
                                    SELECT MAX(id)
                                    FROM applicant_wise_statuses
                                    WHERE Applicant_id = applicant_form_data.id
                                )');
                        })
                        ->leftJoin('work_experience_applicant_form as t7', function ($join) {
                            $join->on('t7.applicant_form_id', '=', 'applicant_form_data.id')
                                ->whereRaw('t7.id = (
                                    SELECT MAX(id)
                                    FROM work_experience_applicant_form
                                    WHERE applicant_form_id = applicant_form_data.id
                                )');
                        })
                        ->leftJoin('countries as t2', 't2.id', '=', 'applicant_form_data.country')
                        ->leftJoin('vacancies as t4', 't4.id', '=', 'applicant_form_data.Parent_v_id')
                        ->leftJoin('resort_positions as t5', 't5.id', '=', 't4.position')
                        ->leftJoin('applicant_inter_view_details as t8', function ($join) {
                            $join->on('t8.Applicant_id', '=', 'applicant_form_data.id')
                                ->whereRaw('t8.id = (
                                    SELECT MAX(id)
                                    FROM applicant_inter_view_details
                                    WHERE Applicant_id = applicant_form_data.id
                                )');
                        })
                        ->selectRaw('
                            applicant_form_data.id,
                            applicant_form_data.passport_no,
                            t2.name as countryName,
                            applicant_form_data.first_name,
                            applicant_form_data.last_name,
                            t7.work_start_date,
                            t7.work_end_date,
                            applicant_form_data.Total_Experiance as total_work_exp,
                            applicant_form_data.email,
                            applicant_form_data.Application_date,
                            applicant_form_data.mobile_number as contact,
                            applicant_form_data.employment_status,
                            t1.status,
                            t1.As_ApprovedBy,
                            applicant_form_data.passport_photo,
                            applicant_form_data.notes,
                            t1.status as ApplicantStatus,
                            t5.position_title,
                            t7.job_title,
                            t1.id as applicant_status_id,
                            t8.Status as InterviewStatus,
                            t4.rank as vacancy_rank
                        ')
                        ->whereIn('t1.status', ['Sortlisted By Wisdom AI', 'Sortlisted', 'Round', 'Selected', 'Complete', 'Offer Letter Sent', 'Offer Letter Accepted', 'Offer Letter Rejected', 'Contract Sent', 'Contract Accepted', 'Contract Rejected'])
                        ->where('applicant_form_data.Parent_v_id', $id1)
                        ->where('applicant_form_data.resort_id', $resort_id);

                    // HR and GM see all applicants, others only see applicants for their department
                    $userDeptId = $this->resort->GetEmployee->Dept_id ?? null;
                    $userRank = $this->resort->GetEmployee->rank ?? null;
                    $userDeptNameCheck = \App\Models\ResortDepartment::where('id', $userDeptId)->value('name');
                    $isHrDept = Common::isHRDepartment($userDeptId);
                    $isGm = (int)$userRank === 8;
                    if (!$isHrDept && !$isGm) {
                        $Applicant_form_data1->where('t5.dept_id', $userDeptId);
                    }

                    $Applicant_form_data1->orderBy('applicant_form_data.id', 'desc');

                    if (isset($searchTerm)) {
                        $Applicant_form_data1->where(function ($query) use ($searchTerm) {
                            $query->whereRaw("CONCAT(applicant_form_data.first_name, ' ', applicant_form_data.last_name) LIKE ?", ["%$searchTerm%"])
                                ->orWhere('applicant_form_data.email', 'like', "%$searchTerm%")
                                ->orWhere('t2.name', 'like', "%$searchTerm%")
                                ->orWhere('t5.position_title', 'like', "%$searchTerm%")
                                ->orWhere('t7.job_title', 'like', "%$searchTerm%")
                                ->orWhereRaw("CONCAT(applicant_form_data.Total_Experiance, ' ', 'year') LIKE ?", ["%$searchTerm%"])
                                ->orWhere('applicant_form_data.passport_no', 'like', "%$searchTerm%")
                                ->orWhere('applicant_form_data.mobile_number', 'like', "%$searchTerm%");

                            try {
                                $date = Carbon::createFromFormat('d-m-Y', $searchTerm)->format('Y-m-d');
                                $query->orWhere('applicant_form_data.Application_date', 'like', "%$date%");
                            } catch (\Exception $e) {
                                // Handle invalid date format gracefully
                            }
                        });
                    }

                    $Applicant_form_data = $Applicant_form_data1->get()
                        ->map(function ($applicant) use ($config, $resort_Location) {
                            // Map applicant fields
                            $applicant->name = ucfirst($applicant->first_name . ' ' . $applicant->last_name);
                            $applicant->Application_date = Carbon::parse($applicant->Application_date)->format('d M Y');
                            $applicant->rank_name = $config[$applicant->As_ApprovedBy] ?? 'Wisdom AI';
                            

                            if($applicant->passport_photo)
                            {
                            $getFileapplicant = Common::GetApplicantAWSFile($applicant->passport_photo);

                            $getFileapplicant =  $getFileapplicant['NewURLshow'];
                            }
                            else
                            {
                                $getFileapplicant = null;
                            }
                            $applicant->profileImg = $getFileapplicant;
                            $applicant->Notes = base64_encode($applicant->notes);
                            $applicant->applicant_id = base64_encode($applicant->applicant_status_id);
                            return $applicant;
                        });
            $userDeptName = \App\Models\ResortDepartment::where('id', $this->resort->GetEmployee->Dept_id ?? 0)->value('name');
            $isHrUser = Common::isHRDepartment($this->resort->GetEmployee->Dept_id ?? null);
            return datatables()->of($Applicant_form_data)
            ->addColumn('action', function ($row) use ($isHrUser) {
                $id = base64_encode($row->id);
                $actions = '<a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary me-1 userApplicants-btn" data-id="'.$row->applicant_id.'" data-bs-toggle="tooltip" data-bs-placement="top" title="View Applicant"><i class="fa-solid fa-eye"></i></a>
                        <a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary ApplicantsNotes" data-notes="'.$row->Notes.'" data-id="'.$id.'" data-bs-toggle="tooltip" data-bs-placement="top" title="Notes"><i class="fa-solid fa-note-sticky"></i></a>
                        <a href="javascript:void(0)" class="btn btn-sm ta-btn-accent waiInsightsBtn" data-id="'.$id.'" data-bs-toggle="tooltip" data-bs-placement="top" title="WAI Insights — CV vs Job Description"><i class="fa-solid fa-robot"></i></a>';

                // Show Selected/Rejected buttons when final round is complete (only for HR)
                if ($isHrUser) {
                    $finalRank = Common::getFinalRoundRank($row->vacancy_rank);
                    if ($row->ApplicantStatus == 'Complete' && $row->As_ApprovedBy == $finalRank) {
                        $actions .= ' <a href="javascript:void(0)" class="btn btn-sm btn-success selectCandidateBtn" data-id="'.$id.'" data-applicantstatusid="'.$row->applicant_id.'" data-bs-toggle="tooltip" title="Select"><i class="fa-solid fa-check"></i></a>';
                        $actions .= ' <a href="javascript:void(0)" class="btn btn-sm btn-danger rejectCandidateBtn" data-id="'.$id.'" data-applicantstatusid="'.$row->applicant_id.'" data-bs-toggle="tooltip" title="Reject"><i class="fa-solid fa-xmark"></i></a>';
                    }
                }

                // Only HR department users can send offer letters and contracts
                if ($isHrUser) {
                    // Show Send Offer Letter button when Selected
                    if ($row->ApplicantStatus == 'Selected') {
                        $actions .= ' <a href="javascript:void(0)" class="btn btn-sm btn-warning sendOfferLetterBtn" data-id="'.$id.'" data-applicantstatusid="'.$row->applicant_id.'" data-bs-toggle="tooltip" title="Send Offer Letter"><i class="fa-solid fa-file-contract"></i></a>';
                    }

                    // Show Send Contract button when Offer Letter Accepted
                    if ($row->ApplicantStatus == 'Offer Letter Accepted') {
                        $actions .= ' <a href="javascript:void(0)" class="btn btn-sm btn-info sendContractBtn" data-id="'.$id.'" data-applicantstatusid="'.$row->applicant_id.'" data-bs-toggle="tooltip" title="Send Contract"><i class="fa-solid fa-file-signature"></i></a>';
                    }
                }

                return $actions;
            })
            ->addColumn('details-control', function ($row) {
                return '<a class="a-link collapsed" data-bs-toggle="collapse" data-bs-target="#collapseRow'.$row->id.'" aria-expanded="false" aria-controls="collapseRow'.$row->id.'">Interview Details</a>';
            })
            ->addColumn('InvitationStatus', function ($row) {
                // Check applicant status first
                if ($row->ApplicantStatus === 'Rejected') {
                    return '<span class="badge bg-danger">Rejected</span>';
                } elseif ($row->ApplicantStatus === 'Selected') {
                    return '<span class="badge bg-success">Selected</span>';
                }

                $status = $row->InterviewStatus ?? null;
                if ($status === 'Pending Review') {
                    return '<span class="badge bg-warning text-dark">Pending Review</span>';
                } elseif ($status === 'Invitation Sent') {
                    return '<span class="badge bg-info text-white">Invitation Sent</span>';
                } elseif ($status === 'Slot Booked') {
                    return '<span class="badge bg-success">Accepted</span>';
                } elseif ($status === 'Invitation Rejected') {
                    return '<span class="badge bg-danger">Declined</span>';
                } elseif ($status === 'Slot Not Booked' || $status === 'Active') {
                    return '<span class="badge bg-secondary">Pending</span>';
                }
                return '<span class="badge bg-light text-dark">-</span>';
            })
            ->addColumn('Stage', function ($row) {

                $string ='';
                if($row->As_ApprovedBy == 0)
                {
                    $string ='<span class="badge badge-themeSkyblue">' .$row->ApplicantStatus.'</span>';
                }
                elseif($row->As_ApprovedBy != 0 && $row->ApplicantStatus == 'Sortlisted')
                {
                    $string ='<span class="badge badge-themeBlue">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                elseif(in_array($row->ApplicantStatus, ['Round', 'Complete']))
                {
                    $badgeClass = 'badge-themeBlue';
                    if ($row->As_ApprovedBy == 2) $badgeClass = 'badge-themePurple';
                    elseif ($row->As_ApprovedBy == 8) $badgeClass = 'badge-themePink';
                    $string ='<span class="badge '.$badgeClass.'">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                elseif($row->ApplicantStatus == 'Selected')
                {
                    $string ='<span class="badge badge-themeSuccess">'. $row->ApplicantStatus.'</span>';
                }
                elseif( $row->ApplicantStatus  == 'Rejected')
                {
                    $string ='<span class="badge badge-themeDanger">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                elseif($row->ApplicantStatus == 'Offer Letter Sent')
                {
                    $string ='<span class="badge bg-warning text-dark">Offer Letter Sent</span>';
                }
                elseif($row->ApplicantStatus == 'Offer Letter Accepted')
                {
                    $string ='<span class="badge bg-success">Offer Letter Accepted</span>';
                }
                elseif($row->ApplicantStatus == 'Offer Letter Rejected')
                {
                    $string ='<span class="badge bg-danger">Offer Letter Rejected</span>';
                }
                elseif($row->ApplicantStatus == 'Contract Sent')
                {
                    $string ='<span class="badge bg-info text-white">Contract Sent</span>';
                }
                elseif($row->ApplicantStatus == 'Contract Accepted')
                {
                    $string ='<span class="badge bg-success">Contract Accepted</span>';
                }
                elseif($row->ApplicantStatus == 'Contract Rejected')
                {
                    $string ='<span class="badge bg-danger">Contract Rejected</span>';
                }
                return $string;
            })
            ->rawColumns(['action', 'details-control', 'InvitationStatus', 'Stage'])
            ->make(true);
        }
    }

    public function ApplicantNote(Request $request)
    {
        $ApplicantNote = $request->ApplicantNote;
        $Applicant_id =  base64_decode($request->Applicant_id);

        $validator = Validator::make($request->all(), [
            'ApplicantNote' => 'required|max:250',
        ],
        [
            'ApplicantNote.required' => 'Please write something.',
            'ApplicantNote.max' => 'The note cannot exceed 250 characters.',
        ]);

        if($validator->fails())
        {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();
        try
        {

            $Applicant_form_data = Applicant_form_data::where('resort_id', $this->resort->resort_id)->find( $Applicant_id);
            if (!$Applicant_form_data || !$this->mayViewApplicant($Applicant_form_data)) {   // R11-M4
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
            }
            // Store notes as JSON keyed by user_id so each user has their own note
            $existingNotes = json_decode($Applicant_form_data->notes, true) ?? [];
            if (!is_array($existingNotes) || (is_array($existingNotes) && !empty($existingNotes) && !array_key_exists(array_key_first($existingNotes), $existingNotes))) {
                // Legacy plain text note — clear it
                $existingNotes = [];
            }
            $existingNotes[$this->resort->id] = $ApplicantNote;
            $Applicant_form_data->update(['notes' => json_encode($existingNotes)]);
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Note saved successfully!',
            ]);



       }
       catch (\Exception $e)
       {
           DB::rollBack();
           \Log::emergency("File: " . $e->getFile());
           \Log::emergency("Line: " . $e->getLine());
           \Log::emergency("Message: " . $e->getMessage());
           return response()->json(['error' => 'Failed to Upload  data'], 500);
       }
    }

    public function TaUserApplicantsSideBar($id)
    {

        $resort_Location =  Auth::guard('resort-admin')->user()->resort->resort_id;
        $Applicant_form_data = Applicant_form_data::leftJoin('applicant_wise_statuses as t1', function ($join) {
                        $join->on('t1.Applicant_id', '=', 'applicant_form_data.id')
                            ->whereRaw('t1.id = (
                                SELECT MAX(id)
                                FROM applicant_wise_statuses
                                WHERE Applicant_id = applicant_form_data.id
                            )');
                    })

                    ->leftJoin('education_applicant_form as t2', 't2.applicant_form_id', '=', 'applicant_form_data.id')
                    ->leftJoin('countries as t4', 't4.id', '=', 'applicant_form_data.country')
                    ->leftJoin('vacancies as t6', 't6.id', '=', 'applicant_form_data.Parent_v_id')
                    ->leftJoin('resort_positions as t7', 't7.id', '=', 't6.position')
                    ->leftJoin('resort_departments as t8', 't8.id', '=', 't7.dept_id')
                    ->leftJoin('applicant_inter_view_details as t9', function ($join) {
                        $join->on('t9.Applicant_id', '=', 'applicant_form_data.id')
                            ->whereRaw('t9.id = (
                                SELECT MAX(id)
                                FROM applicant_inter_view_details
                                WHERE Applicant_id = applicant_form_data.id
                            )');
                    })
                    ->selectRaw('
                        applicant_form_data.id,
                        applicant_form_data.resort_id,
                        applicant_form_data.Application_date,
                        applicant_form_data.first_name,
                        applicant_form_data.last_name,
                        applicant_form_data.gender,
                        applicant_form_data.dob,
                        applicant_form_data.email,
                        applicant_form_data.mobile_number,
                        applicant_form_data.country,
                        applicant_form_data.state,
                        applicant_form_data.city,
                        applicant_form_data.pin_code,
                        applicant_form_data.employment_status,
                        applicant_form_data.passport_no,
                        t2.educational_level as Education,
                        applicant_form_data.address_line_one,
                        applicant_form_data.address_line_two,
                        applicant_form_data.NotiesPeriod,
                        applicant_form_data.SalaryExpectation,
                        t4.name as CountryName,
                        t1.status as ApplicantStatus,
                        t7.position_title,t7.id as position_id,
                        t1.As_ApprovedBy,
                        t1.id as ApplicantStatusID,
                        applicant_form_data.passport_photo,
                        applicant_form_data.notes,
                        applicant_form_data.notes_by,
                        applicant_form_data.id as ApplicantID,
                        applicant_form_data.passport_img,
                        applicant_form_data.curriculum_vitae,
                        applicant_form_data.full_length_photo,
                         applicant_form_data.Total_Experiance,
                        t6.rank as vacancy_rank,
                        t8.name as DepartmentName,
                        t7.dept_id as dept_id,
                        t6.id as vacancy_id,
                        t6.salary as vacancy_salary,
                        t6.budgeted_salary as vacancy_budgeted_salary,
                        t6.allowance as vacancy_allowance,
                        t6.amount_unit as vacancy_currency,
                        t9.InterViewDate,
                        t9.ApplicantInterviewtime,
                        t9.ResortInterviewtime,
                        t9.MeetingLink,
                        t1.Comments,
                        applicant_form_data.ai_analysis,
                        applicant_form_data.ai_analysis_generated_at
                    ') // Removed the trailing comma here
                    ->where('t1.id', base64_decode($id))
                    ->where('applicant_form_data.resort_id', $this->resort->resort_id)
                    ->first();

            // R11-M4: department / interview-round scope, same as the other by-id endpoints.
            if (!$Applicant_form_data || !$this->mayViewApplicant(Applicant_form_data::where('resort_id', $this->resort->resort_id)->find($Applicant_form_data->ApplicantID))) {
                return response()->json(['success' => false, 'message' => 'Applicant record not found.'], 404);
            }

            $VideoQuestions = applicant_form_job_assessment::leftjoin("video_questions as t1","t1.id","=","applicant_form_job_assessment.question_id")
                                                            ->where("applicant_form_job_assessment.applicant_form_id",$Applicant_form_data->ApplicantID)
                                                            ->where("applicant_form_job_assessment.question_type","video")
                                                            ->get(['t1.VideoQuestion','video_path']);

            $SimpleQuestions = applicant_form_job_assessment::leftjoin("questionnaire_children as t1","t1.id","=","applicant_form_job_assessment.question_id")
                                                            ->where("applicant_form_job_assessment.applicant_form_id",$Applicant_form_data->ApplicantID)
                                                            ->where("applicant_form_job_assessment.question_type",null)
                                                            ->get(['t1.Question','applicant_form_job_assessment.response','applicant_form_job_assessment.multiple_responses']);



            $config = config('settings.Position_Rank');

            $InterViewRound = Common::getInterviewRoundsForPosition($Applicant_form_data->vacancy_rank);
            $finalRoundRank = Common::getFinalRoundRank($Applicant_form_data->vacancy_rank);
            if($Applicant_form_data->passport_photo)
            {
                $getFileapplicant = Common::GetApplicantAWSFile($Applicant_form_data->passport_photo);
                $getFileapplicant =  $getFileapplicant['NewURLshow'];
            }
            else
            {
                $getFileapplicant = null;
            }
            $Applicant_form_data->profileImg = $getFileapplicant;
            $Applicant_form_data->rank_name = $config[$Applicant_form_data->As_ApprovedBy] ?? 'Unknown Rank';
            $Applicant_form_data->InterViewDate =   Carbon::parse($Applicant_form_data->InterViewDate)->format('d M Y');

            $ApplicantWiseStatusFinal = ApplicantWiseStatus::where("Applicant_id", $Applicant_form_data->ApplicantID)
                                                        ->orderBy('status', 'asc') // Sort by "status" in ascending order
                                                        ->whereIn('status',['Complete','Round','Sortlisted'])
                                                        ->get(["Applicant_id", "As_ApprovedBy", "status"]);
            $HrSortlisted = ApplicantWiseStatus::where("Applicant_id", $Applicant_form_data->ApplicantID)
                                                        ->where('As_ApprovedBy', '!=', 0)
                                                        ->first(["Applicant_id", "As_ApprovedBy", "status"]);

            $CompliteWiseStatusFinal = ApplicantWiseStatus::where("Applicant_id", $Applicant_form_data->ApplicantID)
                                                            ->orderBy('status', 'asc') // Sort by "status" in ascending order
                                                            ->whereIn('status',['Complete','Selected'])
                                                            ->get(["Applicant_id", "As_ApprovedBy", "status"])
                                                            ->map(function($s) use($config){
                                                                $config = config('settings.Position_Rank');
                                                                $s->rank_name = $config[$s->As_ApprovedBy] ?? 'Unknown Rank';
                                                                return $s;
                                                            });
            $completeRound=array();
            $approved_keys = array_keys($InterViewRound);
            foreach($CompliteWiseStatusFinal as $c)
            {

                $completeRound[$c->As_ApprovedBy] = $c->rank_name;
            }
            

            $InterviewComments = ApplicantWiseStatus::leftjoin('applicant_inter_view_details as t1', function ($join) {
                                                                $join->on('t1.ApplicantStatus_id', '=', 'applicant_wise_statuses.id')
                                                                    ->whereRaw('t1.id = (SELECT MAX(id) FROM applicant_inter_view_details WHERE ApplicantStatus_id = applicant_wise_statuses.id)');
                                                            })
                                                            ->leftJoin('resort_admins as t9', 't9.id', '=', 't1.interviewer_id')
                                                            ->where("applicant_wise_statuses.Applicant_id", $Applicant_form_data->ApplicantID)
                                                            ->orderBy('applicant_wise_statuses.id', 'asc')
                                                            ->whereNotIn('applicant_wise_statuses.status',['Sortlisted By Wisdom AI','Rejected','Rejected By Wisdom AI'])
                                                            ->get([
                                                                            "applicant_wise_statuses.id as status_id",
                                                                            "applicant_wise_statuses.Applicant_id",
                                                                            "t1.InterViewDate",'t1.ApplicantInterviewtime',
                                                                            "t1.ResortInterviewtime","applicant_wise_statuses.As_ApprovedBy",
                                                                            "applicant_wise_statuses.status",
                                                                            "applicant_wise_statuses.Comments",
                                                                            "applicant_wise_statuses.As_ApprovedBy",
                                                                            "t1.MeetingLink",
                                                                            "t9.first_name as interviewer_first_name",
                                                                            "t9.last_name as interviewer_last_name",
                                                                            "t1.Status as interview_status",
                                                                            "t1.rejection_reason as interview_rejection_reason"
                                                                            ])
                                                            ->Map(function($s) use($config){
                                                                $config = config('settings.Position_Rank');
                                                                $s->rank_name = $config[$s->As_ApprovedBy] ?? 'Unknown Rank';
                                                                $s->InterViewDate = !empty($s->InterViewDate) ? Carbon::parse($s->InterViewDate)->format('d M Y') : null;
                                                                return $s;
                                                            });

                                                            // dd(  $InterviewComments,$Applicant_form_data->ApplicantID);

            $CurrentRank= $this->resort->GetEmployee->rank ?? null;
            $interview_assesment_response = InterviewAssessmentResponseForm::join('employees as t1','t1.Admin_Parent_id','=','interview_assessment_responses.interviewer_id')
            ->where('interviewee_id',$Applicant_form_data->ApplicantID)->get(['interview_assessment_responses.id','interview_assessment_responses.form_id','interview_assessment_responses.interviewer_id','interview_assessment_responses.interviewee_id','interview_assessment_responses.interviewer_signature','interview_assessment_responses.responses','t1.rank']);

            // dd($interview_assesment_response);

            $ApplicantLanguage = ApplicantLanguage::where('applicant_form_id', $Applicant_form_data->ApplicantID)->get(['language','level']);
            $WorkExperiences = \App\Models\Work_experience_applicant_form::where('applicant_form_id', $Applicant_form_data->ApplicantID)->get(['job_title','employer_name','job_description_work','work_start_date','work_end_date','currently_working']);
            $CurrentRankOFUser = $this->resort->GetEmployee->rank ?? null;
            $userDeptName = \App\Models\ResortDepartment::where('id', $this->resort->GetEmployee->Dept_id ?? null)->value('name');
            $isHrDepartment = Common::isHRDepartment($this->resort->GetEmployee->Dept_id ?? null);

            if($Applicant_form_data->passport_photo)
            {
               $getFileapplicant = Common::GetApplicantAWSFile($Applicant_form_data->passport_photo);

               $getFileapplicant =  $getFileapplicant['NewURLshow'];
            }
            else
            {
                $getFileapplicant = null;
            }


        $currentUserId = $this->resort->id;

        // Fetch offer letter and contract records for this applicant
        $offerContract = ApplicantOfferContract::where('applicant_id', $Applicant_form_data->ApplicantID)
            ->orderByDesc('id')
            ->get();

        // Fetch budget data for the position
        $resortId = $this->resort->resort_id;
        $positionBudget = ResortVacantBudgetCost::where('position_id', $Applicant_form_data->position_id)
            ->where('resort_id', $resortId)
            ->where('year', date('Y'))
            ->first();

        $budgetCosts = ResortBudgetCost::where('resort_id', $resortId)
            ->where('status', 'active')
            ->get(['id', 'cost_title', 'particulars', 'amount', 'cost_type', 'frequency', 'is_payroll_allowance']);

        // Fetch existing salary allocation for this applicant
        $salaryAllocation = ApplicantSalaryAllocation::where('applicant_id', $Applicant_form_data->ApplicantID)
            ->where('resort_id', $resortId)
            ->first();

        // R11-M4: salary allocation, budget and offer/contract records are HR's — not sent to an interviewer.
        if (!Common::hasFullDataAccess()) {
            $offerContract = collect();
            $positionBudget = null;
            $budgetCosts = collect();
            $salaryAllocation = null;
            $Applicant_form_data->vacancy_salary = $Applicant_form_data->vacancy_budgeted_salary = $Applicant_form_data->vacancy_allowance = null;
        }

        $view =  view('resorts.renderfiles.TaUserApplicantsSideBar',compact('currentUserId','getFileapplicant','CurrentRankOFUser','isHrDepartment','ApplicantLanguage','WorkExperiences','InterviewComments','CurrentRank','HrSortlisted','completeRound','ApplicantWiseStatusFinal','Applicant_form_data','InterViewRound','SimpleQuestions','VideoQuestions','interview_assesment_response','finalRoundRank','offerContract','positionBudget','budgetCosts','salaryAllocation'))->render();
        return response()->json([
            'success' => true,
            'view'=>$view,
            'message' => 'Note saved successfully!',
        ]);
    }

    /** Generate (or regenerate) the "Analyze Of AI" summary for an applicant,
     *  from their interview notes + all status comments, via OpenRouter. */
    public function GenerateApplicantAiAnalysis($id)
    {
        $applicantId = base64_decode($id);
        $applicant = Applicant_form_data::where('resort_id', $this->resort->resort_id)->find($applicantId);
        if (!$applicant || !$this->mayViewApplicant($applicant)) {   // R11-M4
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }

        $comments = ApplicantWiseStatus::where('Applicant_id', $applicantId)
            ->whereNotNull('Comments')
            ->where('Comments', '!=', '')
            ->pluck('Comments')
            ->flatMap(function ($raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return collect($decoded)->pluck('comment')->filter();
                }
                return [$raw];
            })
            ->filter()
            ->values();

        $notes = $applicant->notes;

        if (empty($notes) && $comments->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No notes or comments yet to analyze.']);
        }

        $key = config('services.openrouter.key');
        if (empty($key)) {
            return response()->json(['success' => false, 'message' => 'AI service is not configured (missing OpenRouter API key).']);
        }

        $prompt = "You are an HR assistant. Based only on the interview notes and comments below for a job "
            . "applicant, write a short (3-5 sentence) objective analysis covering the candidate's strengths, "
            . "concerns, and an overall hiring recommendation. Do not invent facts not present in the text.\n\n"
            . "Notes:\n" . ($notes ?: 'None') . "\n\n"
            . "Comments:\n" . ($comments->isNotEmpty() ? $comments->map(fn($c, $i) => ($i + 1) . ". " . $c)->implode("\n") : 'None');

        // Same notes + comments = same summary: cached per resort by sha256 of the exact prompt
        // (AiProcessingCache logs a hit to ai_usage; the real call is logged below with its tokens).
        $model = \App\Services\Ai\AiModels::for('ta.applicant_summary');
        try {
            $result = \App\Services\AiProcessingCache::remember((int) $this->resort->resort_id, 'ta.applicant_summary', $prompt,
                function () use ($key, $model, $prompt) {
                    $started = microtime(true);
                    $resp = Http::withToken($key)
                        ->withHeaders([
                            'HTTP-Referer' => config('app.url', 'https://app.thewisdom.ai'),
                            'X-Title'      => 'HRVMS Wisdom AI',
                        ])
                        ->timeout(30)
                        ->post(rtrim(config('services.openrouter.base_url'), '/') . '/chat/completions', [
                            'model'       => $model,
                            'messages'    => [
                                ['role' => 'system', 'content' => 'You are a concise, factual HR analyst.'],
                                ['role' => 'user', 'content' => $prompt],
                            ],
                            'temperature' => 0.3,
                            'max_tokens'  => 300,
                            'usage'       => ['include' => true],
                        ]);
                    $analysis = $resp->successful() ? trim($resp->json('choices.0.message.content') ?? '') : '';
                    \App\Services\Ai\AiUsage::record(array_filter(\App\Services\Ai\AiUsage::fromOpenRouter((array) $resp->json()), fn ($v) => $v !== null) + [
                        'resort_id'   => (int) $this->resort->resort_id,
                        'feature'     => 'ta.applicant_summary',
                        'provider'    => 'openrouter',
                        'model'       => $model,
                        'duration_ms' => (int) ((microtime(true) - $started) * 1000),
                        'status'      => $analysis !== '' ? 'ok' : 'error',
                    ]);
                    if (!$resp->successful()) {
                        return ['__error' => 'AI service error (HTTP ' . $resp->status() . ').'];
                    }
                    return $analysis !== '' ? ['analysis' => $analysis] : ['__error' => 'AI returned an empty response.'];
                }, $model, ['feature' => 'ta.applicant_summary', 'provider' => 'openrouter']);

            if (isset($result['__error'])) {
                return response()->json(['success' => false, 'message' => $result['__error']]);
            }
            $analysis = $result['analysis'];

            $applicant->ai_analysis = $analysis;
            $applicant->ai_analysis_generated_at = now();
            $applicant->save();

            return response()->json(['success' => true, 'analysis' => $analysis]);
        } catch (\Throwable $e) {
            \Log::error('GenerateApplicantAiAnalysis failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to generate analysis.']);
        }
    }

    public function getApplicantWiseGridWise(Request $request)
    {

        $config = config('settings.Position_Rank');
        $resort_id =  $this->resort->resort_id;
        $id1  = base64_decode($request->id);
        $resort_Location =  Auth::guard('resort-admin')->user()->resort->resort_id;
        $searchTerm = $request->searchTerm;
        $Applicant_form_data1 = Applicant_form_data::join('applicant_wise_statuses as t1', function ($join) {
            $join->on('t1.Applicant_id', '=', 'applicant_form_data.id')
                ->whereRaw('t1.id = (
                    SELECT MAX(id)
                    FROM applicant_wise_statuses
                    WHERE Applicant_id = applicant_form_data.id
                )');
        })
         ->join('work_experience_applicant_form as t7', function ($join) {
            $join->on('t7.applicant_form_id', '=', 'applicant_form_data.id')
                ->whereRaw('t1.id = (
                    SELECT MAX(id)
                    FROM applicant_wise_statuses
                    WHERE Applicant_id = applicant_form_data.id
                )');
        })
        // TA audit M8: the applicant's own latest job (was joined on t3.id = applicant id, i.e. someone else's row).
        ->leftJoin('work_experience_applicant_form as t3', function ($join) {
            $join->on('t3.applicant_form_id', '=', 'applicant_form_data.id')
                ->whereRaw('t3.id = (SELECT MAX(id) FROM work_experience_applicant_form WHERE applicant_form_id = applicant_form_data.id)');
        })
        ->leftJoin('countries as t2', 't2.id', '=', 'applicant_form_data.country')
        ->leftJoin('vacancies as t4', 't4.id', '=', 'applicant_form_data.Parent_v_id')
        ->leftJoin('resort_positions as t5', 't5.id', '=', 't4.position')
        ->selectRaw('
            applicant_form_data.id,
            applicant_form_data.passport_no,
            t2.name as countryName,
            applicant_form_data.first_name,
            applicant_form_data.last_name,
            t3.work_start_date,
            t3.work_end_date,
            applicant_form_data.Total_Experiance as total_work_exp,
            applicant_form_data.email,
            applicant_form_data.Application_date,
            applicant_form_data.mobile_number as contact,
            applicant_form_data.employment_status,
            t1.status,
            t1.As_ApprovedBy,
            applicant_form_data.passport_photo,
            applicant_form_data.notes,
            t1.status as ApplicantStatus,
            t5.position_title,
            t7.job_title,
            t1.id as applicant_status_id,
            t4.rank as vacancy_rank

        ')
        ->whereIn('t1.status', ['Sortlisted By Wisdom AI', 'Sortlisted', 'Round', 'Selected', 'Complete', 'Offer Letter Sent', 'Offer Letter Accepted', 'Offer Letter Rejected', 'Contract Sent', 'Contract Accepted', 'Contract Rejected'])
        ->where('applicant_form_data.Parent_v_id', $id1)
        ->where('applicant_form_data.resort_id', $resort_id)
        ->orderBy('applicant_form_data.id', 'desc');

        // HR and GM see all applicants, others only see applicants at their interview round
        $loggedInRank = $this->resort->GetEmployee->rank ?? null;
        $userDeptNameCheck = \App\Models\ResortDepartment::where('id', $this->resort->GetEmployee->Dept_id ?? 0)->value('name');
        $isHrDept = Common::isHRDepartment($this->resort->GetEmployee->Dept_id ?? null);
        $isGm = (int)$loggedInRank === 8;
        if (!$isHrDept && !$isGm) {
            $Applicant_form_data1->where('t1.As_ApprovedBy', $loggedInRank);
        }

        // Search functionality
        if (isset($searchTerm)) {
            $Applicant_form_data1->where(function ($query) use ($searchTerm) {
                $query->whereRaw("CONCAT(applicant_form_data.first_name, ' ', applicant_form_data.last_name) LIKE ?", ["%$searchTerm%"])
                    ->orWhere('applicant_form_data.email', 'like', "%$searchTerm%")
                    ->orWhere('t2.name', 'like', "%$searchTerm%")
                    ->orWhere('t5.position_title', 'like', "%$searchTerm%")
                    ->orWhere('t7.job_title', 'like', "%$searchTerm%")
                    ->orWhere('applicant_form_data.passport_no', 'like', "%$searchTerm%")
                    ->orWhere('applicant_form_data.mobile_number', 'like', "%$searchTerm%");
            });
        }

        $Applicant_form_data = $Applicant_form_data1->paginate(10);

        $Applicant_form_data->getCollection()->transform(function ($applicant) use ($config, $resort_Location) {
            $config = config('settings.Position_Rank');
            $applicant->rank = $applicant->As_ApprovedBy; // Approved By field
            $applicant->name = ucfirst($applicant->first_name . ' ' . $applicant->last_name);
            $applicant->Application_date = Carbon::parse($applicant->Application_date)->format('d M Y');
            $applicant->rank_name = $config[$applicant->As_ApprovedBy] ?? 'Wisdom AI'; // Map rank_name from config
            if($applicant->passport_photo)
            {
            $getFileapplicant = Common::GetApplicantAWSFile($applicant->passport_photo);

            $getFileapplicant =  $getFileapplicant['NewURLshow'];
            }
            else
            {
                $getFileapplicant = null;
            }
            $applicant->profileImg = $getFileapplicant; 
            $applicant->Notes = base64_encode($applicant->notes);
            // $applicant->applicant_id = base64_encode($applicant->id);
            $applicant->applicant_id=  base64_encode($applicant->applicant_status_id);

            return $applicant;
        });

        // Pagination links
        $pagination = $Applicant_form_data->links()->render();


            $userDeptName = \App\Models\ResortDepartment::where('id', $this->resort->GetEmployee->Dept_id ?? 0)->value('name');
            $isHrDepartment = Common::isHRDepartment($this->resort->GetEmployee->Dept_id ?? null);
            $view = view("resorts.talentacquisition.Applicants.gridviwe",compact('pagination','Applicant_form_data','isHrDepartment'))->render();
            return response()->json([
                'success' => true,
                'view'=>$view,


            ]);
    }

    public function getApplicantWiseNotes($id)
    {

        try{
            $Applicant_form_data =  Applicant_form_data::where('resort_id', $this->resort->resort_id)->find(base64_decode($id));
            if (!$Applicant_form_data || !$this->mayViewApplicant($Applicant_form_data)) {   // R11-M4
                return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
            }
            return response()->json(['success' => true, 'notes' => $Applicant_form_data->notes], 200);
        }
        catch( \Exception $e )
        {
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add Get the data.'], 500);

        }
    }

    public function ApplicantWiseStatus(Request $request)
    {


            $applicant_id = base64_decode($request->Applicant_id);
            $RowId=  $request->RowId;
            $EmailTamplete = TaEmailTemplate::where('Resort_id',$this->resort->resort_id)
                                        ->orderByDesc("id")
                                        ->get();
            $rank = $this->resort->GetEmployee->rank ?? null;

            $resort_id = $this->resort->resort_id;
            $config = config('settings.Position_Rank');



                $StatusApplicantStatus = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
                    ->join('applicant_wise_statuses as t4', function ($join) {
                        $join->on('t4.Applicant_id', '=', 't1.id')
                            ->whereRaw('t4.id = (
                                SELECT MAX(id)
                                FROM applicant_wise_statuses
                                WHERE Applicant_id = t1.id
                            )');
                    })
                    ->leftjoin('applicant_inter_view_details as t3', function ($join) {
                        $join->on('t3.Applicant_id', '=', 't1.id')
                            ->whereRaw('t3.id = (
                                SELECT MAX(id)
                                FROM applicant_inter_view_details
                                WHERE Applicant_id = t1.id
                            )');
                    })
                    ->leftjoin("resort_positions as t5", "t5.id", "=", "vacancies.position")
                    ->where('vacancies.Resort_id', $resort_id)
                    ->where('t4.id', $applicant_id)
                    ->selectRaw('
                        t1.id as Applicant_id,
                        t1.Application_date,
                        t1.passport_photo,
                        t1.first_name,
                        t1.last_name,
                        t1.gender,
                        t1.mobile_number as Contact,
                        t1.email as Email,
                        t3.InterViewDate,
                        t3.ApplicantInterviewtime,
                        t3.ResortInterviewtime,
                        t3.Status AS InterviewStatus,
                        t3.MeetingLink,
                        t4.status as ApplicantStatus,
                        t4.As_ApprovedBy,
                        t5.position_title as Position,
                        t4.id as ApplicantStatus_id,
                        vacancies.Resort_id,
                        t3.id as InterView_id,
                        t3.EmailTemplateId,
                        vacancies.rank as vacancy_rank,
                        t3.rejection_reason as interviewRejectionReason
                    ')
                    ->first();
                if ($StatusApplicantStatus) {


                    if ($StatusApplicantStatus)
                    {
                       
                        $StatusApplicantStatus->rank_name = $config[$StatusApplicantStatus->As_ApprovedBy] ?? 'Unknown Rank';
                        $StatusApplicantStatus->ApplicantStatus_raw = $StatusApplicantStatus->ApplicantStatus;
                        $StatusApplicantStatus->applied_date_raw = $StatusApplicantStatus->Application_date; // sortable; AppliedDate below is d M Y text
                        $StatusApplicantStatus->AppliedDate = Carbon::parse($StatusApplicantStatus->Application_date)->format('d M Y');

                        $StatusApplicantStatus->MalidivanTime = (isset($StatusApplicantStatus->ResortInterviewtime)) ?$StatusApplicantStatus->ResortInterviewtime: '-';
                        $StatusApplicantStatus->ApplicantTime = (isset($StatusApplicantStatus->ApplicantInterviewtime)) ?$StatusApplicantStatus->ApplicantInterviewtime :   '-';
                        $StatusApplicantStatus->InterviewStatus = $StatusApplicantStatus->InterviewStatus ?? 'Slot Not Booked';
                        // Override interview status for completed/post-interview statuses
                        $postInterviewStatuses = ['Complete', 'Selected', 'Rejected', 'Offer Letter Sent', 'Offer Letter Accepted', 'Offer Letter Rejected', 'Contract Sent', 'Contract Accepted', 'Contract Rejected'];
                        if (in_array($StatusApplicantStatus->ApplicantStatus, $postInterviewStatuses)) {
                            $StatusApplicantStatus->InterviewStatus = 'Completed';
                        }
                        $StatusApplicantStatus->Date = (isset($StatusApplicantStatus->InterViewDate) && $StatusApplicantStatus->InterViewDate !="0000-00-00") ?  Carbon::parse($StatusApplicantStatus->InterViewDate)->format('d M Y') : '-';
                        // Badge logic

                        $badgeThemes = [
                            'Sortlisted' => 'badge-themeBlue',
                            'Round' => [
                                2 => 'badge-themePurple',
                                3 => 'badge-themeBlue',
                                8 => 'badge-themePink'
                            ],
                            'Complete' => [
                                2 => 'badge-themePurple',
                                3 => 'badge-themeBlue',
                                8 => 'badge-themePink'
                            ],
                            'Selected' => 'badge-themeSuccess',
                            'Rejected' => 'badge-themeDanger',
                        ];

                        if (isset($badgeThemes[$StatusApplicantStatus->ApplicantStatus])) {
                            if (is_array($badgeThemes[$StatusApplicantStatus->ApplicantStatus]))
                            {
                                $theme = $badgeThemes[$StatusApplicantStatus->ApplicantStatus][$StatusApplicantStatus->As_ApprovedBy] ?? 'badge-themeDefault';
                            }
                            else
                            {
                                $theme = $badgeThemes[$StatusApplicantStatus->ApplicantStatus];
                            }
                            $StatusApplicantStatus->ApplicantStatus = "<span class='badge $theme'>{$StatusApplicantStatus->rank_name} {$StatusApplicantStatus->ApplicantStatus}</span>";
                        } else {
                            $StatusApplicantStatus->ApplicantStatus = "<span class='badge badge-themeDefault'>{$StatusApplicantStatus->ApplicantStatus}</span>";
                        }



                        if( $StatusApplicantStatus->rank_name =="HR")
                        {
                            $StatusApplicantStatus->round  = "Introductory Round";
                            $StatusApplicantStatus->Interviewer ="HR Manager";
                        }
                        else if( $StatusApplicantStatus->rank_name =="GM")
                        {
                            $StatusApplicantStatus->round  = "Final Round";
                            $StatusApplicantStatus->Interviewer ="General Manager";
                        }
                        else if( $StatusApplicantStatus->rank_name =="HOD")
                        {
                            $StatusApplicantStatus->round  = "Techincal Round";
                            $StatusApplicantStatus->Interviewer ="Head Of Department";
                        }
                        else
                        {
                            $StatusApplicantStatus->round  = "Final Round";
                            $StatusApplicantStatus->Interviewer = $StatusApplicantStatus->rank_name;
                        }
                        $StatusApplicantStatus->ApplicantID = base64_encode($StatusApplicantStatus->Applicant_id);

                        $StatusApplicantStatus->ApplicantStatus_id = base64_encode($StatusApplicantStatus->ApplicantStatus_id);
                        $StatusApplicantStatus->Interview_id = base64_encode($StatusApplicantStatus->InterView_id);

                        // Determine next round info when status is Complete
                        $nextRound = null;
                        if ($StatusApplicantStatus->ApplicantStatus_raw == 'Complete') {
                            $posRounds = Common::getInterviewRoundsForPosition($StatusApplicantStatus->vacancy_rank);
                            $roundKeysList = array_keys($posRounds);
                            $currentIdx = array_search((int)$StatusApplicantStatus->As_ApprovedBy, $roundKeysList);
                            if ($currentIdx !== false && $currentIdx < count($roundKeysList) - 1) {
                                $nextKey = $roundKeysList[$currentIdx + 1];
                                $nextName = $posRounds[$nextKey];
                                $nextRoundType = 'Final Round';
                                $nextInterviewer = $nextName;
                                if ($nextName == 'HR') { $nextRoundType = 'Introductory Round'; $nextInterviewer = 'HR Manager'; }
                                elseif ($nextName == 'HOD') { $nextRoundType = 'Technical Round'; $nextInterviewer = 'Head Of Department'; }
                                elseif ($nextName == 'GM') { $nextRoundType = 'Final Round'; $nextInterviewer = 'General Manager'; }
                                $nextRound = [
                                    'rank_name' => $nextName,
                                    'round' => $nextRoundType,
                                    'Interviewer' => $nextInterviewer,
                                    'Date' => '-',
                                    'MalidivanTime' => '-',
                                    'ApplicantTime' => '-',
                                    'InterviewStatus' => 'Pending',
                                    'Interview_id' => null,
                                    'MeetingLink' => null,
                                    'ApplicantStatus_id' => $StatusApplicantStatus->ApplicantStatus_id,
                                ];

                                // Check if a next round status already exists with interview data
                                $nextStatus = ApplicantWiseStatus::where('Applicant_id', $StatusApplicantStatus->Applicant_id)
                                    ->where('As_ApprovedBy', $nextKey)
                                    ->whereIn('status', ['Sortlisted', 'Round', 'Complete'])
                                    ->orderByDesc('id')
                                    ->first();
                                if ($nextStatus) {
                                    $nextInterview = ApplicantInterViewDetails::where('Applicant_id', $StatusApplicantStatus->Applicant_id)
                                        ->where('ApplicantStatus_id', $nextStatus->id)
                                        ->orderByDesc('id')
                                        ->first();
                                    if ($nextInterview) {
                                        $nextRound['Date'] = $nextInterview->InterViewDate ? Carbon::parse($nextInterview->InterViewDate)->format('d M Y') : '-';
                                        $nextRound['MalidivanTime'] = $nextInterview->ResortInterviewtime ?? '-';
                                        $nextRound['ApplicantTime'] = $nextInterview->ApplicantInterviewtime ?? '-';
                                        $nextRound['InterviewStatus'] = $nextInterview->Status ?? 'Pending';
                                        $nextRound['Interview_id'] = base64_encode($nextInterview->id);
                                        $nextRound['MeetingLink'] = $nextInterview->MeetingLink;
                                        $nextRound['ApplicantStatus_id'] = base64_encode($nextStatus->id);
                                        $nextRound['interviewRejectionReason'] = $nextInterview->rejection_reason ?? null;
                                    } else {
                                        $nextRound['ApplicantStatus_id'] = base64_encode($nextStatus->id);
                                    }
                                }
                                // Handle corrupted data from old code: interview record was overwritten with next round data
                                // If status is Complete but interview shows Invitation Sent/Slot Booked, move that data to next round
                                elseif (in_array($StatusApplicantStatus->InterviewStatus, ['Invitation Sent', 'Slot Booked']) && $nextRound['InterviewStatus'] == 'Pending') {
                                    $nextRound['Date'] = $StatusApplicantStatus->Date;
                                    $nextRound['MalidivanTime'] = $StatusApplicantStatus->MalidivanTime;
                                    $nextRound['ApplicantTime'] = $StatusApplicantStatus->ApplicantTime;
                                    $nextRound['InterviewStatus'] = $StatusApplicantStatus->InterviewStatus;
                                    $nextRound['Interview_id'] = $StatusApplicantStatus->Interview_id;
                                    $nextRound['MeetingLink'] = $StatusApplicantStatus->MeetingLink;
                                    // Clear the main row's interview data since it belongs to next round
                                    $StatusApplicantStatus->Date = '-';
                                    $StatusApplicantStatus->MalidivanTime = '-';
                                    $StatusApplicantStatus->ApplicantTime = '-';
                                    $StatusApplicantStatus->InterviewStatus = 'Completed';
                                }
                            }
                        }

                    }
                }

                if (!$StatusApplicantStatus) {
                    return response()->json(['success' => false, 'message' => 'Applicant status not found.'], 404);
                }

                // Build past rounds (completed rounds before the current one)
                $pastRounds = [];
                $isPostInterview = in_array($StatusApplicantStatus->ApplicantStatus_raw, ['Selected', 'Rejected', 'Offer Letter Sent', 'Offer Letter Accepted', 'Offer Letter Rejected', 'Contract Sent', 'Contract Accepted', 'Contract Rejected']);
                $posRoundsAll = Common::getInterviewRoundsForPosition($StatusApplicantStatus->vacancy_rank);
                $allStatuses = ApplicantWiseStatus::where('Applicant_id', $StatusApplicantStatus->Applicant_id)
                    ->whereIn('status', ['Complete', 'Round', 'Sortlisted'])
                    ->orderBy('id')
                    ->get();
                foreach ($posRoundsAll as $rk => $rName) {
                    // For post-interview statuses, include ALL rounds as past; otherwise stop before current round
                    if (!$isPostInterview && (int)$rk == (int)$StatusApplicantStatus->As_ApprovedBy) break;
                    // Prefer 'Complete' status over 'Sortlisted'/'Round' for past rounds
                    $pastStatus = $allStatuses->where('As_ApprovedBy', $rk)->where('status', 'Complete')->first()
                        ?? $allStatuses->where('As_ApprovedBy', $rk)->first();
                    if (!$pastStatus) continue;
                    $pastInterview = ApplicantInterViewDetails::where('Applicant_id', $StatusApplicantStatus->Applicant_id)
                        ->where('ApplicantStatus_id', $pastStatus->id)
                        ->orderByDesc('id')
                        ->first();
                    $roundType = 'Final Round';
                    $interviewer = $rName;
                    if ($rName == 'HR') { $roundType = 'Introductory Round'; $interviewer = 'HR Manager'; }
                    elseif ($rName == 'HOD') { $roundType = 'Technical Round'; $interviewer = 'Head Of Department'; }
                    elseif ($rName == 'GM') { $roundType = 'Final Round'; $interviewer = 'General Manager'; }
                    $templateName = '-';
                    if ($pastInterview && $pastInterview->EmailTemplateId) {
                        $templateName = DB::table('ta_email_templates')->where('id', $pastInterview->EmailTemplateId)->value('TempleteName') ?? '-';
                    }
                    $pastRounds[] = [
                        'rank_name' => $rName,
                        'round' => $roundType,
                        'Interviewer' => $interviewer,
                        'Date' => $pastInterview && $pastInterview->InterViewDate ? Carbon::parse($pastInterview->InterViewDate)->format('d M Y') : '-',
                        'MalidivanTime' => $pastInterview->ResortInterviewtime ?? '-',
                        'ApplicantTime' => $pastInterview->ApplicantInterviewtime ?? '-',
                        'InterviewStatus' => $pastStatus->status == 'Complete' ? 'Completed' : ($pastInterview->Status ?? '-'),
                        'status' => $pastStatus->status,
                        'emailTemplate' => $templateName,
                    ];
                }

                // Lookup email template name for current round
                $currentEmailTemplate = '-';
                if ($StatusApplicantStatus->EmailTemplateId) {
                    $currentEmailTemplate = DB::table('ta_email_templates')->where('id', $StatusApplicantStatus->EmailTemplateId)->value('TempleteName') ?? '-';
                }

                // Fetch rejection reason if offer letter or contract was rejected
                $rejectionReason = null;
                if (in_array($StatusApplicantStatus->ApplicantStatus_raw, ['Offer Letter Rejected', 'Contract Rejected'])) {
                    $type = $StatusApplicantStatus->ApplicantStatus_raw == 'Offer Letter Rejected' ? 'offer_letter' : 'contract';
                    $rejectedRecord = ApplicantOfferContract::where('applicant_id', $StatusApplicantStatus->Applicant_id)
                        ->where('type', $type)
                        ->where('status', 'Rejected')
                        ->orderByDesc('id')
                        ->first();
                    $rejectionReason = $rejectedRecord->rejection_reason ?? null;
                }

                return response()->json([
                    'success' => true,
                    'data' => [
                        'rank_name' => $StatusApplicantStatus->rank_name,
                        'round' => $StatusApplicantStatus->round,
                        'Interviewer' => $StatusApplicantStatus->Interviewer,
                        'Date' => $StatusApplicantStatus->Date,
                        'MalidivanTime' => $StatusApplicantStatus->MalidivanTime,
                        'ApplicantTime' => $StatusApplicantStatus->ApplicantTime,
                        'InterviewStatus' => $StatusApplicantStatus->InterviewStatus,
                        'Resort_id' => $StatusApplicantStatus->Resort_id,
                        'ApplicantID' => $StatusApplicantStatus->ApplicantID,
                        'ApplicantStatus_id' => $StatusApplicantStatus->ApplicantStatus_id,
                        'Interview_id'=>$StatusApplicantStatus->Interview_id,
                        'MeetingLink'=>$StatusApplicantStatus->MeetingLink,
                        'EmailTemplateId' => $StatusApplicantStatus->EmailTemplateId,
                        'emailTemplate' => $currentEmailTemplate,
                        'nextRound' => $nextRound ?? null,
                        'pastRounds' => $pastRounds,
                        'rejectionReason' => $rejectionReason,
                        'applicantStatusRaw' => $StatusApplicantStatus->ApplicantStatus_raw,
                        'interviewRejectionReason' => $StatusApplicantStatus->interviewRejectionReason ?? null,
                    ],
                ]);


    }

    // public function SortlistedApplicants($id)
    // {
    //   $id = base64_decode($id);
    // }

    // public function ApplicantTimeZoneget(Request $request)
    // {

    //     $ApplicantID=base64_decode($request->ApplicantID);
    //     $Applicant_form_data = Applicant_form_data::leftJoin('countries as t1',"t1.id","=","applicant_form_data.country")
    //     ->where('applicant_form_data.id',$ApplicantID)->first(['applicant_form_data.*','t1.flag_url']);
    //     $Round = $request->Round;
    //     $InterviewType = $request->InterviewType;
    //     $view = view("resorts.renderfiles.TimezoneModel",compact('Applicant_form_data','Round','InterviewType'))->render();

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'Slots Fetched Successfully!',
    //         'view'=>$view,
    //     ]);
    // }

    public function ApplicantTimeZoneget(Request $request)
    {
        // dd($request);
        $InterviewDate = $request->InterviewDate;
        $ApplicantID = base64_decode($request->ApplicantID);
        $Applicant_form_data = Applicant_form_data::leftJoin('countries as t1', "t1.id", "=", "applicant_form_data.country")
            ->where('applicant_form_data.id', $ApplicantID)
            ->where('applicant_form_data.resort_id', $this->resort->resort_id)
            ->first(['applicant_form_data.*', 't1.flag_url']);

        $Round = $request->Round;
        $InterviewType = $request->InterviewType;

        // Get all booked interview slots for this resort on this date (across all interviewers)
        $interviewerId = $this->resort->id;
        $resortId = $this->resort->resort_id;
        // TA audit M1 (rule 10): only this interviewer's or this candidate's bookings block a slot.
        $bookedSlots = ApplicantInterViewDetails::where('InterViewDate', $InterviewDate)
            ->whereIn('Status', ['Pending Review', 'Invitation Sent', 'Slot Booked'])
            ->where('resort_id', $resortId)
            ->where(fn ($q) => $q->where('interviewer_id', $interviewerId)->orWhere('Applicant_id', $ApplicantID))
            ->get();
        // dd($bookedSlots);

        // Prepare the booked slots with interviewer info
        $bookedTimes = $bookedSlots->map(function ($slot) use ($interviewerId) {
            $bookedByName = '';
            if ($slot->interviewer_id) {
                $interviewer = \App\Models\ResortAdmin::select('first_name', 'last_name')
                    ->where('id', $slot->interviewer_id)->first();
                if ($interviewer) {
                    $bookedByName = ucwords($interviewer->first_name . ' ' . $interviewer->last_name);
                }
            }
            return [
                'ResortInterviewtime' => $slot->ResortInterviewtime,
                'ApplicantInterviewtime' => $slot->ApplicantInterviewtime,
                'is_own' => ($slot->interviewer_id == $interviewerId),
                'booked_by' => $bookedByName,
            ];
        })->toArray();

        $view = view("resorts.renderfiles.TimezoneModel", compact('Applicant_form_data', 'Round', 'InterviewType', 'bookedTimes'))->render();

        return response()->json([
            'success' => true,
            'message' => 'Slots Fetched Successfully!',
            'view' => $view,
        ]);
    }


    public function InterviewRequest(Request $request)
    {
        // dd($request->all());
       
            $Round =  $request->Round??"HR";
            $InterviewType = $request->InterviewType??'Introductory';
            $TimeSlotsFormdate = $request->TimeSlotsFormdate;
            $ApplicantID = base64_decode($request->ApplicantID);
            $ApplicantStatus_id = base64_decode($request->ApplicantStatus_id);
            // Resort_id must be the authenticated caller's own resort — it was
            // previously taken straight from the POST body, letting a client
            // schedule/overwrite interview records for any other resort's applicant.
            $Resort_id = $this->resort->resort_id;

            // Fetch resort details
            $resort_details = Resort::find($Resort_id); // Use find() instead of where()->get() for a single result.
            // dd($resort_details);
            if (!$resort_details) {
                return response()->json(['error' => 'Organization not found'], 404);
            }

            // Every Applicant_form_data::find($ApplicantID) below is otherwise
            // unscoped — a client on resort A could pass resort B's applicant
            // id and this method would create an interview row (resort_id=A)
            // pointing at resort B's applicant, and email them. Gate once here
            // instead of scoping each of the 3 lookups separately.
            $verifiedApplicant = Applicant_form_data::where('id', $ApplicantID)->where('resort_id', $Resort_id)->first();
            if (!$verifiedApplicant) {
                return response()->json(['error' => 'Applicant not found'], 404);
            }
            // Audit run-5 N3/W7: the status row must be this applicant's, and only HR or the
            // holder of the round being scheduled may create/overwrite its interview row.
            $roundStatus = ApplicantWiseStatus::where('id', $ApplicantStatus_id)->where('Applicant_id', $verifiedApplicant->id)->first();
            if (!$roundStatus) {
                return response()->json(['success' => false, 'message' => 'Applicant status not found.'], 404);
            }
            $roundRank = (int) $roundStatus->As_ApprovedBy;
            if ($roundStatus->status == 'Complete') {   // scheduling the next round (created below)
                $vacancyForGate = Vacancies::where('id', $verifiedApplicant->Parent_v_id)->where('Resort_id', $Resort_id)->first();
                $gateKeys = array_map('intval', array_keys(Common::getInterviewRoundsForPosition($vacancyForGate->rank ?? null)));
                $gateIdx = array_search($roundRank, $gateKeys, true);
                if ($gateIdx !== false && isset($gateKeys[$gateIdx + 1])) {
                    $roundRank = $gateKeys[$gateIdx + 1];
                }
            }
            if (!Common::canManageEmployeeRecords() && !self::holdsRound($this->resort, $roundRank, $verifiedApplicant)) {
                return response()->json(['success' => false, 'message' => 'You are not authorized to schedule this interview round.'], 403);
            }

            $interviewerId = $this->resort->id;
            // interviewer_id column stores a resort_admins id (compared against
            // ResortAdmin elsewhere in this method) — track the matching
            // employees.id alongside it separately, since notifyEmployees()
            // needs the employee id space, not the resort_admins one.
            $interviewerEmployeeId = $this->resort->GetEmployee->id ?? null;
            $resortTime = $request->ResortInterviewtime ?? $request->MalidivanManualTime1;
            $applicantTime = $request->ApplicantInterviewtime ?? $request->ApplicantManualTime1;
            // TA audit L1 (rule 10): a real Y-m-d date, today or later (a bad format used to throw a 500).
            $dateCheck = Validator::make($request->all(), ['TimeSlotsFormdate' => 'required|date_format:Y-m-d|after_or_equal:today']);
            if ($dateCheck->fails()) {
                return response()->json(['success' => false, 'message' => 'Pick an interview date from today onwards.'], 422);
            }
            $interviewDate = $request->TimeSlotsFormdate;
            $timeToCheck = $request->MalidivanManualTime1 ?? $resortTime;

            // TA audit L8: everything written below (the next-round status row, the interview row) is one transaction.
            DB::beginTransaction();

            // If current status is "Complete", create a new Sortlisted status for the next round
            $currentStatus = ApplicantWiseStatus::find($ApplicantStatus_id);
            if ($currentStatus && $currentStatus->status == 'Complete') {
                $applicantData = Applicant_form_data::find($ApplicantID);
                $vacancy = $applicantData ? \App\Models\Vacancies::find($applicantData->Parent_v_id) : null;
                $positionRounds = Common::getInterviewRoundsForPosition($vacancy ? $vacancy->rank : null);
                $roundKeys = array_keys($positionRounds);
                $currentIdx = array_search((int)$currentStatus->As_ApprovedBy, $roundKeys);
                if ($currentIdx !== false && $currentIdx < count($roundKeys) - 1) {
                    $nextRoundRank = $roundKeys[$currentIdx + 1];
                    $newStatus = ApplicantWiseStatus::create([
                        'Applicant_id' => $ApplicantID,
                        'As_ApprovedBy' => $nextRoundRank,
                        'status' => 'Sortlisted',
                    ]);
                    $ApplicantStatus_id = $newStatus->id;
                }
            }

            // Determine the correct interviewer for this round
            $statusForRound = ApplicantWiseStatus::find($ApplicantStatus_id);
            if ($statusForRound) {
                $roundRank = $statusForRound->As_ApprovedBy;
                $loggedInRank = $this->resort->GetEmployee->rank ?? null;
                if ($roundRank && $roundRank != $loggedInRank) {
                    $applicantForRound = Applicant_form_data::find($ApplicantID);
                    $vacancyForRound = $applicantForRound ? Vacancies::find($applicantForRound->Parent_v_id) : null;
                    if ($vacancyForRound) {
                        $roundEmployee = Employee::where('rank', $roundRank)
                            ->where('Dept_id', $vacancyForRound->department)
                            ->where('resort_id', $Resort_id)
                            ->where('status', 'Active')
                            ->first();
                        if ($roundEmployee) {
                            $interviewerId = $roundEmployee->Admin_Parent_id;
                            $interviewerEmployeeId = $roundEmployee->id;
                        }
                    }
                }
            }

            // TA audit M3 (rule 10): a sent or booked interview is changed only through Reschedule, which tells the candidate.
            $openInterview = ApplicantInterViewDetails::where('resort_id', $Resort_id)->where('Applicant_id', $ApplicantID)
                ->where('ApplicantStatus_id', $ApplicantStatus_id)->whereIn('Status', ['Invitation Sent', 'Slot Booked'])->exists();
            if ($openInterview) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'An invitation for this round was already sent. Use Reschedule to change it, so the candidate is told.'], 422);
            }

            // TA audit M1 (rule 10): a clash is only the same interviewer or the same candidate at an overlapping
            // time (slots are 30 minutes); different interviewers may both use 10:00.
            if ($timeToCheck) {
                $toMinutes = function ($t) {
                    $c = date_parse(trim((string) $t));
                    return ($c['hour'] === false) ? null : $c['hour'] * 60 + (int) $c['minute'];
                };
                $wanted = array_filter(array_map($toMinutes, explode(',', $timeToCheck)), fn ($m) => $m !== null);
                $existingBookings = ApplicantInterViewDetails::where('resort_id', $Resort_id)
                    ->where('InterViewDate', $interviewDate)
                    ->whereIn('Status', ['Pending Review', 'Invitation Sent', 'Slot Booked'])
                    ->where(fn ($q) => $q->where('interviewer_id', $interviewerId)->orWhere('Applicant_id', $ApplicantID))
                    ->where(fn ($q) => $q->where('Applicant_id', '!=', $ApplicantID)->orWhere('ApplicantStatus_id', '!=', $ApplicantStatus_id))
                    ->get();
                foreach ($existingBookings as $booking) {
                    // A booked interview holds its chosen time; a pending/sent one holds every offered time.
                    foreach (array_filter(array_map($toMinutes, explode(',', (string) $booking->ResortInterviewtime)), fn ($m) => $m !== null) as $b) {
                        foreach ($wanted as $w) {
                            if (abs($w - $b) < 30) {
                                DB::rollBack();
                                $who = (int) $booking->Applicant_id === (int) $ApplicantID ? 'this candidate already has an interview' : 'the interviewer already has another interview';
                                return response()->json(['success' => false, 'message' => 'Time ' . sprintf('%02d:%02d', intdiv($w, 60), $w % 60) . ' clashes: ' . $who . ' at that time.']);
                            }
                        }
                    }
                }
            }

            // Update or create Applicant Interview Details
            $ApplicantInterViewDetails = ApplicantInterViewDetails::updateOrCreate(
                [
                    'resort_id' => $Resort_id,
                    'Applicant_id' => $ApplicantID,
                    'ApplicantStatus_id' => $ApplicantStatus_id
                ],
                [
                    'Status' => 'Pending Review',
                    'ResortInterviewtime' => $resortTime,
                    'ApplicantInterviewtime' => $applicantTime,
                    'InterViewDate' => $interviewDate,
                    'EmailTemplateId' => $request->EmailTemplate,
                    // Only accept https:// links (T-07) — this is stored
                    // and later rendered as a raw <a href>; a javascript:
                    // URI here would execute when HR clicks "Join".
                    'MeetingLink' => (str_starts_with((string) $request->MeetingLink, 'https://')) ? $request->MeetingLink : '',
                    'interviewer_id' => $interviewerId,
                    'invitation_token' => Str::uuid(),
                    'token_expires_at' => ApplicantOfferContract::tokenExpiry(),
                ]
            );

            // Fetch applicant form data
            $Applicant_form_data = Applicant_form_data::find($ApplicantID);
            if (!$Applicant_form_data) {
                DB::rollBack();
                return response()->json(['error' => 'Applicant data not found'], 404);
            }

            if ($interviewerEmployeeId) {
                try {
                    Common::notifyEmployees(
                        $Resort_id,
                        [$interviewerEmployeeId],
                        'Interview Scheduled',
                        'You have been scheduled to interview ' . trim($Applicant_form_data->first_name . ' ' . $Applicant_form_data->last_name) . ' on ' . $interviewDate . '.',
                        'Talent Acquisition',
                        $ApplicantInterViewDetails->id
                    );
                } catch (\Exception $e) {
                    \Log::warning('Interview scheduling notification failed: ' . $e->getMessage());
                }
            }

            DB::commit();

            // Get effective rank for Todo data (EXCOM in HR → rank 3, etc.)
            $rank = $this->resort->GetEmployee->rank ?? null;
            $effectiveRank = $rank;
            if (!in_array($rank, [3, 7, 8])) {
                $empDeptName = \App\Models\ResortDepartment::where('id', $this->resort->GetEmployee->Dept_id ?? null)->value('name');
                if (Common::isHRDepartment($this->resort->GetEmployee->Dept_id ?? null)) {
                    $effectiveRank = 3;
                }
            }
            $TodoData = Common::GmApprovedVacancy($Resort_id, $effectiveRank);
            $TodoDataview = view('resorts.renderfiles.TaTodoList', compact('TodoData'))->render();

            // fianl Response

            $Final_response_data = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
                    ->join("countries as t2", "t2.id", "=", "t1.country")
                    ->join('applicant_wise_statuses as t4', function ($join) {
                        $join->on('t4.Applicant_id', '=', 't1.id');
                    })

                    ->Join('applicant_inter_view_details as t3', function ($join) {
                        $join->on('t3.Applicant_id', '=', 't1.id')
                            ->whereRaw('t3.id = (
                                SELECT MAX(id)
                                FROM applicant_inter_view_details
                                WHERE Applicant_id = t1.id
                            )');
                    })
                    ->join("resort_positions as t5", "t5.id", "=", "vacancies.position")
                    ->join("resort_departments as t6", "t6.id", "=", "t5.dept_id")
                    ->where('t1.id',            $ApplicantID)
                    ->where('t4.id',            $ApplicantStatus_id)
                    ->selectRaw('
                        t1.id as Applicant_id,
                        t1.Application_date,
                        t1.passport_photo,
                        t1.first_name,
                        t1.last_name,
                        t1.gender,
                        t1.mobile_number as Contact,
                        t1.email as Email,
                        t2.name AS Nationality,
                        t3.InterViewDate,
                        t3.ApplicantInterviewtime,
                        t3.ResortInterviewtime,
                        t3.Status AS InterviewStatus,
                        t3.MeetingLink,
                        t4.As_ApprovedBy AS ApprovedBy,
                        t4.status AS ApplicationStatus,
                        t5.position_title as Position,
                        t4.id as ApplicantStatus_id,
                        t6.name as Department
                    ')
                    ->first();
                    $InterViewDate = Carbon::parse($Final_response_data->InterViewDate)->format('d M Y');
                    $FianlResponse ='';
                    // dd($Final_response_data);
                    if($Final_response_data)
                    {
                        $FianlResponse ='<tr>
                            <th>Name:</th>
                            <td>'.e(ucfirst($Final_response_data->first_name.' '.$Final_response_data->last_name)).'</td>
                        </tr>
                        <tr>
                            <th>Position:</th>
                            <td>'.$Final_response_data->Position.'</td>
                        </tr>
                        <tr>
                            <th>Department:</th>
                            <td>'.$Final_response_data->Department.'</td>
                        </tr>
                        <tr>
                            <th>Interview Date:</th>
                            <td>'.$InterViewDate.'</td>
                        </tr>
                        <tr>
                            <th>Malidivan Time:</th>
                            <td>'.$Final_response_data->ResortInterviewtime.'</td>
                        </tr>
                        <tr>
                            <th>Applicant Time:</th>
                            <td>'.$Final_response_data->ApplicantInterviewtime.'</td>
                        </tr>';
                        if($Final_response_data->MeetingLink) {
                            $FianlResponse .= '<tr>
                                <th>Meeting Link:</th>
                                <td><a href="'.$Final_response_data->MeetingLink.'" target="_blank">'.$Final_response_data->MeetingLink.'</a></td>
                            </tr>';
                        }
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'Please review the details before sending.',
                        'InterViewDate' => $InterViewDate,
                        'TodoDataview' => $TodoDataview,
                        'Final_response_data' => $FianlResponse,
                        'interview_id' => base64_encode($ApplicantInterViewDetails->id),
                        'email_template_id' => $request->EmailTemplate,
                    ]);

       DB::beginTransaction();
        try {  } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to upload data'], 500);
        }
    }

    public function SendInterviewEmail(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $interviewId = base64_decode($request->interview_id);
        $templateId = $request->email_template_id;

        $interview = ApplicantInterViewDetails::where('resort_id', $this->resort->resort_id)->find($interviewId);
        if (!$interview) {
            return response()->json(['success' => false, 'message' => 'Interview record not found.']);
        }

        $applicant = Applicant_form_data::find($interview->Applicant_id);
        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.']);
        }

        $resort = Resort::find($interview->resort_id);
        $vacancy = Vacancies::join('resort_positions as t5', 't5.id', '=', 'vacancies.position')
            ->join('resort_departments as t6', 't6.id', '=', 't5.dept_id')
            ->where('vacancies.id', $applicant->Parent_v_id)
            ->selectRaw('t5.position_title as Position, t6.name as Department')
            ->first();

        $invitationLink = route('resort.interview.invitation.show', $interview->invitation_token);

        $dynamic_data = [
            'candidate_name' => $applicant->first_name . ' ' . $applicant->last_name,
            'position_title' => $vacancy->Position ?? '',
            'resort_name' => $resort->resort_name ?? '',
            'interview_date' => Carbon::parse($interview->InterViewDate)->format('d M Y'),
            'interview_time' => $interview->ApplicantInterviewtime,
            'interview_link' => $invitationLink,
            'meeting_link' => $interview->MeetingLink ?? '',
            'interview_type' => 'Introductory',
            'interview_round' => 'HR',
            'accept_link' => $invitationLink,
            'reject_link' => $invitationLink,
            'department' => $vacancy->Department ?? '',
        ];

        $emailWarning = '';
        try {
            $result = Common::sendTemplateEmail("TalentAcquisition", $templateId, $applicant->email, $dynamic_data);
            if ($result !== true) {
                $emailWarning = ' (Email could not be sent)';
                \Log::warning("Interview email failed: " . $result);
            }
        } catch (\Exception $e) {
            $emailWarning = ' (Email could not be sent)';
            \Log::warning("Interview email exception: " . $e->getMessage());
        }

        // Update status to 'Invitation Sent' after email is confirmed
        // The link's life starts when it is actually emailed.
        $interview->update(['Status' => 'Invitation Sent', 'token_expires_at' => ApplicantOfferContract::tokenExpiry()]);

        return response()->json([
            'success' => true,
            'message' => 'Interview Invitation Sent!' . $emailWarning,
        ]);
    }

    public function DeletePendingInterview(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $interviewId = base64_decode($request->interview_id);
        $interview = ApplicantInterViewDetails::where('resort_id', $this->resort->resort_id)->find($interviewId);

        if (!$interview) {
            return response()->json(['success' => false, 'message' => 'Interview record not found.']);
        }

        // Only allow deleting Pending Review interviews
        if ($interview->Status !== 'Pending Review') {
            return response()->json(['success' => false, 'message' => 'Cannot delete — invitation already sent.']);
        }

        // Delete the interview record
        $interview->delete();

        return response()->json([
            'success' => true,
            'message' => 'Slot information deleted. You can book a new slot.',
        ]);
    }

    /** Tell the candidate their previously-sent interview slot is cancelled. Never throws. */
    private function notifyCandidateInterviewCancelled(ApplicantInterViewDetails $interview, string $reason): void
    {
        try {
            $applicant = Applicant_form_data::find($interview->Applicant_id);
            if (!$applicant || !$applicant->email) {
                return;
            }
            $resortName = Resort::find($interview->resort_id)->resort_name ?? '';
            $date = $interview->InterViewDate ? Carbon::parse($interview->InterViewDate)->format('d M Y') : '';
            $body = '<p>Dear ' . e(ucfirst($applicant->first_name)) . ',</p>'
                . '<p>Your interview' . ($date ? ' scheduled for <strong>' . $date . '</strong>' : '') . ' has been <strong>cancelled</strong>. ' . e($reason) . '</p>'
                . '<p>Regards,<br>HR Team<br>' . e($resortName) . '</p>';
            TaEmailSent::dispatch($applicant->email, 'Interview Cancelled', ['mainbody' => $body], $interview->resort_id);
        } catch (\Exception $e) {
            \Log::warning('Interview cancellation notice failed: ' . $e->getMessage());
        }
    }

    /**
     * Move an existing interview to a new date/time. Reuses the same
     * applicant_inter_view_details row (no second interview row), issues a
     * fresh invitation token and drops it back to 'Pending Review' so HR
     * re-sends via SendInterviewEmail (response carries the ids for that
     * call). A candidate who was already invited/booked is told the old slot
     * is cancelled.
     */
    public function RescheduleInterview(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $request->validate([
            'interview_id' => 'required|string',
            'TimeSlotsFormdate' => 'required|date_format:Y-m-d|after_or_equal:today',
            'ResortInterviewtime' => 'required|string|max:255',
            'ApplicantInterviewtime' => 'required|string|max:255',
            'MeetingLink' => 'nullable|string|max:2048',
        ]);

        $interview = ApplicantInterViewDetails::where('resort_id', $this->resort->resort_id)
            ->find(base64_decode($request->interview_id));
        if (!$interview) {
            return response()->json(['success' => false, 'message' => 'Interview record not found.'], 404);
        }
        if (!in_array($interview->Status, ['Pending Review', 'Invitation Sent', 'Slot Booked', 'Invitation Rejected'], true)) {
            return response()->json(['success' => false, 'message' => 'This interview cannot be rescheduled.'], 422);
        }

        // Same double-booking rule as InterviewRequest() (TA audit M1: same interviewer or same candidate only),
        // minus this interview's own slot.
        $wanted = array_map('trim', explode(',', $request->ResortInterviewtime));
        $others = ApplicantInterViewDetails::where('resort_id', $this->resort->resort_id)
            ->where('InterViewDate', $request->TimeSlotsFormdate)
            ->where('id', '!=', $interview->id)
            ->where(fn ($q) => $q->where('interviewer_id', $interview->interviewer_id)->orWhere('Applicant_id', $interview->Applicant_id))
            ->whereIn('Status', ['Pending Review', 'Invitation Sent', 'Slot Booked'])
            ->get();
        foreach ($others as $other) {
            $clash = array_intersect($wanted, array_map('trim', explode(',', $other->ResortInterviewtime)));
            if ($clash) {
                return response()->json(['success' => false, 'message' => 'Time slot ' . reset($clash) . ' is already booked for another candidate.'], 422);
            }
        }

        $hadInvite = in_array($interview->Status, ['Invitation Sent', 'Slot Booked'], true);
        if ($hadInvite) {
            $this->notifyCandidateInterviewCancelled($interview, 'It is being rescheduled; you will receive a new invitation shortly.');
        }

        $interview->update([
            'InterViewDate' => $request->TimeSlotsFormdate,
            'ResortInterviewtime' => $request->ResortInterviewtime,
            'ApplicantInterviewtime' => $request->ApplicantInterviewtime,
            // Old link belonged to the old slot; only accept a new https one (T-07).
            'MeetingLink' => str_starts_with((string) $request->MeetingLink, 'https://') ? $request->MeetingLink : '',
            'Status' => 'Pending Review',
            'invitation_token' => Str::uuid(),
            'token_expires_at' => ApplicantOfferContract::tokenExpiry(),
            'rejection_reason' => null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Interview rescheduled. Send the invitation to the candidate.',
            'interview_id' => base64_encode($interview->id),
            'email_template_id' => $interview->EmailTemplateId,
        ]);
    }

    /**
     * "Remove from list" on the shortlisted-applicants page = reject the
     * applicant (same Rejected status + Comments the sidebar's reject writes,
     * so they land on the Rejected list) and cancel any open interview slot.
     */
    public function RemoveFromShortlist(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $request->validate([
            'ApplicantStatus_id' => 'required|string',
            'reason' => 'required|string|max:1000',
        ]);

        // applicant_wise_statuses has no resort_id — scope via the owning applicant.
        $status = ApplicantWiseStatus::where('id', base64_decode($request->ApplicantStatus_id))
            ->whereIn('Applicant_id', Applicant_form_data::where('resort_id', $this->resort->resort_id)->select('id'))
            ->first();
        if (!$status) {
            return response()->json(['success' => false, 'message' => 'Applicant status not found.'], 404);
        }
        if (!in_array($status->status, ['Sortlisted', 'Sortlisted By Wisdom AI', 'Round'], true)) {
            return response()->json(['success' => false, 'message' => 'This applicant is not on the shortlist.'], 422);
        }

        $notify = [];
        DB::transaction(function () use ($status, $request, &$notify) {
            $open = ApplicantInterViewDetails::where('resort_id', $this->resort->resort_id)
                ->where('Applicant_id', $status->Applicant_id)
                ->whereIn('Status', ['Pending Review', 'Invitation Sent', 'Slot Booked'])
                ->get();
            foreach ($open as $interview) {
                if ($interview->Status !== 'Pending Review') {
                    $notify[] = clone $interview; // candidate had been told about it
                }
                $interview->update(['Status' => 'Cancelled', 'rejection_reason' => 'Removed from shortlist by HR']);
            }
            $status->update([
                'status' => 'Rejected',
                'Comments' => preg_replace('/[\x00-\x1F\x7F]/u', '', $request->reason),
            ]);
        });

        foreach ($notify as $interview) {
            $this->notifyCandidateInterviewCancelled($interview, 'The process for this application has ended.');
        }

        return response()->json(['success' => true, 'message' => 'Applicant removed from the shortlist and moved to Rejected.']);
    }

    public function ApprovedOrSortApplicantWiseStatus(Request $request)
    {

        $Resort_id =  $this->resort->resort_id;

        $resort_details = Resort::find($Resort_id); // Use find() instead of where()->get() for a single


        if (!$resort_details) {
            return response()->json(['error' => 'Organization not found'], 404);
        }
        $ApplicantID  =   base64_decode($request->ApplicantID);
        $applicantstatusid = $request->applicantstatusid;
        // Handle both plain and base64-encoded status IDs
        if (!is_numeric($applicantstatusid)) {
            $applicantstatusid = base64_decode($applicantstatusid);
        }
        $Rank =  $request->Rank;


        $Progress_Rank = $request->Progress_Rank;
        $interviewRound = $request->interviewRound;

        // applicant_wise_statuses has no resort_id column of its own — scope
        // via the owning applicant_form_data row (Applicant_id) so this can't
        // read/flip another resort's applicant status by guessing the id.
        $ApplicantWiseStatus = ApplicantWiseStatus::where('id', $applicantstatusid)
            ->whereIn('Applicant_id', Applicant_form_data::where('resort_id', $Resort_id)->select('id'))
            ->first();
        if (!$ApplicantWiseStatus) {
            return response()->json(['success' => false, 'message' => 'Applicant status not found.'], 404);
        }

        // N3 (run-4): the applicant id is written into the status row and
        // used to pick the email recipient — it must be this resort's
        // applicant and the same one the status row belongs to.
        $applicant = Applicant_form_data::where('resort_id', $Resort_id)->find($ApplicantID);
        if (!$applicant || (int) $ApplicantWiseStatus->Applicant_id !== (int) $applicant->id) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }
        // Only HR, or an interviewer assigned to this applicant
        // (applicant_inter_view_details.interviewer_id = resort_admins.id).
        $isAssignedInterviewer = ApplicantInterViewDetails::where('resort_id', $Resort_id)
            ->where('Applicant_id', $applicant->id)
            ->where('interviewer_id', $this->resort->id)
            ->exists();
        // Run-5: or the holder of this round's rank (the GM in the GM round) — they are often not
        // the interviewer_id on file (the GM is outside the vacancy's department).
        if (!Common::canManageEmployeeRecords() && !$isAssignedInterviewer
            && !self::holdsRound($this->resort, $ApplicantWiseStatus->As_ApprovedBy, $applicant)) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to change this applicant\'s status.'], 403);
        }
        // The status email template must be one of this resort's templates.
        if ($request->filled('emailTemplateID')
            && !TaEmailTemplate::where('id', $request->emailTemplateID)->where('Resort_id', $Resort_id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Email template not found.'], 404);
        }

        // Get dynamic final round rank for this applicant's position
        $vacancyRank = null;
        if ($applicant && $applicant->Parent_v_id) {
            $vacancy = \App\Models\Vacancies::find($applicant->Parent_v_id);
            $vacancyRank = $vacancy ? $vacancy->rank : null;
        }
        $finalRoundRank = Common::getFinalRoundRank($vacancyRank);
        $positionRounds = Common::getInterviewRoundsForPosition($vacancyRank);

        // TA audit H4 (rule 3): only the pipeline steps, only from the applicant's current (latest) status row and
        // only in order. Offer/contract statuses are written by their own endpoints and the candidate's reply.
        $current = $ApplicantWiseStatus->status;
        $isLatestRow = (int) ApplicantWiseStatus::where('Applicant_id', $applicant->id)->max('id') === (int) $ApplicantWiseStatus->id;
        $allowed = match (true) {
            !$isLatestRow, in_array($current, ['Rejected', 'Contract Accepted'], true) => [],
            (int) $ApplicantWiseStatus->As_ApprovedBy === 0 => ['Sortlisted', 'Rejected'],
            $current === 'Sortlisted' => ['Round', 'Rejected'],
            $current === 'Round' => ['Complete', 'Rejected'],
            $current === 'Complete' => (int) $ApplicantWiseStatus->As_ApprovedBy === (int) $finalRoundRank ? ['Selected', 'Rejected'] : ['Round', 'Rejected'],
            default => ['Rejected'],   // Selected / offer / contract stages: HR may still reject
        };
        if (!in_array($Rank, $allowed, true)) {
            return response()->json(['success' => false, 'message' => 'This step is not allowed from the applicant\'s current stage (' . ($current ?: 'none') . ').'], 422);
        }

        // Determine Approved_By dynamically from interviewRound
        if ($interviewRound == "HRShortlisted") {
            $Approved_By = 3; // Always HR rank for HR shortlisting
        } elseif ($interviewRound == "select") {
            $Approved_By = $finalRoundRank;
        } else {
            // Extract round rank from "RoundName Round", "RoundName Complete", or just "RoundName" (JS strips " Complete")
            $Approved_By = $this->resort->GetEmployee->rank ?? null; // fallback
            foreach ($positionRounds as $rankKey => $roundName) {
                if (str_starts_with($interviewRound, $roundName . ' ') || $interviewRound == $roundName) {
                    $Approved_By = (int) $rankKey;
                    break;
                }
            }
        }

        // H4: a round is completed by its own round, and the next round is exactly the one after it (no skipping).
        $roundKeys = array_map('intval', array_keys($positionRounds));
        if ($Rank === 'Complete' && (int) $Approved_By !== (int) $ApplicantWiseStatus->As_ApprovedBy) {
            return response()->json(['success' => false, 'message' => 'Only the current interview round can be completed.'], 422);
        }
        // Reviewer: from Sortlisted only the round that row is waiting for (the sidebar's rule), never a later one.
        if ($Rank === 'Round' && $current === 'Sortlisted') {
            $expected = in_array((int) $ApplicantWiseStatus->As_ApprovedBy, $roundKeys, true)
                ? (int) $ApplicantWiseStatus->As_ApprovedBy : ($roundKeys[0] ?? null);
            if ($expected !== null && (int) $Approved_By !== $expected) {
                return response()->json(['success' => false, 'message' => 'Interview rounds must be held in order.'], 422);
            }
        }
        if ($Rank === 'Round' && $current === 'Complete') {
            $idx = array_search((int) $ApplicantWiseStatus->As_ApprovedBy, $roundKeys, true);
            if ($idx === false || ($roundKeys[$idx + 1] ?? null) !== (int) $Approved_By) {
                return response()->json(['success' => false, 'message' => 'The next interview round must follow the one just completed.'], 422);
            }
        }

        if ($ApplicantWiseStatus->As_ApprovedBy == 0) {
            // AI shortlisted → create new record
            $applicantstatusid = 0;
        } elseif ($ApplicantWiseStatus->status == "Round" || $ApplicantWiseStatus->status == "Sortlisted") {
            // In a round or just shortlisted → update existing
            $applicantstatusid;
        } elseif ($ApplicantWiseStatus->status == "Complete" && $ApplicantWiseStatus->As_ApprovedBy != $finalRoundRank) {
            // Round complete but not final round → create new record for next round
            $applicantstatusid = 0;
        } elseif ($ApplicantWiseStatus->status == "Complete" && $ApplicantWiseStatus->As_ApprovedBy == $finalRoundRank) {
            // Final round complete → update existing (will be set to Selected)
            $applicantstatusid;
        }

        DB::beginTransaction();
        try
        {
            $updateData = [
                "Applicant_id"=>$ApplicantID,
                "As_ApprovedBy"=>$Approved_By,
                "status"=>$Rank,
            ];
            if ($Rank == "Rejected" && $request->rejectionReason) {
                $updateData["Comments"] = $request->rejectionReason;
            }
            $statusRecord = ApplicantWiseStatus::updateOrCreate(['id'=>$applicantstatusid], $updateData);
            $applicantstatusid = $statusRecord->id;
            DB::Commit();

            // Round marked Complete → the applicant is now ready for the
            // NEXT round, but nobody told that round's interviewer. Resolve
            // them the same way InterviewRequest() does (rank + vacancy's
            // department) and notify, ahead of any slot actually being booked.
            if ($Rank == "Complete" && $vacancyRank) {
                try {
                    $roundKeys = array_keys($positionRounds);
                    $currentIdx = array_search((int) $Approved_By, $roundKeys);
                    if ($currentIdx !== false && $currentIdx < count($roundKeys) - 1 && $vacancy) {
                        $nextRoundRank = $roundKeys[$currentIdx + 1];
                        $nextRoundEmployee = Employee::where('rank', $nextRoundRank)
                            ->where('Dept_id', $vacancy->department)
                            ->where('resort_id', $Resort_id)
                            ->where('status', 'Active')
                            ->first();
                        if ($nextRoundEmployee) {
                            Common::notifyEmployees(
                                $Resort_id,
                                [$nextRoundEmployee->id],
                                'Applicant Ready For Your Round',
                                trim(($applicant->first_name ?? '') . ' ' . ($applicant->last_name ?? '')) . ' has completed the previous interview round and is ready for your round.',
                                'Talent Acquisition',
                                $applicantstatusid
                            );
                        }
                    }
                } catch (\Exception $e) {
                    \Log::warning('Next-round interviewer notification failed: ' . $e->getMessage());
                }
            }

            if($Rank =="Complete" || $Rank =="Rejected" || $Rank == "Selected")
            {
                $Final_response_data = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
                ->join("countries as t2", "t2.id", "=", "t1.country")
                ->join('applicant_wise_statuses as t4', function ($join) {
                    $join->on('t4.Applicant_id', '=', 't1.id');
                })
                ->leftJoin('applicant_inter_view_details as t3', function ($join) {
                    $join->on('t3.Applicant_id', '=', 't1.id')
                        ->whereRaw('t3.id = (
                            SELECT MAX(id)
                            FROM applicant_inter_view_details
                            WHERE Applicant_id = t1.id
                        )');
                })
                ->join("resort_positions as t5", "t5.id", "=", "vacancies.position")
                ->join("resort_departments as t6", "t6.id", "=", "t5.dept_id")
                ->leftJoin("employees as emp", "emp.id", "=", "vacancies.reporting_to")
                ->leftJoin("resort_admins as ra", "ra.id", "=", "emp.Admin_Parent_id")
                ->where('t1.id',$ApplicantID)
                ->where('t4.id',$applicantstatusid)
                ->selectRaw('
                    t1.id as Applicant_id,
                    t1.Application_date,
                    t1.passport_photo,
                    t1.first_name,
                    t1.last_name,
                    t1.gender,
                    t1.mobile_number as Contact,
                    t1.email as Email,
                    t2.name AS Nationality,
                    t3.InterViewDate,
                    t3.ApplicantInterviewtime,
                    t3.ResortInterviewtime,
                    t3.Status AS InterviewStatus,
                    t3.MeetingLink,
                    t4.As_ApprovedBy AS ApprovedBy,
                    t4.status AS ApplicationStatus,
                    t5.position_title as Position,
                    t4.id as ApplicantStatus_id,
                    t6.name as Department,
                    vacancies.required_starting_date,
                    vacancies.reporting_to,
                    ra.first_name as AdminFirstName,
                    ra.last_name as AdminLastName
                ')
                ->first();
                
                // dd($Final_response_data);
                
                $InterViewDate = $Final_response_data->InterViewDate
                    ? Carbon::parse($Final_response_data->InterViewDate)->format('d M Y')
                    : '-';
                $dynamic_data = [
                    'candidate_name' => $Final_response_data->first_name . ' ' . $Final_response_data->last_name,
                    'position_title' => $Final_response_data->Position,
                    'resort_name' => $resort_details->resort_name,
                    'interview_round' =>   $interviewRound,
                    'completion_date' => Carbon::now()->format('d M Y'),
                    'interview_date' => $InterViewDate,
                    'department' => $Final_response_data->Department ?? '',
                    'required_starting_date' => $Final_response_data->required_starting_date ?? '',
                    'reporting_to' => trim(($Final_response_data->AdminFirstName ?? '') . ' ' . ($Final_response_data->AdminLastName ?? '')),
                ];
                // dd($dynamic_data);

                // Send email using the BeyondTestApprovalEmail class
                $recipientEmail = $Final_response_data->Email;
                $templateId = $request->emailTemplateID;
                try {
                    $result = Common::sendTemplateEmail("TalentAcquisition",$templateId, $recipientEmail, $dynamic_data);
                    if ($result !== true) {
                        \Log::warning("Status update email failed: " . $result);
                    }
                } catch (\Exception $emailEx) {
                    \Log::warning("Status update email exception: " . $emailEx->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Request Updated!',
            ]);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Upload  data'], 500);
        }

    }
    public function RoundWiseForm(Request $request)
    {
        $ApplicantID  =   base64_decode($request->Applicant_id);

        $Comment         =  $request->Comment;
        DB::beginTransaction();
        try
        {
            // applicant_wise_statuses has no resort_id column of its own —
            // scope via the owning applicant_form_data row so a client can't
            // inject comments onto another resort's applicant status.
            $ApplicantWiseStatus = ApplicantWiseStatus::where('id', $ApplicantID)
                ->whereIn('Applicant_id', Applicant_form_data::where('resort_id', $this->resort->resort_id)->select('id'))
                ->first();
            if (!$ApplicantWiseStatus) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Applicant status not found.'], 404);
            }
            // Store comments as JSON array so multiple users can comment without overwriting
            $existingComments = json_decode($ApplicantWiseStatus->Comments, true) ?? [];
            if (!is_array($existingComments) || (!empty($existingComments) && !isset($existingComments[0]))) {
                // Legacy plain text comment — convert to array
                $legacyComment = $ApplicantWiseStatus->Comments;
                $existingComments = [];
                if (!empty($legacyComment)) {
                    $existingComments[] = ['user_id' => null, 'name' => 'Unknown', 'comment' => $legacyComment];
                }
            }
            $user = Auth::guard('resort-admin')->user();
            $existingComments[] = [
                'user_id' => $user->id,
                'name' => ucfirst($user->first_name) . ' ' . ucfirst($user->last_name),
                'comment' => $Comment,
            ];
            $ApplicantWiseStatus->Comments = json_encode($existingComments);
            $ApplicantWiseStatus->save();
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Comments Saved Succesfully!',

            ]);



        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Upload  data'], 500);
        }
    }

    public function destoryApplicant(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $id = base64_decode($request->base64_id);

        // TA audit H8: the old body called DB::table(...)::where() (a PHP error), so nobody could be removed.
        $Applicant_form_data = Applicant_form_data::where('resort_id', $this->resort->resort_id)->find($id);
        if (!$Applicant_form_data) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }
        // Rule 6 (H7): a hired applicant's offer and contract stay as the hiring record.
        if (\App\Services\TalentAcquisition\ApplicantData::isHired($Applicant_form_data->id)) {
            return response()->json(['success' => false, 'message' => 'This applicant was hired, so their record cannot be deleted.'], 422);
        }
        try {
            \App\Services\TalentAcquisition\ApplicantData::deleteApplicant($Applicant_form_data);
            return response()->json([
                'success' => true,
                'message' => 'Applicant successfully removed from the Talent Pool!..',
            ]);
        } catch (\Exception $e) {
            \Log::emergency("destoryApplicant: " . $e->getMessage() . " Line: " . $e->getLine());
            return response()->json(['success' => false, 'message' => 'Failed to remove the applicant.'], 500);
        }
    }

    public function GetDateclickWiseUpcomingInterview(Request $request)
    {
        $date = $request->date ? Carbon::parse($request->date) : null;
        // Some master dashboards (e.g. master/hr-dashboard) don't render the
        // #Dasboard_resort_id hidden input, so the AJAX POST used to arrive
        // without Resort_id. Client-supplied Resort_id was previously trusted
        // as-is whenever present, letting any caller pull another resort's
        // upcoming-interview data — always use the authenticated user's own
        // resort_id instead, ignoring whatever the client sends.
        $resort_id = optional($this->resort)->resort_id ?? null;
        $currentMonthStart = $request->start ? Carbon::parse($request->start) : Carbon::now()->startOfMonth();
        $currentMonthEnd = $request->end ? Carbon::parse($request->end) : Carbon::now()->endOfMonth();

        $config = config('settings.Position_Rank');
        $loggedInRank = $this->resort->GetEmployee->rank ?? null;

        // Check if user is in HR department (EXCOM in HR should see all like HR)
        $effectiveRank = $loggedInRank;
        if (!in_array($loggedInRank, [3, 7, 8])) {
            $empDeptName = \App\Models\ResortDepartment::where('id', $this->resort->GetEmployee->Dept_id ?? null)->value('name');
            if (Common::isHRDepartment($this->resort->GetEmployee->Dept_id ?? null)) {
                $effectiveRank = 3;
            }
        }

        $UplcomingApplicants1 = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
            ->join("countries as t2", "t2.id", "=", "t1.country")
            ->join('applicant_wise_statuses as t4', function ($join) {
                $join->on('t4.Applicant_id', '=', 't1.id')
                    ->whereRaw('t4.id = (
                        SELECT MAX(id)
                        FROM applicant_wise_statuses
                        WHERE Applicant_id = t1.id
                    )');
            })
            ->whereNotIn('t4.status', ['Rejected'])
            ->join('applicant_inter_view_details as t3', function ($join) {
                $join->on('t3.Applicant_id', '=', 't1.id')
                    ->whereRaw('t3.id = (
                        SELECT MAX(id)
                        FROM applicant_inter_view_details
                        WHERE Applicant_id = t1.id
                    )');
            })
            ->join("resort_positions as t5", "t5.id", "=", "vacancies.position")
            ->join("resort_departments as t6", "t6.id", "=", "t5.dept_id")
            ->whereNotNull('t3.MeetingLink')
            ->where('t3.Status', 'Slot Booked');

        // HR (rank 3) and GM (rank 8) see all interviews, others only see their own round
        if ($effectiveRank != 3 && $effectiveRank != 8) {
            $UplcomingApplicants1->where('t4.As_ApprovedBy', $loggedInRank);
            // HOD (rank 2) only sees their own department
            if ($loggedInRank == 2) {
                $hodDeptId = $this->resort->GetEmployee->Dept_id ?? 0;
                $UplcomingApplicants1->where('vacancies.department', $hodDeptId);
            }
        }

        if ($date) {
            $UplcomingApplicants1->where('t3.InterViewDate', $date);
        } else {
            $UplcomingApplicants1->whereBetween('t3.InterViewDate', [$currentMonthStart, $currentMonthEnd])
            ->orderBy("InterViewDate","asc");
        }

        $UplcomingApplicants = $UplcomingApplicants1
            ->where('vacancies.Resort_id', $resort_id)
            ->selectRaw('
                t1.id as Applicant_id,
                t1.Application_date,
                t1.passport_photo,
                t1.first_name,
                t1.last_name,
                t1.gender,
                t1.mobile_number as Contact,
                t1.email as Email,
                t2.name AS Nationality,
                t3.InterViewDate,
                t3.ApplicantInterviewtime,
                t3.ResortInterviewtime,
                t3.Status AS InterviewStatus,
                t3.MeetingLink,
                t4.As_ApprovedBy AS ApprovedBy,
                t4.status AS ApplicationStatus,
                t5.position_title as Position,
                t4.id as ApplicantStatus_id,
                t3.id as Interview_id,
                t6.name as Department,
                t3.ResortInterviewtime,
                vacancies.id as vacancy_id
            ')
            ->get()

        ->map(function ($item) use($config) {
            $item->applied_date_raw = $item->Application_date; // sortable; AppliedDate below is d M Y text
            $item->AppliedDate = Carbon::parse($item->Application_date)->format('d M Y');

            $item->InterViewDate = $item->InterViewDate ? Carbon::parse($item->InterViewDate)->format('d M Y') : '-';

            $item->MalidivanTime = $item->ResortInterviewtime ?? '-';

            $item->ApplicantTime = $item->ApplicantInterviewtime ?? '-';

            $item->InterviewStatus = $item->InterviewStatus ?? 'Slot Not Booked';
            $item->rank_name = $config[$item->ApprovedBy] ?? 'Unknown Rank';
            return $item;
            })->map(function ($applicant) use ($config) {
            // Map applicant fields
            $applicant->name = ucfirst($applicant->first_name . ' ' . $applicant->last_name);
            $applicant->RealInterViewDate =Carbon::parse($applicant->InterViewDate)->format('Y-m-d');
            $applicant->InterViewDate = Carbon::parse($applicant->InterViewDate)->format('d M');

            $applicant->rank_name = $config[$applicant->ApprovedBy] ?? 'Wisdom AI';
            $applicant->Notes = '';
            $applicant->applicant_id = base64_encode($applicant->ApplicantStatus_id);
            if($applicant->passport_photo)
            {
            $getFileapplicant = Common::GetApplicantAWSFile($applicant->passport_photo);

            $getFileapplicant =  $getFileapplicant['NewURLshow'];
            }
            else
            {
                $getFileapplicant = null;
            }
            $applicant->profileImg = $getFileapplicant;

            return $applicant;
        });

        $string ='';
        $dates =[];
        $today = Carbon::now()->format('Y-m-d');
        if($UplcomingApplicants->isNotEmpty())
        {
            foreach( $UplcomingApplicants as $u)
            {
                  // Always add date for calendar dot
                  array_push($dates, $u->RealInterViewDate);

                  // On initial load (no specific date clicked), only show today and future interviews
                  if (!$date && $u->RealInterViewDate < $today) {
                      continue;
                  }

                  if($u->passport_photo)
                    {
                    $getFileapplicant = Common::GetApplicantAWSFile($u->passport_photo);

                    $getFileapplicant =  $getFileapplicant['NewURLshow'];
                    }
                    else
                    {
                        $getFileapplicant = null;
                    }
                    $applicantUrl = route('resort.ta.Applicants', base64_encode($u->vacancy_id));
                    $string .=  '<a href="'.$applicantUrl.'" style="text-decoration:none;color:inherit;display:block;">
                                <div class="upInterviews-block" style="cursor:pointer;">
                                <div class="img-circle">
                                    <img src="'.$getFileapplicant.'" alt="image">
                                </div>
                                <div>
                                    <h6>'.$u->name.'</h6>
                                    <p>'.$u->Position.'</p>
                                    <span class="badge badge-theme">'.$u->Department.'</span>
                                </div>
                                <div>
                                    <div class="date">'.$u->InterViewDate.'</div>
                                    <div class="time">'.$u->ResortInterviewtime.'</div>
                                </div>
                            </div></a>';
            }
        }

        // ── Onboarding meetings on the calendar ──────────────────────────
        // Pulls from employee_itineraries_meeting (set up via the People
        // Onboarding wizard).
        //
        // Scope: this endpoint is shared with Talent Acquisition module
        // dashboards (TA admin/HR/HOD) which should show ONLY interviews.
        // Onboarding meetings only appear when the request originates from
        // a master/* dashboard — gated by the Referer header.
        //
        // Audience rule: ONLY meeting participants see the meeting. HR /
        // GM / EXCOM / HOD do NOT get a wider view — if they weren't
        // explicitly invited, they don't see it. Keeps the calendar
        // focused on what the logged-in user actually has to attend.
        $referer = (string) $request->header('referer', '');
        $isMasterDashboard = (stripos($referer, '/resort/master/') !== false);

        try {
            $loggedInEmp   = $this->resort->GetEmployee ?? null;
            $loggedInEmpId = (int) ($loggedInEmp->id ?? 0);

            if ($isMasterDashboard && $loggedInEmpId > 0) {
                $meetingsQuery = \App\Models\EmployeeItinerariesMeeting::with([
                    'itiernary.employee.resortAdmin',
                    'itiernary.employee.position',
                    'itiernary.employee.department',
                ])
                ->whereHas('itiernary', fn($q) => $q->where('resort_id', $resort_id))
                ->whereRaw('FIND_IN_SET(?, meeting_participant_ids)', [$loggedInEmpId]);

                if ($date) {
                    $meetingsQuery->whereDate('meeting_date', $date->format('Y-m-d'));
                } else {
                    $meetingsQuery->whereBetween('meeting_date', [
                        $currentMonthStart->format('Y-m-d'),
                        $currentMonthEnd->format('Y-m-d'),
                    ]);
                }

                $myMeetings = $meetingsQuery->orderBy('meeting_date')->orderBy('meeting_time')->get();

                foreach ($myMeetings as $mt) {
                    $iso = \Carbon\Carbon::parse($mt->meeting_date)->format('Y-m-d');
                    array_push($dates, $iso);

                    // On initial month load (no specific date clicked) hide
                    // already-passed meetings — same rule as interviews above.
                    if (!$date && $iso < $today) continue;

                    $candidate = optional($mt->itiernary)->employee;
                    $candidateName = optional(optional($candidate)->resortAdmin)->full_name ?? 'Onboarding';
                    $deptName  = optional(optional($candidate)->department)->name ?? '';
                    $posTitle  = optional(optional($candidate)->position)->position_title ?? '';
                    $photo     = $candidate ? \App\Helpers\Common::getResortUserPicture($candidate->Admin_Parent_id ?? null) : '';
                    $dateLabel = \Carbon\Carbon::parse($mt->meeting_date)->format('d M');
                    $timeLabel = $mt->meeting_time ? \Carbon\Carbon::parse($mt->meeting_time)->format('h:i A') : '';
                    $titleLabel = e($mt->meeting_title ?? 'Onboarding Meeting');

                    // Meeting links saved without a scheme (e.g. "hrmeeting.com")
                    // get treated as RELATIVE by the browser, so clicking turned
                    // into thewisdom.io/resort/master/hrmeeting.com. Prepend
                    // https:// when no scheme is present so it opens externally.
                    $rawLink = trim((string) ($mt->meeting_link ?? ''));
                    if ($rawLink !== '' && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $rawLink)) {
                        $rawLink = 'https://' . ltrim($rawLink, '/');
                    }
                    $link = e($rawLink);

                    // Match the TA interview card markup exactly so the
                    // existing calendar styling carries over cleanly.
                    $string .= '<a href="' . $link . '" target="_blank" style="text-decoration:none;color:inherit;display:block;">
                                <div class="upInterviews-block" style="cursor:pointer;">
                                    <div class="img-circle">
                                        <img src="' . e($photo) . '" alt="image">
                                    </div>
                                    <div>
                                        <h6>' . e($candidateName) . '</h6>
                                        <p>' . $titleLabel . ($posTitle ? ' &middot; ' . e($posTitle) : '') . '</p>
                                        <span class="badge badge-theme">' . ($deptName ?: 'Onboarding') . '</span>
                                    </div>
                                    <div>
                                        <div class="date">' . $dateLabel . '</div>
                                        <div class="time">' . $timeLabel . '</div>
                                    </div>
                                </div>
                                </a>';
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal — keep interviews visible even if meeting fetch errors.
            \Log::warning('Master calendar: onboarding meetings fetch failed: ' . $e->getMessage());
        }

        if(empty($string))
        {
            $string ='<div class="upInterviews-block">
                                <div style="text-align: left;" >
                                    No Record Found
                                </div>
                            </div>';
        }
        return response()->json([
            'success' => true,
            'message' => 'Applicant successfully removed from the Talent Pool!..',
            'view'=>$string,
            'dates'=>$dates,

        ]);
            // dd( $string);
    }
    public function TalentPool(Request $request)
    {
        if(Common::checkRouteWisePermission('resort.ta.TalentPool',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        $page_title="Talent Pool";
        $config = config('settings.Position_Rank');
        $resort_id =  $this->resort->resort_id;
        if($request->ajax())
        {
            $searchTerm = $request->get('searchTerm');
            $ResortDepartment = $request->get('ResortDepartment');
            $Positions = $request->get('Positions');

            $id1  = base64_decode($request->vacanccyId);
            $resort_Location =  Auth::guard('resort-admin')->user()->resort->resort_id;

            $Applicant_form_data1 = Applicant_form_data::join('applicant_wise_statuses as t1', function ($join) {
                $join->on('t1.Applicant_id', '=', 'applicant_form_data.id')
                    ->whereRaw('t1.id = (
                        SELECT MAX(id)
                        FROM applicant_wise_statuses
                        WHERE Applicant_id = applicant_form_data.id
                    )');
            })
            ->join('work_experience_applicant_form as t7', 't7.applicant_form_id', '=', 'applicant_form_data.id')
            ->leftJoin('countries as t2', 't2.id', '=', 'applicant_form_data.country')
            ->leftJoin('vacancies as t4', 't4.id', '=', 'applicant_form_data.Parent_v_id')
            ->leftJoin('resort_positions as t5', 't5.id', '=', 't4.position')
            ->leftJoin('resort_departments as t6', 't6.id', '=', 't5.dept_id')
            ->selectRaw('
                applicant_form_data.id,
                applicant_form_data.passport_no,
                t2.name as countryName,
                applicant_form_data.first_name,
                applicant_form_data.last_name,
                applicant_form_data.Total_Experiance as total_work_exp,
                applicant_form_data.email,
                applicant_form_data.Application_date,
                applicant_form_data.mobile_number as contact,
                applicant_form_data.employment_status,
                t1.status,
                t1.As_ApprovedBy,
                applicant_form_data.passport_photo,
                applicant_form_data.notes,
                t1.status as ApplicantStatus,
                t5.position_title as Position,
                t7.job_title,
                t1.id as applicant_status_id,
                t6.name as Department,
                applicant_form_data.data_retention_month,
                applicant_form_data.data_retention_year,
                applicant_form_data.AIRanking,
                applicant_form_data.Scoring,
                applicant_form_data.passport_img,
                applicant_form_data.curriculum_vitae,
                applicant_form_data.full_length_photo,
                t1.Comments,
                applicant_form_data.created_at,
                applicant_form_data.consent_expiry_date,
                applicant_form_data.consent_status,
                applicant_form_data.availability_status
            ')
            ->whereIn('t1.status', ['Rejected', 'Rejected By Wisdom AI'])
            ->where('applicant_form_data.resort_id', $resort_id)
            ->orderBy('applicant_form_data.id', 'desc');

        // The department filter below (t5.dept_id) was entirely optional and
        // client-supplied — a non-HR/GM user could just omit ResortDepartment
        // (or the UI's hidden-input lock could be bypassed) and see every
        // department's candidates. Enforce the same server-side department
        // scope every other list in this app uses; the client filter still
        // narrows further within whatever scope is allowed.
        $scopedDeptIds = Common::getScopedDepartmentIds();
        if (is_array($scopedDeptIds)) {
            // t5 (resort_positions) is reached via a LEFT JOIN chain from
            // applicant_form_data -> vacancies -> resort_positions, so an
            // applicant record never linked to a vacancy (Parent_v_id = 0,
            // e.g. legacy/manually-added rows) has t5.dept_id = NULL — a
            // plain whereIn() never matches NULL, so those legitimately-
            // unscoped rows silently vanished for every non-full-access
            // user, not just the cross-department ones this was meant to
            // block. (Since TA audit M9 those rows are HR/GM only.)
            // TA audit M9: applicants outside any department (no vacancy/position) are HR/GM only — this branch
            // runs only for scoped users, so they see their own departments' applicants and nothing else.
            $Applicant_form_data1->whereIn('t5.dept_id', $scopedDeptIds);
        }

        // Apply filters
        if (!empty($searchTerm)) {
            $Applicant_form_data1->where(function ($query) use ($searchTerm) {
                $query->whereRaw("CONCAT(applicant_form_data.first_name, ' ', applicant_form_data.last_name) LIKE ?", ["%$searchTerm%"])
                    ->orWhere('applicant_form_data.email', 'like', "%$searchTerm%")
                    ->orWhere('t2.name', 'like', "%$searchTerm%")
                    ->orWhere('t5.position_title', 'like', "%$searchTerm%")
                    ->orWhere('t7.job_title', 'like', "%$searchTerm%")
                    ->orWhereRaw("CONCAT(applicant_form_data.Total_Experiance, ' ', 'year') LIKE ?", ["%$searchTerm%"])
                    ->orWhere('applicant_form_data.passport_no', 'like', "%$searchTerm%")
                    ->orWhere('applicant_form_data.mobile_number', 'like', "%$searchTerm%")
                    ->orWhere('t6.name', 'like', "%$searchTerm%");

                try {
                    $date = Carbon::createFromFormat('d-m-Y', $searchTerm)->format('Y-m-d');
                    $query->orWhere('applicant_form_data.Application_date', 'like', "%$date%");
                } catch (\Exception $e) {
                    // Ignore invalid date formats
                }
            });
        }

        // Apply department filter
        if (!empty($ResortDepartment)) {
            $Applicant_form_data1->where('t5.dept_id', $ResortDepartment);
        }

        // Apply position filter
        if (!empty($Positions)) {
            $Applicant_form_data1->where('t5.id', $Positions);
        }

        // Fetch data
        $Applicant_form_data = $Applicant_form_data1->get()->map(function ($applicant) use ($config, $resort_Location) {
            // Map fields for output
            $applicant->name = ucfirst($applicant->first_name . ' ' . $applicant->last_name);
            $applicant->Application_date = Carbon::parse($applicant->Application_date)->format('d M Y');
            $applicant->rank_name = $config[$applicant->As_ApprovedBy] ?? 'Wisdom AI';

              if($applicant->passport_photo)
                {
                $getFileapplicant = Common::GetApplicantAWSFile($applicant->passport_photo);

                $getFileapplicant =  $getFileapplicant['NewURLshow'];
                }
                else
                {
                    $getFileapplicant = null;
                }
                $applicant->profileImg = $getFileapplicant;
            $applicant->Notes = base64_encode($applicant->notes);
            $applicant->applicant_id = base64_encode($applicant->applicant_status_id);
            if ($applicant->consent_expiry_date && $applicant->consent_status === 'approved') {
                $applicant->ConsentExpiryDate = \Carbon\Carbon::parse($applicant->consent_expiry_date)->format('d M Y');
            } elseif ($applicant->consent_expiry_date && $applicant->consent_status === 'pending') {
                $applicant->ConsentExpiryDate = \Carbon\Carbon::parse($applicant->consent_expiry_date)->format('d M Y') . ' (Pending)';
            } elseif ($applicant->consent_expiry_date) {
                // Was falling through to a broken literal concatenation
                // ($data_retention_month . 'M/' . $data_retention_year . 'Y',
                // e.g. "2M/Y" when the retention year was empty) for any
                // status other than approved/pending — rejected applicants
                // still have a real consent_expiry_date, just show it.
                $applicant->ConsentExpiryDate = \Carbon\Carbon::parse($applicant->consent_expiry_date)->format('d M Y') . ' (' . ucfirst($applicant->consent_status ?? 'Rejected') . ')';
            } else {
                $applicant->ConsentExpiryDate = 'N/A';
            }

            return $applicant;
        });

                $reject_class = '';
                $delete_class = '';
                if(Common::checkRouteWisePermission('resort.ta.TalentPool',config('settings.resort_permissions.edit')) == false){
                    $reject_class = 'd-none';
                }
                if(Common::checkRouteWisePermission('resort.ta.TalentPool',config('settings.resort_permissions.delete')) == false){
                    $delete_class = 'd-none';
                }

            return datatables()->of($Applicant_form_data)
            ->addColumn('action', function ($row) use ($reject_class, $delete_class) {
                $id = base64_encode($row->id);

                return '
                <div class="d-inline-flex gap-1 flex-nowrap white-space-nowrap" style="white-space:nowrap;">
                    <a class="btn btn-sm ta-btn-secondary userApplicants-btn" href="javascript:void(0)" data-id="'.$row->applicant_id.'" title="View Profile"><i class="fa-solid fa-eye"></i></a>
                    <a class="btn btn-sm ta-btn-secondary RejactionReason '.$reject_class.'" data-Rank="'.$row->As_ApprovedBy.'" data-applicant_status_id="'.$row->applicant_status_id.'" data-Comments="'.htmlspecialchars($row->Comments ?? '', ENT_QUOTES).'" href="javascript:void(0)" data-id="'.$row->applicant_id.'" title="Rejection Reason"><i class="fa-solid fa-circle-info"></i></a>
                    <a class="btn btn-sm ta-btn-attention sendConsentRequestBtn" data-id="'.$id.'" href="javascript:void(0)" title="Send Consent Request"><i class="fa-solid fa-file-shield"></i></a>
                    <a class="btn btn-sm ta-btn-attention checkAvailabilityBtn" data-id="'.$id.'" href="javascript:void(0)" title="Check Availability"><i class="fa-solid fa-calendar-check"></i></a>
                    <a class="btn btn-sm ta-btn-critical destoryApplicant '.$delete_class.'" data-location="'.$row->id.'" data-id="'.$row->id.'" href="javascript:void(0)" title="Delete"><i class="fa-solid fa-trash"></i></a>
                </div>';
            })
            ->addColumn('details-control', function ($row) {
                return '<a class="a-link collapsed" data-bs-toggle="collapse" data-bs-target="#collapseRow'.$row->id.'" aria-expanded="false" aria-controls="collapseRow'.$row->id.'">Interview Details</a>';
            })
            ->addColumn('Stage', function ($row) {

                $string ='';
                if($row->As_ApprovedBy == 0)
                {
                    $string ='<span class="badge badge-themeSkyblue">' .$row->ApplicantStatus.'</span>';
                }
                elseif($row->As_ApprovedBy == 3 &&  $row->ApplicantStatus  == 'Sortlisted')
                {
                    $string ='<span class="badge badge-themeBlue">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                elseif($row->As_ApprovedBy == 3 &&  $row->ApplicantStatus  == 'Round' || $row->ApplicantStatus  == 'Complete')
                {
                     $string ='<span class="badge badge-themeBlue">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                elseif($row->As_ApprovedBy ==2 &&  $row->ApplicantStatus  == 'Round' || $row->ApplicantStatus  == 'Complete')
                {
                    $string ='<span class="badge badge-themePurple">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                elseif($row->As_ApprovedBy == 8 &&  $row->ApplicantStatus  == 'Round' || $row->ApplicantStatus  == 'Complete')
                {
                     $string =' <span class="badge badge-themePink">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                elseif($row->As_ApprovedBy == 8 &&  $row->ApplicantStatus  == 'Selected' || $row->ApplicantStatus  == 'Complete')
                {
                         $string ='<span class="badge badge-themeSuccess">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                elseif( $row->ApplicantStatus  == 'Rejected')
                {
                    $string ='<span class="badge badge-themeDanger">'. $row->rank_name .' '. $row->ApplicantStatus.'</span>';
                }
                return $string;
            })
            ->addColumn('Availability', function ($row) {
                if ($row->availability_status === 'available') {
                    return '<span class="badge bg-success">Available to Reach</span>';
                } elseif ($row->availability_status === 'unavailable') {
                    return '<span class="badge bg-danger">Not Available</span>';
                } elseif ($row->availability_status === 'pending') {
                    return '<span class="badge bg-warning text-dark">Pending Response</span>';
                } elseif ($row->availability_status === 'consent_rejected') {
                    return '<span class="badge bg-danger">Consent Rejected</span>';
                }
                return '<span class="badge bg-secondary">Not Checked</span>';
            })
            ->rawColumns(['action', 'details-control','Stage','Availability'])
            ->make(true);
        }
        $rank = $this->resort->GetEmployee->rank ?? null;
        $employeeDeptId = $this->resort->GetEmployee->Dept_id ?? null;
        $ResortDepartment = ResortDepartment::where("resort_id", $resort_id)->get();
        $EmailTamplete = TaEmailTemplate::where('Resort_id', $resort_id)->orderByDesc("id")->get();

        return view("resorts.talentacquisition.Applicants.talentpool",compact('page_title','ResortDepartment','rank','employeeDeptId','EmailTamplete'));

    }
    public function getTalentPoolGridApplicant(Request $request)
    {
        $config = config('settings.Position_Rank');
        $resort_id =  $this->resort->resort_id;
        $searchTerm = $request->get('searchTerm');
        $ResortDepartment = $request->get('ResortDepartment');
        $Positions = $request->get('Positions');

        $id1  = base64_decode($request->id);
        $resort_Location =  Auth::guard('resort-admin')->user()->resort->resort_id;
        $searchTerm = $request->searchTerm;
        $Applicant_form_data1 = Applicant_form_data::leftjoin('applicant_wise_statuses as t1', function ($join) {
            $join->on('t1.Applicant_id', '=', 'applicant_form_data.id')
                ->whereRaw('t1.id = (
                    SELECT MAX(id)
                    FROM applicant_wise_statuses
                    WHERE Applicant_id = applicant_form_data.id
                )');
        })
         ->leftjoin('work_experience_applicant_form as t7', function ($join) {
            $join->on('t7.applicant_form_id', '=', 'applicant_form_data.id')
                ->whereRaw('t1.id = (
                    SELECT MAX(id)
                    FROM applicant_wise_statuses
                    WHERE Applicant_id = applicant_form_data.id
                )');
        })
        // TA audit M8: the applicant's own latest job (was joined on t3.id = applicant id, i.e. someone else's row).
        ->leftJoin('work_experience_applicant_form as t3', function ($join) {
            $join->on('t3.applicant_form_id', '=', 'applicant_form_data.id')
                ->whereRaw('t3.id = (SELECT MAX(id) FROM work_experience_applicant_form WHERE applicant_form_id = applicant_form_data.id)');
        })
        ->leftJoin('countries as t2', 't2.id', '=', 'applicant_form_data.country')
        ->leftJoin('vacancies as t4', 't4.id', '=', 'applicant_form_data.Parent_v_id')
        ->leftJoin('resort_positions as t5', 't5.id', '=', 't4.position')
        ->leftJoin('resort_departments as t6', 't6.id', '=', 't5.dept_id')
        ->selectRaw('
            applicant_form_data.id,
            applicant_form_data.passport_no,
            t2.name as countryName,
            applicant_form_data.first_name,
            applicant_form_data.last_name,
            t3.work_start_date,
            t3.work_end_date,
            applicant_form_data.Total_Experiance as total_work_exp,
            applicant_form_data.email,
            applicant_form_data.Application_date,
            applicant_form_data.mobile_number as contact,
            applicant_form_data.employment_status,
            t1.status,
            t1.As_ApprovedBy,
            applicant_form_data.passport_photo,
            applicant_form_data.notes,
            t1.status as ApplicantStatus,
            t5.position_title,
            t7.job_title,
            t1.id as applicant_status_id,
            t6.name as Department,
            applicant_form_data.data_retention_month,
            applicant_form_data.data_retention_year,
            applicant_form_data.AIRanking,
            applicant_form_data.Scoring,
            applicant_form_data.passport_img,
            applicant_form_data.curriculum_vitae,
            applicant_form_data.full_length_photo,
            t1.Comments,
            applicant_form_data.consent_expiry_date,
            applicant_form_data.consent_status,
            applicant_form_data.availability_status
        ')
        ->whereIn('t1.status', ['Rejected','Rejected By Wisdom AI'])
        ->where('applicant_form_data.resort_id', $resort_id)
        ->orderBy('applicant_form_data.id', 'desc');

        // Same missing server-side scoping as TalentPool() above — this is the
        // AJAX grid-refresh counterpart of that page and had the identical gap.
        $scopedDeptIds = Common::getScopedDepartmentIds();
        if (is_array($scopedDeptIds)) {
            // t5 (resort_positions) is reached via a LEFT JOIN chain from
            // applicant_form_data -> vacancies -> resort_positions, so an
            // applicant record never linked to a vacancy (Parent_v_id = 0,
            // e.g. legacy/manually-added rows) has t5.dept_id = NULL — a
            // plain whereIn() never matches NULL, so those legitimately-
            // unscoped rows silently vanished for every non-full-access
            // user, not just the cross-department ones this was meant to
            // block. (Since TA audit M9 those rows are HR/GM only.)
            // TA audit M9: applicants outside any department (no vacancy/position) are HR/GM only — this branch
            // runs only for scoped users, so they see their own departments' applicants and nothing else.
            $Applicant_form_data1->whereIn('t5.dept_id', $scopedDeptIds);
        }

        if (!empty($searchTerm)) {
            $Applicant_form_data1->where(function ($query) use ($searchTerm) {
                $query->whereRaw("CONCAT(applicant_form_data.first_name, ' ', applicant_form_data.last_name) LIKE ?", ["%$searchTerm%"])
                    ->orWhere('applicant_form_data.email', 'like', "%$searchTerm%")
                    ->orWhere('t2.name', 'like', "%$searchTerm%")
                    ->orWhere('t5.position_title', 'like', "%$searchTerm%")
                    ->orWhere('t7.job_title', 'like', "%$searchTerm%")
                    ->orWhereRaw("CONCAT(applicant_form_data.Total_Experiance, ' ', 'year') LIKE ?", ["%$searchTerm%"])
                    ->orWhere('applicant_form_data.passport_no', 'like', "%$searchTerm%")
                    ->orWhere('applicant_form_data.mobile_number', 'like', "%$searchTerm%")
                    ->orWhere('t6.name', 'like', "%$searchTerm%");

                try {
                    $date = Carbon::createFromFormat('d-m-Y', $searchTerm)->format('Y-m-d');

                    $query->orWhere('applicant_form_data.Application_date', 'like', "%$date%");
                } catch (\Exception $e) {
                }
            });
        }

        if (!empty($ResortDepartment)) {
            $Applicant_form_data1->where('t5.dept_id', $ResortDepartment);
        }

        if (!empty($Positions)) {
            $Applicant_form_data1->where('t5.id', $Positions);
        }

        $Applicant_form_data = $Applicant_form_data1->paginate(10);

        $Applicant_form_data->getCollection()->transform(function ($applicant) use ($config, $resort_Location) {
            $config = config('settings.Position_Rank');
            $applicant->rank = $applicant->As_ApprovedBy; // Approved By field
            $applicant->name = ucfirst($applicant->first_name . ' ' . $applicant->last_name);
            $applicant->Application_date = Carbon::parse($applicant->Application_date)->format('d M Y');
            $applicant->rank_name = $config[$applicant->As_ApprovedBy] ?? 'Wisdom AI'; // Map rank_name from config
                if($applicant->passport_photo)
                {
                $getFileapplicant = Common::GetApplicantAWSFile($applicant->passport_photo);

                $getFileapplicant =  $getFileapplicant['NewURLshow'];
                }
                else
                {
                    $getFileapplicant = null;
                }
                $applicant->profileImg = $getFileapplicant;          
                $applicant->Notes = base64_encode($applicant->notes);
            // $applicant->applicant_id = base64_encode($applicant->id);
            $applicant->applicant_id=  base64_encode($applicant->applicant_status_id);

            return $applicant;
        });
            $pagination = $Applicant_form_data->links()->render();

            $view = view("resorts.talentacquisition.Applicants.talentpoolgird",compact('pagination','Applicant_form_data'))->render();
            return response()->json([
                'success' => true,
                'view'=>$view,


            ]);
    }
    public function RevertBack(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        DB::beginTransaction();
        try
        {
            $applicant_status_id = $request->applicant_status_id;
            // applicant_wise_statuses has no resort_id column of its own —
            // scope via the owning applicant_form_data row so a client can't
            // revert another resort's applicant status.
            $Applicant_wise_status = ApplicantWiseStatus::where('id', $applicant_status_id)
                ->whereIn('Applicant_id', Applicant_form_data::where('resort_id', $this->resort->resort_id)->select('id'))
                ->first();
            if (!$Applicant_wise_status) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Applicant status not found.'], 404);
            }
            $Applicant_wise_status->update(['status'=>"Sortlisted By Wisdom AI"]);
            DB::commit();


            return response()->json([
                'success' => true,
                'message'=>"Revert Request Sent Successfully!",

            ]);

        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Upload  data'], 500);
        }
    }

    public function GetAwsFiles(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;


        $ApplicantID = base64_decode($request->id);
        $flag        = $request->flag;

        $wherefind = "";
        if($flag == "curriculum_vitae")
        {
            $wherefind = "curriculum_vitae";
        }
        elseif($flag == "passport_img")
        {
            $wherefind = "passport_img";
        }
        elseif($flag == "passport_photo")
        {
            $wherefind = "passport_photo";
        }
        elseif($flag == "other_document")
        {
            $wherefind = "other_document";
        }
        else
        {
            $wherefind = "full_length_photo";
        }

        $applicant = Applicant_form_data::where('id', $ApplicantID)
            ->where('resort_id', $this->resort->resort_id)
            ->select($wherefind)->first();

        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant Not Found!']);
        }

        // Handle other_document (JSON array of paths)
        if ($flag == "other_document") {
            $index = (int) ($request->index ?? 0);
            $docs = json_decode($applicant->other_document, true);
            if (is_array($docs) && isset($docs[$index])) {
                $filePath = $docs[$index];
            } elseif (!is_array($docs) && !empty($applicant->other_document)) {
                $filePath = $applicant->other_document;
            } else {
                return response()->json(['success' => false, 'message' => 'File Not Found!']);
            }
            $getFileapplicant = Common::GetApplicantAWSFile($filePath);
        } else {
            $getFileapplicant = Common::GetApplicantAWSFile($applicant->$wherefind);
        }
        if($getFileapplicant['success'] == true)
        {
            return response()->json([
                'success' => true,
                'message' => 'File Retrieved Successfully!',
                'NewURLshow' => $getFileapplicant['NewURLshow'],
                'mimeType' => $getFileapplicant['mimeType'],
            ]);
        }
        else
        {
            return response()->json([
                'success' => false,
                'message' => 'File Not Found!',
            ]);
        }

    }

    public function GetAllAwsFiles(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $ApplicantID = base64_decode($request->id);
        $fields = ['curriculum_vitae', 'passport_img', 'passport_photo', 'full_length_photo', 'other_document'];
        $applicant = Applicant_form_data::where('id', $ApplicantID)
            ->where('resort_id', $this->resort->resort_id)
            ->select($fields)->first();

        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant Not Found!']);
        }

        $files = [];
        foreach ($fields as $field) {
            if ($field === 'other_document' && !empty($applicant->other_document)) {
                $docs = json_decode($applicant->other_document, true);
                if (is_array($docs)) {
                    foreach ($docs as $idx => $docPath) {
                        $result = Common::GetApplicantAWSFile($docPath);
                        if ($result['success']) {
                            $files[] = [
                                'name' => 'other_document_' . ($idx + 1),
                                'url' => $result['NewURLshow'],
                            ];
                        }
                    }
                } else {
                    $result = Common::GetApplicantAWSFile($applicant->other_document);
                    if ($result['success']) {
                        $files[] = ['name' => 'other_document', 'url' => $result['NewURLshow']];
                    }
                }
                continue;
            }

            if (!empty($applicant->$field)) {
                $result = Common::GetApplicantAWSFile($applicant->$field);
                if ($result['success']) {
                    $files[] = [
                        'name' => $field,
                        'url' => $result['NewURLshow'],
                    ];
                }
            }
        }

        if (empty($files)) {
            return response()->json(['success' => false, 'message' => 'No files found!']);
        }

        return response()->json(['success' => true, 'files' => $files]);
    }

    /**
     * "Download All" as a single .zip named after the candidate + position,
     * instead of the old per-file loop that just opened every document in
     * its own browser tab (a plain <a download> is ignored by the browser
     * for a cross-origin signed URL like the Wasabi ones GetApplicantAWSFile
     * returns, so it navigated instead of downloading).
     */
    public function DownloadAllFilesZip(Request $request, $id)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $ApplicantID = base64_decode($id);

        $applicant = Applicant_form_data::leftJoin('vacancies as v', 'v.id', '=', 'applicant_form_data.Parent_v_id')
            ->leftJoin('resort_positions as rp', 'rp.id', '=', 'v.position')
            ->where('applicant_form_data.id', $ApplicantID)
            ->where('applicant_form_data.resort_id', $this->resort->resort_id)
            ->select(
                'applicant_form_data.first_name',
                'applicant_form_data.last_name',
                'applicant_form_data.curriculum_vitae',
                'applicant_form_data.passport_img',
                'applicant_form_data.passport_photo',
                'applicant_form_data.full_length_photo',
                'applicant_form_data.other_document',
                'rp.position_title'
            )->first();

        if (!$applicant) {
            abort(404, 'Applicant Not Found!');
        }

        $labelled = [
            'curriculum_vitae'  => 'Curriculum Vitae',
            'passport_img'      => 'Passport Image',
            'passport_photo'    => 'Passport Photos',
            'full_length_photo' => 'Full Length Photo',
        ];

        $entries = [];
        foreach ($labelled as $field => $label) {
            if (!empty($applicant->$field)) {
                $entries[] = ['path' => $applicant->$field, 'label' => $label];
            }
        }
        if (!empty($applicant->other_document)) {
            $docs = json_decode($applicant->other_document, true);
            $docs = is_array($docs) ? $docs : [$applicant->other_document];
            foreach ($docs as $idx => $docPath) {
                $entries[] = ['path' => $docPath, 'label' => 'Other Document ' . ($idx + 1)];
            }
        }

        if (empty($entries)) {
            abort(404, 'No files found!');
        }

        $storageDriver = config('settings.storage_driver');
        $diskName = $storageDriver === 'local' ? 'local' : ($storageDriver === 'wasabi' ? 'wasabi' : 's3');
        $disk = \Illuminate\Support\Facades\Storage::disk($diskName);

        $candidateName = trim($applicant->first_name . ' ' . $applicant->last_name) ?: 'Candidate';
        $position = $applicant->position_title ?: 'Application';
        $zipName = Str::slug($candidateName . ' ' . $position) . '.zip';

        $tmpZipPath = storage_path('app/tmp/' . uniqid('applicant_docs_') . '.zip');
        if (!file_exists(dirname($tmpZipPath))) {
            mkdir(dirname($tmpZipPath), 0755, true);
        }

        $zip = new \ZipArchive();
        if ($zip->open($tmpZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Could not create zip file.');
        }

        $usedNames = [];
        $addedCount = 0;
        foreach ($entries as $entry) {
            if (!$disk->exists($entry['path'])) {
                continue;
            }
            $extension = pathinfo($entry['path'], PATHINFO_EXTENSION) ?: 'pdf';
            $name = $entry['label'] . '.' . $extension;
            // Avoid collisions (e.g. two "Other Document" entries sharing a
            // label after slugging isn't an issue here since labels are
            // already unique, but the fixed fields could theoretically
            // collide with a same-named other_document — guard anyway).
            if (isset($usedNames[$name])) {
                $name = $entry['label'] . ' (' . (++$usedNames[$name]) . ').' . $extension;
            } else {
                $usedNames[$name] = 1;
            }
            $zip->addFromString($name, $disk->get($entry['path']));
            $addedCount++;
        }
        $zip->close();

        if ($addedCount === 0) {
            @unlink($tmpZipPath);
            abort(404, 'None of this applicant\'s files could be found in storage.');
        }

        return response()->download($tmpZipPath, $zipName)->deleteFileAfterSend(true);
    }

    public function RejectedApplicants(Request $request)
    {
        $page_title = "Rejected Applications";
        $EmailTamplete = TaEmailTemplate::where('Resort_id', $this->resort->resort_id)
            ->orderByDesc("id")
            ->get();
        return view("resorts.talentacquisition.Applicants.rejected", compact('EmailTamplete', 'page_title'));
    }

    public function GetRejectedApplicants(Request $request)
    {
        if ($request->ajax()) {
            $searchTerm = $request->get('searchTerm');
            $config = config('settings.Position_Rank');
            $resort_id = $this->resort->resort_id;

            $query = Applicant_form_data::join('applicant_wise_statuses as t1', function ($join) {
                    $join->on('t1.Applicant_id', '=', 'applicant_form_data.id')
                        ->whereRaw('t1.id = (SELECT MAX(id) FROM applicant_wise_statuses WHERE Applicant_id = applicant_form_data.id)');
                })
                ->leftJoin('countries as t2', 't2.id', '=', 'applicant_form_data.country')
                ->leftJoin('vacancies as t4', 't4.id', '=', 'applicant_form_data.Parent_v_id')
                ->leftJoin('resort_positions as t5', 't5.id', '=', 't4.position')
                ->leftJoin('resort_departments as t6', 't6.id', '=', 't5.dept_id')
                ->selectRaw('
                    applicant_form_data.id,
                    applicant_form_data.first_name,
                    applicant_form_data.last_name,
                    applicant_form_data.email,
                    applicant_form_data.passport_photo,
                    t2.name as countryName,
                    t5.position_title,
                    t6.name as department,
                    t1.status as ApplicantStatus,
                    t1.Comments as rejection_reason,
                    t1.updated_at as rejection_date,
                    t1.id as applicant_status_id
                ')
                ->whereIn('t1.status', ['Rejected', 'Rejected By Wisdom AI'])
                ->where('applicant_form_data.resort_id', $resort_id)
                ->orderBy('t1.updated_at', 'desc');

            if (!empty($searchTerm)) {
                $query->where(function ($q) use ($searchTerm) {
                    $q->whereRaw("CONCAT(applicant_form_data.first_name, ' ', applicant_form_data.last_name) LIKE ?", ["%$searchTerm%"])
                        ->orWhere('applicant_form_data.email', 'like', "%$searchTerm%")
                        ->orWhere('t2.name', 'like', "%$searchTerm%")
                        ->orWhere('t5.position_title', 'like', "%$searchTerm%")
                        ->orWhere('t6.name', 'like', "%$searchTerm%");
                });
            }

            $data = $query->get()->map(function ($item) {
                $item->name = ucfirst($item->first_name . ' ' . $item->last_name);
                $item->rejection_date_raw = $item->rejection_date; // sortable; the formatted one sorts as text
                $item->rejection_date = $item->rejection_date ? Carbon::parse($item->rejection_date)->format('d M Y') : '-';
                $item->applicant_id = base64_encode($item->applicant_status_id);
                if ($item->passport_photo) {
                    $getFile = Common::GetApplicantAWSFile($item->passport_photo);
                    $item->profileImg = $getFile['NewURLshow'];
                } else {
                    $item->profileImg = null;
                }
                return $item;
            });

            return datatables()->of($data)
                ->addColumn('action', function ($row) {
                    return '<a href="javascript:void(0)" class="btn btn-sm btn-themeBlue me-1 userApplicants-btn" data-id="' . $row->applicant_id . '" data-bs-toggle="tooltip" title="View"><i class="fa-solid fa-eye"></i></a>';
                })
                ->rawColumns(['action'])
                ->make(true);
        }
    }

    public function ReviewReminders(Request $request)
    {
        $page_title = "Review Reminders";
        return view("resorts.talentacquisition.Applicants.reviewreminders", compact('page_title'));
    }

    public function GetReviewReminders(Request $request)
    {
        if ($request->ajax()) {
            $resort_id = $this->resort->resort_id;

            $query = ApplicantInterViewDetails::join('applicant_form_data as t1', 't1.id', '=', 'applicant_inter_view_details.Applicant_id')
                ->leftJoin('vacancies as t4', 't4.id', '=', 't1.Parent_v_id')
                ->leftJoin('resort_positions as t5', 't5.id', '=', 't4.position')
                ->leftJoin('resort_departments as t6', 't6.id', '=', 't5.dept_id')
                ->leftJoin('countries as t2', 't2.id', '=', 't1.country')
                ->where('applicant_inter_view_details.Status', 'Slot Booked')
                ->where('applicant_inter_view_details.InterViewDate', '>=', Carbon::today())
                ->where('applicant_inter_view_details.InterViewDate', '<=', Carbon::today()->addDays(7))
                ->where('applicant_inter_view_details.resort_id', $resort_id)
                ->selectRaw('
                    t1.id as applicant_id,
                    t1.first_name,
                    t1.last_name,
                    t1.passport_photo,
                    t2.name as Nationality,
                    t2.flag_url,
                    t5.position_title,
                    t6.name as department,
                    applicant_inter_view_details.InterViewDate,
                    applicant_inter_view_details.ResortInterviewtime,
                    applicant_inter_view_details.ApplicantInterviewtime,
                    applicant_inter_view_details.MeetingLink,
                    applicant_inter_view_details.id as interview_id
                ')
                ->orderBy('applicant_inter_view_details.InterViewDate', 'asc')
                ->get()
                ->map(function ($item) {
                    $item->name = ucfirst($item->first_name . ' ' . $item->last_name);
                    $item->interview_date = Carbon::parse($item->InterViewDate)->format('d M Y');
                    $item->days_until = (int) Carbon::today()->diffInDays(Carbon::parse($item->InterViewDate), true);
                    if ($item->passport_photo) {
                        $getFile = Common::GetApplicantAWSFile($item->passport_photo);
                        $item->profileImg = $getFile['NewURLshow'];
                    } else {
                        $item->profileImg = null;
                    }
                    return $item;
                });

            return datatables()->of($query)
                ->addColumn('meeting', function ($row) {
                    if ($row->MeetingLink && $row->MeetingLink != '0') {
                        return '<a href="' . $row->MeetingLink . '" target="_blank" class="btn btn-sm btn-themeBlue"><i class="fa-solid fa-video me-1"></i>Join</a>';
                    }
                    return '<span class="badge bg-secondary">No Link</span>';
                })
                ->addColumn('days', function ($row) {
                    if ($row->days_until == 0) return '<span class="badge bg-danger">Today</span>';
                    if ($row->days_until == 1) return '<span class="badge bg-warning text-dark">Tomorrow</span>';
                    return '<span class="badge bg-info text-white">' . $row->days_until . ' days</span>';
                })
                ->rawColumns(['meeting', 'days'])
                ->make(true);
        }
    }

    /**
     * Generate a filled PDF from a DOCX template by replacing placeholders.
     * Uses PhpWord TemplateProcessor → HTML Writer → DomPDF.
     */
    /**
     * Fill DOCX template placeholders and return path to the filled DOCX file.
     * We send the DOCX directly instead of converting to PDF, because PhpWord's
     * HTML writer produces fragmented output that breaks formatting.
     */
    private function generateFilledDocxFromTemplate($docxPath, $placeholders)
    {
        $templateProcessor = new \PhpOffice\PhpWord\TemplateProcessor($docxPath);

        $templateProcessor->setMacroOpeningChars('{{');
        $templateProcessor->setMacroClosingChars('}}');

        foreach ($placeholders as $key => $value) {
            $cleanKey = str_replace(['{{', '}}'], '', $key);
            $safeValue = htmlspecialchars($value ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $templateProcessor->setValue($cleanKey, $safeValue);
        }

        $tempDocx = tempnam(sys_get_temp_dir(), 'docx_') . '.docx';
        $templateProcessor->saveAs($tempDocx);

        return $tempDocx;
    }

    /**
     * TA audit H5 (rule 3): null when the posted status row is the applicant's current (latest) one and in one of
     * $allowed; otherwise the reason to refuse. A Rejected applicant gets nothing further.
     */
    private function stageRefusal(int $applicantId, $statusId, array $allowed): ?string
    {
        $latest = ApplicantWiseStatus::where('Applicant_id', $applicantId)->orderByDesc('id')->first();
        if (!$latest || (int) $latest->id !== (int) $statusId) {
            return 'This applicant has moved on since this screen was loaded. Refresh and try again.';
        }
        return in_array($latest->status, $allowed, true)
            ? null
            : 'This step is not allowed from the applicant\'s current stage (' . ($latest->status ?: 'none') . ').';
    }

    public function sendOfferLetter(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $validator = Validator::make($request->all(), [
            'applicant_id' => 'required',
            // N17 (run-4): the manual upload is
            // linked to the candidate — PDF only (content-sniffed; store()
            // then names it by that type, not the client extension).
            'offer_letter' => 'nullable|file|mimes:pdf|max:10240',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $resort_id = $this->resort->resort_id;
        $applicant_id = base64_decode($request->applicant_id);
        $applicant_status_id = base64_decode($request->applicant_status_id);

        $applicant = Applicant_form_data::where('resort_id', $resort_id)->find($applicant_id);
        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }
        // The status row written below must be this applicant's (it was any id, any resort).
        if (!ApplicantWiseStatus::where('id', $applicant_status_id)->where('Applicant_id', $applicant->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Applicant status not found.'], 404);
        }
        // TA audit H5 (rule 3): an offer only follows Selected (or replaces an offer still waiting), on the current row.
        if ($why = $this->stageRefusal($applicant->id, $applicant_status_id, ['Selected', 'Offer Letter Sent'])) {
            return response()->json(['success' => false, 'message' => $why], 422);
        }

        DB::beginTransaction();
        try {
            $filePath = null;
            $fileBytes = null;
            $fileExt = null;
            $templateId = null;

            // Get template: use selected template_id if provided, otherwise fall back to default
            if ($request->template_id) {
                $template = \App\Models\TaDocumentTemplate::where('id', $request->template_id)
                    ->where('resort_id', $resort_id)->where('type', 'offer_letter')->first();
            } else {
                $template = \App\Models\TaDocumentTemplate::where('resort_id', $resort_id)
                    ->where('type', 'offer_letter')->where('is_default', true)->first();
            }

            if ($template && $template->file_path && !$request->hasFile('offer_letter')) {
                // DOCX template mode: replace placeholders and send filled DOCX directly
                // Template is private/encrypted (legacy rows: public disk) — decrypt to a temp file.
                $docxFullPath = $template->toTempFile();
                if ($docxFullPath === null) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Template file not found. Please re-upload in Configuration.'], 404);
                }

                $placeholders = Common::resolveTemplatePlaceholders($applicant_id, $resort_id);
                try {
                    $tempDocxPath = $this->generateFilledDocxFromTemplate($docxFullPath, $placeholders);
                } finally {
                    @unlink($docxFullPath);
                }

                // N18: private, encrypted, via StorageHelper (was the public disk).
                $fileExt = 'docx';
                $fileBytes = file_get_contents($tempDocxPath);
                @unlink($tempDocxPath);
                $filePath = ApplicantOfferContract::storeFile($resort_id, 'offer_letter', (int) $applicant_id, $fileBytes, $fileExt);
                $templateId = $template->id;

                // Also resolve email subject placeholders
                if ($template->subject) {
                    $emailSubject = strtr($template->subject, $placeholders);
                }
            } elseif ($request->hasFile('offer_letter')) {
                // Manual PDF upload fallback
                $file = $request->file('offer_letter');
                $fileExt = 'pdf';
                $fileBytes = $file->get();
                $filePath = ApplicantOfferContract::storeFile($resort_id, 'offer_letter', (int) $applicant_id, $fileBytes, $fileExt);
            } else {
                DB::rollBack();   // TA audit L3
                return response()->json(['success' => false, 'message' => 'No template configured and no file uploaded. Please configure a template in TA Configuration or upload a PDF.'], 422);
            }

            // Create offer contract record
            $token = Str::uuid()->toString();
            ApplicantOfferContract::create([
                'applicant_id' => $applicant_id,
                'applicant_status_id' => $applicant_status_id,
                'resort_id' => $resort_id,
                'type' => 'offer_letter',
                'file_path' => $filePath,
                'status' => 'Sent',
                'token' => $token,
                'token_expires_at' => ApplicantOfferContract::tokenExpiry(),
                'sent_by' => $this->resort->id,
                'ta_document_template_id' => $templateId,
            ]);

            // Update applicant status
            ApplicantWiseStatus::updateOrCreate(
                ['id' => $applicant_status_id],
                ['status' => 'Offer Letter Sent']
            );

            // Send email
            $resort = \App\Models\Resort::find($resort_id);
            $vacancy = Vacancies::join('resort_positions as t5', 't5.id', '=', 'vacancies.position')
                ->leftJoin('resort_departments as t6', 't6.id', '=', 't5.dept_id')
                ->where('vacancies.id', $applicant->Parent_v_id)
                ->selectRaw('t5.position_title, t6.name as department')
                ->first();

            $offerLetterLink = route('resort.offer.letter.show', $token);
            $candidateName = $applicant->first_name . ' ' . $applicant->last_name;
            $resortName = $resort->resort_name ?? '';
            $positionTitle = $vacancy->position_title ?? '';
            $department = $vacancy->department ?? '';

            $subject = $emailSubject ?? $request->email_subject ?? "Offer Letter – {$positionTitle} at {$resortName}";

            \Illuminate\Support\Facades\Mail::send('emails.offerLetter', compact('candidateName', 'positionTitle', 'department', 'resortName', 'offerLetterLink'), function ($message) use ($applicant, $subject, $fileBytes, $fileExt) {
                $message->to($applicant->email)
                    ->subject($subject);
                if ($fileBytes !== null) {
                    $message->attachData($fileBytes, 'Offer_Letter.' . $fileExt, ['mime' => ApplicantOfferContract::mimeFor($fileExt)]);
                }
            });

            DB::commit();

            try {
                Common::notifyEmployees(
                    $resort_id,
                    Common::getResortHrEmployeeIds($resort_id),
                    'Offer Letter Sent',
                    "Offer letter sent to {$candidateName} for {$positionTitle}.",
                    'Talent Acquisition',
                    $applicant_id
                );
            } catch (\Exception $ne) {
                \Log::warning('Offer letter sent notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Offer letter sent successfully!']);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("sendOfferLetter error: " . $e->getMessage());
            // TA audit L3: no orphan encrypted file when the mail or the save failed, and no raw error to the browser.
            if (!empty($filePath)) {
                try { \App\Helpers\StorageHelper::delete($filePath); } catch (\Throwable $ignored) {}
            }
            return response()->json(['success' => false, 'message' => 'Failed to send the offer letter. Please try again or contact support.'], 500);
        }
    }

    public function sendContract(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $validator = Validator::make($request->all(), [
            'applicant_id' => 'required',
            // N17 (run-4): the manual upload is
            // linked to the candidate — PDF only (content-sniffed; store()
            // then names it by that type, not the client extension).
            'contract_file' => 'nullable|file|mimes:pdf|max:10240',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $resort_id = $this->resort->resort_id;
        $applicant_id = base64_decode($request->applicant_id);
        $applicant_status_id = base64_decode($request->applicant_status_id);

        $applicant = Applicant_form_data::where('resort_id', $resort_id)->find($applicant_id);
        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }
        // The status row written below must be this applicant's (it was any id, any resort).
        if (!ApplicantWiseStatus::where('id', $applicant_status_id)->where('Applicant_id', $applicant->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Applicant status not found.'], 404);
        }
        // Verify-3 M3: the candidate's public accept creates the employee in the vacancy's position with no portal
        // user to check, so the HR-rights check happens here: an HR position only by the HR head / master admin.
        $vacancyPosition = Vacancies::where('id', $applicant->Parent_v_id)->where('Resort_id', $resort_id)->value('position');
        if (!Common::canAssignToPosition($vacancyPosition)) {
            return response()->json(['success' => false, 'message' => 'Only the HR head or the master admin can send a contract for an HR position.'], 403);
        }
        // TA audit H5 (rule 3): a contract only follows an accepted offer (or replaces a contract still waiting).
        if ($why = $this->stageRefusal($applicant->id, $applicant_status_id, ['Offer Letter Accepted', 'Contract Sent'])) {
            return response()->json(['success' => false, 'message' => $why], 422);
        }
        // TA audit C2 (rule 4): the contract salary is the saved Salary Allocation; none = no contract.
        if (!ApplicantSalaryAllocation::where('applicant_id', $applicant->id)->where('resort_id', $resort_id)->where('basic_salary', '>', 0)->exists()) {
            return response()->json(['success' => false, 'message' => 'Save the Salary Allocation for this applicant before sending the contract.'], 422);
        }

        DB::beginTransaction();
        try {
            $filePath = null;
            $fileBytes = null;
            $fileExt = null;
            $templateId = null;

            // Get template: use selected template_id if provided, otherwise fall back to default
            if ($request->template_id) {
                $template = \App\Models\TaDocumentTemplate::where('id', $request->template_id)
                    ->where('resort_id', $resort_id)->where('type', 'contract')->first();
            } else {
                $template = \App\Models\TaDocumentTemplate::where('resort_id', $resort_id)
                    ->where('type', 'contract')->where('is_default', true)->first();
            }

            if ($template && $template->file_path && !$request->hasFile('contract_file')) {
                // DOCX template mode: replace placeholders and send filled DOCX directly
                // Template is private/encrypted (legacy rows: public disk) — decrypt to a temp file.
                $docxFullPath = $template->toTempFile();
                if ($docxFullPath === null) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Template file not found. Please re-upload in Configuration.'], 404);
                }

                $placeholders = Common::resolveTemplatePlaceholders($applicant_id, $resort_id);
                try {
                    $tempDocxPath = $this->generateFilledDocxFromTemplate($docxFullPath, $placeholders);
                } finally {
                    @unlink($docxFullPath);
                }

                // N18: private, encrypted, via StorageHelper (was the public disk).
                $fileExt = 'docx';
                $fileBytes = file_get_contents($tempDocxPath);
                @unlink($tempDocxPath);
                $filePath = ApplicantOfferContract::storeFile($resort_id, 'contract', (int) $applicant_id, $fileBytes, $fileExt);
                $templateId = $template->id;

                if ($template->subject) {
                    $emailSubject = strtr($template->subject, $placeholders);
                }
            } elseif ($request->hasFile('contract_file')) {
                // Manual PDF upload fallback
                $file = $request->file('contract_file');
                $fileExt = 'pdf';
                $fileBytes = $file->get();
                $filePath = ApplicantOfferContract::storeFile($resort_id, 'contract', (int) $applicant_id, $fileBytes, $fileExt);
            } else {
                DB::rollBack();   // TA audit L3
                return response()->json(['success' => false, 'message' => 'No template configured and no file uploaded. Please configure a template in TA Configuration or upload a PDF.'], 422);
            }

            $token = Str::uuid()->toString();
            ApplicantOfferContract::create([
                'applicant_id' => $applicant_id,
                'applicant_status_id' => $applicant_status_id,
                'resort_id' => $resort_id,
                'type' => 'contract',
                'file_path' => $filePath,
                'status' => 'Sent',
                'token' => $token,
                'token_expires_at' => ApplicantOfferContract::tokenExpiry(),
                'sent_by' => $this->resort->id,
                'ta_document_template_id' => $templateId,
            ]);

            ApplicantWiseStatus::updateOrCreate(
                ['id' => $applicant_status_id],
                ['status' => 'Contract Sent']
            );

            // Send email
            $resort = \App\Models\Resort::find($resort_id);
            $vacancy = Vacancies::join('resort_positions as t5', 't5.id', '=', 'vacancies.position')
                ->leftJoin('resort_departments as t6', 't6.id', '=', 't5.dept_id')
                ->where('vacancies.id', $applicant->Parent_v_id)
                ->selectRaw('t5.position_title, t6.name as department')
                ->first();

            $contractLink = route('resort.contract.show', $token);
            $candidateName = $applicant->first_name . ' ' . $applicant->last_name;
            $resortName = $resort->resort_name ?? '';
            $positionTitle = $vacancy->position_title ?? '';
            $department = $vacancy->department ?? '';

            $subject = $emailSubject ?? $request->email_subject ?? "Employment Contract – {$positionTitle} at {$resortName}";

            \Illuminate\Support\Facades\Mail::send('emails.contract', compact('candidateName', 'positionTitle', 'department', 'resortName', 'contractLink'), function ($message) use ($applicant, $subject, $fileBytes, $fileExt) {
                $message->to($applicant->email)
                    ->subject($subject);
                if ($fileBytes !== null) {
                    $message->attachData($fileBytes, 'Employment_Contract.' . $fileExt, ['mime' => ApplicantOfferContract::mimeFor($fileExt)]);
                }
            });

            DB::commit();

            try {
                Common::notifyEmployees(
                    $resort_id,
                    Common::getResortHrEmployeeIds($resort_id),
                    'Contract Sent',
                    "Employment contract sent to {$candidateName} for {$positionTitle}.",
                    'Talent Acquisition',
                    $applicant_id
                );
            } catch (\Exception $ne) {
                \Log::warning('Contract sent notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Contract sent successfully!']);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("sendContract error: " . $e->getMessage());
            // TA audit L3: no orphan encrypted file when the mail or the save failed, and no raw error to the browser.
            if (!empty($filePath)) {
                try { \App\Helpers\StorageHelper::delete($filePath); } catch (\Throwable $ignored) {}
            }
            return response()->json(['success' => false, 'message' => 'Failed to send the contract. Please try again or contact support.'], 500);
        }
    }

    /** N18: HR's copy of a sent offer letter / contract — this resort's rows only, HR/GM only. */
    public function downloadOfferContract($id)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $record = ApplicantOfferContract::where('resort_id', $this->resort->resort_id)->findOrFail((int) $id);
        return $record->downloadResponse();
    }

    public function sendConsentRequest(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $validator = Validator::make($request->all(), [
            'applicant_id' => 'required',
            'consent_expiry_date' => 'required|date|after:today',   // TA audit L4
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $applicant_id = base64_decode($request->applicant_id);
        $applicant = Applicant_form_data::where('resort_id', $this->resort->resort_id)->find($applicant_id);
        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }
        // TA audit C1 (rule 5): a refusal is final — a new request must not reset it to pending.
        if ($applicant->consent_status === 'rejected' || $applicant->data_purged_at) {
            return response()->json(['success' => false, 'message' => 'This applicant refused consent; their data is being removed and cannot be kept.'], 422);
        }

        $token = Str::uuid()->toString();
        $applicant->update([
            'consent_status' => 'pending',
            'consent_expiry_date' => $request->consent_expiry_date,
            'consent_token' => $token,
            'consent_token_expires_at' => ApplicantOfferContract::tokenExpiry(),
        ]);

        // Send consent email
        $resort = \App\Models\Resort::find($this->resort->resort_id);
        $consentUrl = route('resort.consent.show', $token);

        $subject = "Data Retention Consent Request - " . ($resort->resort_name ?? '');
        $body = "
            <p>Dear " . ucfirst($applicant->first_name) . " " . ucfirst($applicant->last_name) . ",</p>
            <p>We would like to retain your profile data in our talent pool until <strong>" . Carbon::parse($request->consent_expiry_date)->format('d M Y') . "</strong>.</p>
            <p>Please review and submit your consent by clicking the link below:</p>
            <p><a href='{$consentUrl}' style='display:inline-block;padding:12px 32px;background:#004552;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;'>Review Consent Request</a></p>
            <p>Regards,<br>HR Team<br>" . ($resort->resort_name ?? '') . "</p>
        ";

        try {
            \App\Jobs\TaEmailSent::dispatch($applicant->email, $subject, ['mainbody' => $body], $this->resort->resort_id);
        } catch (\Exception $e) {
            \Log::warning("Consent email failed: " . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Consent request sent successfully!']);
    }

    public function checkAvailability(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $validator = Validator::make($request->all(), [
            'applicant_id' => 'required',
            'email_template_id' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $applicant_id = base64_decode($request->applicant_id);
        $applicant = Applicant_form_data::where('resort_id', $this->resort->resort_id)->find($applicant_id);
        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }

        // Generate availability token and update status
        $token = Str::uuid()->toString();
        $applicant->update([
            'availability_status' => 'pending',
            'availability_token' => $token,
            'availability_token_expires_at' => ApplicantOfferContract::tokenExpiry(),
            'availability_responded_at' => null,
        ]);

        $resort = \App\Models\Resort::find($this->resort->resort_id);
        $availabilityUrl = route('resort.availability.show', $token);

        // Fetch position and department for template placeholders
        $vacancy = $applicant->Parent_v_id ? \App\Models\Vacancies::find($applicant->Parent_v_id) : null;
        $positionTitle = '';
        $department = '';
        if ($vacancy) {
            $position = \App\Models\ResortPosition::find($vacancy->position);
            $positionTitle = $position->position_title ?? '';
            $dept = \App\Models\ResortDepartment::find($position->dept_id ?? 0);
            $department = $dept->name ?? '';
        }

        $dynamic_data = [
            'candidate_name' => $applicant->first_name . ' ' . $applicant->last_name,
            'resort_name' => $resort->resort_name ?? '',
            'position_title' => $positionTitle,
            'department' => $department,
            'interview_round' => 'Availability Check',
            'interview_type' => 'Availability Check',
            'interview_date' => Carbon::now()->format('d M Y'),
            'interview_time' => '',
            'interview_link' => $request->meeting_link ?? '',
            'meeting_link' => $request->meeting_link ?? '',
            'job_link' => $request->job_link ?? '',
            'availability_link' => $availabilityUrl,
        ];

        try {
            $result = Common::sendTemplateEmail("TalentAcquisition", $request->email_template_id, $applicant->email, $dynamic_data);
            if ($result !== true) {
                \Log::warning("Check availability email failed: " . $result);
            }
        } catch (\Exception $e) {
            \Log::warning("Check availability email exception: " . $e->getMessage());
        }

        // Also send a direct email with the availability link
        $subject = "Availability Check - " . ($resort->resort_name ?? '');
        $body = "
            <p>Dear " . ucfirst($applicant->first_name) . " " . ucfirst($applicant->last_name) . ",</p>
            <p>We have an opportunity that may match your profile. Please let us know if you are currently available and interested in exploring new positions with us.</p>
            <p>Please respond by clicking the link below:</p>
            <p><a href='{$availabilityUrl}' style='display:inline-block;padding:12px 32px;background:#004552;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;'>Check My Availability</a></p>
            <p>Regards,<br>HR Team<br>" . ($resort->resort_name ?? '') . "</p>
        ";

        try {
            \App\Jobs\TaEmailSent::dispatch($applicant->email, $subject, ['mainbody' => $body], $this->resort->resort_id);
        } catch (\Exception $e) {
            \Log::warning("Availability email exception: " . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Availability check email sent!']);
    }

    public function deleteTalentPoolApplicant(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $applicant_id = base64_decode($request->applicant_id);
        $applicant = Applicant_form_data::find($applicant_id);
        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }

        if ($applicant->resort_id != $this->resort->resort_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        // Rule 6 (TA audit H7): a hired applicant cannot be deleted; anyone else goes with their stored files.
        if (\App\Services\TalentAcquisition\ApplicantData::isHired($applicant->id)) {
            return response()->json(['success' => false, 'message' => 'This applicant was hired, so their record cannot be deleted.'], 422);
        }
        try {
            \App\Services\TalentAcquisition\ApplicantData::deleteApplicant($applicant);
            return response()->json(['success' => true, 'message' => 'Applicant deleted successfully!']);
        } catch (\Exception $e) {
            \Log::emergency("Delete talent pool applicant error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to delete applicant.'], 500);
        }
    }

    public function saveSalaryAllocation(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard;
        $applicantId = base64_decode($request->applicant_id);
        $resortId = $this->resort->resort_id;

        $applicant = Applicant_form_data::leftJoin('vacancies as v', 'v.id', '=', 'applicant_form_data.Parent_v_id')
            ->leftJoin('resort_positions as p', 'p.id', '=', 'v.position')
            ->where('applicant_form_data.id', $applicantId)
            ->where('applicant_form_data.resort_id', $resortId)
            ->first(['applicant_form_data.id', 'p.id as position_id', 'p.dept_id', 'v.budgeted_salary', 'v.allowance as vacancy_allowance', 'v.amount_unit as vacancy_currency']);

        if (!$applicant) {
            return response()->json(['success' => false, 'message' => 'Applicant not found.'], 404);
        }

        // Validate salary does not exceed budgeted salary. The entered
        // currency (request->currency) is independent of the vacancy's own
        // budgeted-salary currency (vacancy_currency) — comparing the raw
        // numbers without converting let e.g. a USD 8000 entry pass against
        // a MVR 6,500 cap. Same derive-don't-invert FX rule as the rest of
        // this app: only DollertoMVR is stored.
        $basicSalary = (float)($request->basic_salary ?? 0);
        if ($basicSalary < 0) {
            return response()->json(['success' => false, 'message' => 'Salary cannot be negative.'], 422);
        }
        $enteredCurrency = $request->currency ?? 'USD';
        $vacancyCurrency = $applicant->vacancy_currency ?? 'USD';
        $basicSalaryInVacancyCurrency = $basicSalary;
        if ($basicSalary > 0 && $enteredCurrency !== $vacancyCurrency) {
            $dollerToMvrRate = ResortSiteSettings::where('resort_id', $resortId)->value('DollertoMVR') ?: 15.42;
            if ($enteredCurrency === 'USD' && $vacancyCurrency === 'MVR') {
                $basicSalaryInVacancyCurrency = $basicSalary * $dollerToMvrRate;
            } elseif ($enteredCurrency === 'MVR' && $vacancyCurrency === 'USD') {
                $basicSalaryInVacancyCurrency = $basicSalary / $dollerToMvrRate;
            }
        }
        if ($applicant->budgeted_salary > 0 && $basicSalaryInVacancyCurrency > (float)$applicant->budgeted_salary) {
            return response()->json(['success' => false, 'message' => 'Basic salary cannot exceed budgeted salary of ' . $vacancyCurrency . ' ' . number_format($applicant->budgeted_salary, 2) . '.'], 422);
        }

        $allowances = [];
        if ($request->has('allowances') && is_array($request->allowances)) {
            // Get budget cost amounts for validation
            $budgetCostAmounts = ResortBudgetCost::where('resort_id', $resortId)
                ->where('status', 'active')
                ->pluck('amount', 'id');

            foreach ($request->allowances as $costId => $value) {
                if ($value !== null && $value !== '') {
                    $val = (float)$value;
                    if ($val < 0) {
                        return response()->json(['success' => false, 'message' => 'Allowance values cannot be negative.'], 422);
                    }
                    $maxAmount = (float)($budgetCostAmounts[$costId] ?? 0);
                    if ($maxAmount > 0 && $val > $maxAmount) {
                        return response()->json(['success' => false, 'message' => 'Allowance value cannot exceed budget amount of ' . number_format($maxAmount, 2) . '.'], 422);
                    }
                    $allowances[] = [
                        'resort_budget_cost_id' => (int)$costId,
                        'value' => $val,
                    ];
                }
            }
        }

        $salaryAllocation = ApplicantSalaryAllocation::updateOrCreate(
            [
                'applicant_id' => $applicantId,
                'resort_id' => $resortId,
            ],
            [
                'position_id' => $applicant->position_id,
                'department_id' => $applicant->dept_id,
                'basic_salary' => $request->basic_salary ?? 0,
                'currency' => $request->currency ?? 'USD',
                'allowances' => $allowances,
                'remarks' => $request->remarks,
            ]
        );

        return response()->json(['success' => true, 'message' => 'Salary allocation saved successfully!']);
    }
}
