<?php

namespace App\Http\Controllers\Resorts\TalentAcquisition;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\JobDescription;
use App\Models\JobDescriptionEmployeeRecord;
use App\Models\ResortSiteSettings;
use App\Models\Resort;
use App\Models\Employee;
use Illuminate\Support\Facades\Auth;
use Validator;
use Illuminate\Validation\Rule;
use DB;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use Illuminate\Support\Str;
class JobDescriptionController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */

    public $resort;
     public function __construct()
     {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
     }
    public function index()
    {
        // if(Common::checkRouteWisePermission('resort.ta.jobdescription.index',config('settings.resort_permissions.view')) == false){
        //     return abort(403, 'Unauthorized access');
        // }
        $page_title="Job Description";

        return view('resorts.talentacquisition.jobdescription.index',compact('page_title'));
    }
    public function GetJobDescList(Request $request)
    {
            $complianceStatus = $request->get('compliance_status');
            $searchTerm = $request->get('searchTerm');

            $JobDescription = JobDescription::select([
                'job_descriptions.id',
                'job_descriptions.compliance',
                'job_descriptions.slug',
                't2.name as Division',
                't2.code as Division_Code',
                't3.name as Department',
                't3.code as Departmet_Code',
                't4.position_title as Position',

                't5.name as Positionname',
                't4.code as Position_Code',
                    't5.code as Section_Code',

                'job_descriptions.jobdescription',
                'job_descriptions.reason',
                'job_descriptions.Resort_id',
                'job_descriptions.created_at'


            ])
            ->join('resort_divisions as t2', 't2.id', '=', 'job_descriptions.Division_id')
            ->join('resort_departments as t3', 't3.id', '=', 'job_descriptions.Department_id')
            ->leftjoin('resort_positions as t4', 't4.id', '=', 'job_descriptions.Position_id')
            ->leftjoin('resort_sections as t5', 't5.id', '=', 'job_descriptions.Section_id')
            ->where('job_descriptions.Resort_id', $this->resort->resort_id)
            ->where("job_descriptions.compliance",$complianceStatus)
            ->orderBy('job_descriptions.id', 'DESC');
            // No department scoping existed here at all — any TA user saw every
            // department's job descriptions. Same pattern as everywhere else in
            // this app: non-HR/GM/EXCOM-in-HR-dept users are restricted to their
            // own department.
            $scopedDeptIds = Common::getScopedDepartmentIds();
            if (is_array($scopedDeptIds)) {
                $JobDescription->whereIn('job_descriptions.Department_id', $scopedDeptIds);
            }
            if ($searchTerm) {
                $JobDescription->where(function($query) use ($searchTerm) {
                    $query->where('t2.name', 'like', "%$searchTerm%")
                          ->orWhere('t3.name', 'like', "%$searchTerm%")
                          ->orWhere('t4.position_title', 'like', "%$searchTerm%")
                          ->orWhere('t5.name', 'like', "%$searchTerm%")

                          ->orWhere('t2.code', 'like', "%$searchTerm%")
                          ->orWhere('t3.code', 'like', "%$searchTerm%")
                          ->orWhere('t4.code', 'like', "%$searchTerm%")

                          ->orWhere('t5.code', 'like', "%$searchTerm%")
                          ->orWhere('job_descriptions.jobdescription', 'like', "%$searchTerm%"); // Job Description
                });
            }
            $JobDescription ->get();
            $edit_class = '';
            $delete_class = '';


            if(Common::checkRouteWisePermission('resort.ta.jobdescription.index',config('settings.resort_permissions.edit')) == false){
                $edit_class = 'd-none';
            }
            if(Common::checkRouteWisePermission('resort.ta.jobdescription.index',config('settings.resort_permissions.delete')) == false){
                $delete_class = 'd-none';
            }
            
            return datatables()->of($JobDescription)
                ->addColumn('action', function ($row) use ($edit_class, $delete_class) {
                    $editUrl = asset('resorts_assets/images/edit.svg');
                    $deleteUrl = asset('resorts_assets/images/trash-red.svg');
                    $redirectToMe = route('resort.ta.jobdescription.download', $row->slug);
                    // Per-employee issuance only makes sense once the template has
                    // passed compliance (sections 3-7) — a Rejected JD has nothing
                    // legally complete to issue to anyone yet.
                    $issuanceButtons = '';
                    if ($row->compliance === 'Rejected' && strpos((string) $row->reason, 'Awaiting HR decision on') === 0) {
                        $issuanceButtons = '<a href="javascript:void(0)" class="btn-tableIcon btnIcon-orange resolve-advisory-btn" title="Resolve compliance advisory" data-id="' . (int) $row->id . '"><i class="fa-solid fa-triangle-exclamation"></i></a>';
                    }
                    if (in_array($row->compliance, ['Approved', 'HR Approved'])) {
                        $issuanceButtons = '
                            <a href="javascript:void(0)" class="btn-tableIcon btnIcon-skyblue issue-jd-btn" title="Issue to employees" data-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '"><i class="fa-regular fa-paper-plane"></i></a>
                            <a href="javascript:void(0)" class="btn-tableIcon btnIcon-orange view-jd-employees-btn" title="View employee sign-off" data-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '"><i class="fa-solid fa-users"></i></a>';
                    }
                    return '
                            <a href="javascript:void(0)" class="btn-tableIcon btnIcon-orange viewJobDesc " data-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8').'"><i class="fa-regular fa-eye"></i></a>
                            <a target="_blank" href="'.$redirectToMe.'" class="btn-tableIcon btnIcon-skyblue"><i class="fa-regular fa-download"></i></a>
                            <a href="javascript:void(0)" class="btn-lg-icon icon-bg-green me-1 edit-row-btn '.$edit_class.'"
                            data-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . $editUrl . '" alt="Edit" class="img-fluid" />
                            </a>
                            <a href="javascript:void(0)" class="btn-lg-icon icon-bg-red delete-row-btn '.$delete_class.'"
                           data-id="'. htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '" >
                                <img src="' . $deleteUrl . '" alt="Delete" class="img-fluid" />
                            </a>' . $issuanceButtons;
                })
                ->addColumn('Division', function ($row) {
                      return  $row->Division.'   '.'<span class="badge badge-themeLight">'. htmlspecialchars($row->Division_Code, ENT_QUOTES, 'UTF-8') . '</span>';
                })

                ->addColumn('Department', function ($row) {
                    return  $row->Department.'   '.'<span class="badge badge-themeLight">'. htmlspecialchars($row->Departmet_Code, ENT_QUOTES, 'UTF-8') . '</span>';
                })

                ->addColumn('Position', function ($row) {
                    return  $row->Position.'   '.'<span class="badge badge-themeLight">'. htmlspecialchars($row->Position_Code, ENT_QUOTES, 'UTF-8') . '</span>';
                })

                ->addColumn('Section', function ($row) {
                    $sectionStr='';
                    if(isset($row->Position_Code) && !empty($row->Position_Code)){
                            $sectionStr= htmlspecialchars($row->Section_Code, ENT_QUOTES, 'UTF-8');
                         }else{
                            $sectionStr= "-";
                        }
                    return  $row->Section_Code.'   '.'<span class="badge badge-themeLight">'.$sectionStr. '</span>';
                })

                ->addColumn('JobDescription', function ($row)
                {

                    return   nl2br(Common::SliceParegraph($row->jobdescription)) ;
                })

                ->addColumn('Compliance', function ($row) {

                    if($row->compliance == "Approved")
                    {
                        return '<span class="text-successTheme"><i class="fa-solid fa-circle-check  me-2"></i>Compliance Passed</span>';

                    }
                    else if($row->compliance == "HR Approved")
                    {
                        return '<span class="text-warning"><i class="fa-solid fa-circle-exclamation  me-2"></i>HR Approved</span>';
                    }
                    else
                    {
                        return '<span class="text-danger"><i class="fa-solid fa-circle-xmark  me-2"></i>Compliance Rejected</span>';

                    }

                })

                ->addColumn('Reason', function ($row) {
                    if($row->compliance == "HR Approved" && !empty($row->reason))
                    {
                        return '<span class="text-warning">'.htmlspecialchars($row->reason, ENT_QUOTES, 'UTF-8').'</span>';
                    }
                    if($row->compliance == "Rejected" && !empty($row->reason))
                    {
                        return '<span class="text-danger">'.htmlspecialchars($row->reason, ENT_QUOTES, 'UTF-8').'</span>';
                    }
                    else if($row->compliance == "Rejected")
                    {
                        return '<span class="text-muted">-</span>';
                    }
                    return '';
                })

                ->rawColumns(['Division', 'Department', 'Position', 'Section','Compliance','JobDescription','Reason','action'])
                ->make(true);

        //    } catch (\Exception $e) {
        //     \Log::emergency("File: " . $e->getFile());
        //     \Log::emergency("Line: " . $e->getLine());
        //     \Log::emergency("Message: " . $e->getMessage());
        //     return response()->json(['error' => 'Failed to fetch data'], 500);
        // }
    }
    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'jobdescription' => [
                'required',
                Rule::unique('job_descriptions')
                    ->where(function ($query) use ($request) {
                        return $query
                            ->where('resort_id', $this->resort->resort_id)
                            ->where('Division_id', $request->Division_id)
                            ->where('Department_id', $request->Department_id)
                            ->where('Position_id', $request->Position_id);
                            // ->where('jobdescription', $request->jobdescription);
                    })
            ],
        ], [
            'jobdescription.required' => 'Please Enter Job Description.',
            'jobdescription.unique' => 'This job description already exists for this position.'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
   
            $slug = Str::slug("JD-".Str::random(8));

  
            $jobDescription =JobDescription::create([
                "Resort_id"=>$this->resort->resort_id,
                'Division_id' => $request->Division_id,
                'Department_id'=> $request->Department_id,
                'Position_id'=> $request->Position_id,
                'Section_id '=> $request->Section_id,
                'jobdescription'=> \Mews\Purifier\Facades\Purifier::clean((string) $request->jobdescription, 'richtext'),   // rendered raw in the PDF/HTML views
                "compliance"=>"Rejected",
                "slug"=> $slug
            ]);
            // dd($jobDescription);
          
            // Set up PDF configuration

            // Generate PDF
            $pdf = \PDF::loadView('resorts.talentacquisition.jobdescription.download', [
                'j' => $jobDescription,
                'sitesettings' => ResortSiteSettings::where('resort_id', $this->resort->resort_id)->first(['resort_id','header_img','footer_img','Footer']),
                'ResortData' => Resort::find($this->resort->resort_id)
            ]);

            // Set PDF properties
            $pdf->setPaper('a4', 'portrait');
            $filename = 'JobDescription_' . $slug . '.pdf';

            // CURLFile below needs a real local path to upload from, so this still needs a
            // local scratch copy — storage/app is always writable regardless of the public/
            // directory's permissions on this deploy (which is what was 500ing). The durable
            // copy for record-keeping goes to Wasabi via StorageHelper, disk-agnostic.
            $absolute_path = storage_path('app/tmp/' . $filename);
            if (!file_exists(dirname($absolute_path))) {
                mkdir(dirname($absolute_path), 0755, true);
            }

            $pdf->save($absolute_path);
            // jd_path carries a "public/" prefix (meaningful for the old public_path() local
            // write, not for a Wasabi bucket key) — strip it to match the relative-path
            // convention every other StorageHelper::put() caller uses (e.g. PayrollController's
            // 'uploads/payslip', no "public/").
            $wasabiPath = preg_replace('#^public/#', '', config('settings.jd_path')) . '/' . $filename;
            StorageHelper::put($wasabiPath, $pdf->output());

            // Run the AI job-description compliance check on the generated PDF
            // and persist the result. The /check_compliance endpoint returns a
            // per-element Pass/Fail map; we mark Approved only when EVERY
            // required element is present, otherwise Rejected with the missing
            // elements as the reason. The endpoint MUST be /check_compliance
            // (PDF) — /check_agreement_compliance only accepts .docx and would
            // 422 on a JD PDF. Failures are logged and surfaced as a reason so
            // the column is never a blank "-".
            // Employer/employee identity (sections 1-2) isn't filled in at the
            // template stage — no employee exists on a job_descriptions row yet —
            // so only gate on sections 3-7 here.
            // Advisory model: title/duties are hard requirements (missing =>
            // Rejected). Place of employment / working hours are soft — resorts
            // run rotational shifts, so HR is asked what to do (see
            // resolveAdvisory) instead of an automatic Rejected.
            $hardElements = ['job_title_duties' => 'Job title and duties'];
            $softElements = [
                'working_hours'       => 'Working hours',
                'place_of_employment' => 'Place of employment',
            ];
            $advisory = null;
            try {
                $aiUrl = rtrim((string) config('services.ai_service.url'), '/') . '/check_compliance';
                // Same JD text for the same position = same verdict: cached per resort by sha256 of
                // what the PDF is rendered from (the PDF bytes carry a timestamp). Failures aren't cached.
                $err = '';
                $response = '';
                $checks = \App\Services\AiProcessingCache::remember((int) $jobDescription->Resort_id, 'ai_service.check_compliance',
                    $jobDescription->Position_id . '|' . $jobDescription->jobdescription,
                    function () use ($aiUrl, $absolute_path, $filename, &$err, &$response) {
                        try {
                            $resp = \Illuminate\Support\Facades\Http::withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
                                ->acceptJson()->connectTimeout(5)
                                // OCR + LLM can be slow; allow generous wall before giving up.
                                ->timeout(90)
                                ->attach('job_description', (string) file_get_contents($absolute_path), $filename, ['Content-Type' => 'application/pdf'])
                                ->post($aiUrl);
                        } catch (\Throwable $e) {
                            $err = $e->getMessage();
                            return null;
                        }
                        $response = $resp->body();
                        $decoded  = $resp->json();
                        return (is_array($decoded) && isset($decoded['compliance']) && is_array($decoded['compliance']))
                            ? $decoded['compliance']
                            : null;
                    }, null, ['feature' => 'ai_service.check_compliance', 'provider' => 'ai_service', 'record_call' => true]);

                if (!is_array($checks) || empty($checks)) {
                    \Log::warning("JD compliance check unavailable (jd #{$jobDescription->id}, url={$aiUrl}): " . ($err ?: substr((string) $response, 0, 300)));
                    $jobDescription->compliance = 'Rejected';
                    $jobDescription->reason     = 'Automated compliance check could not be completed; please review manually.';
                    $jobDescription->save();
                } else {
                    // An element passes when its value is truthy / "Pass".
                    // AI verdict AND the deterministic backstop: the backstop can only
                    // downgrade a pass, never turn a fail into a pass.
                    $backstop = $this->backstopChecks((string) $jobDescription->jobdescription, Resort::find($jobDescription->Resort_id));
                    $isPassed = function ($key) use ($checks, $backstop) {
                        $val = $checks[$key] ?? false;
                        $aiPass = $val === true || $val === 1
                            || (is_string($val) && in_array(strtolower($val), ['pass', 'true', 'yes', '1'], true));
                        return $aiPass && ($backstop[$key] ?? true);
                    };
                    $missing = [];
                    foreach ($hardElements as $key => $label) {
                        if (!$isPassed($key)) {
                            $missing[] = $label;
                        }
                    }
                    $softMissing = [];
                    foreach ($softElements as $key => $label) {
                        if (!$isPassed($key)) {
                            $softMissing[$key] = $label;
                        }
                    }

                    if (!empty($missing)) {
                        $jobDescription->compliance = 'Rejected';
                        $jobDescription->reason     = 'Missing required content: ' . implode(', ', array_merge($missing, $softMissing)) . '.';
                    } elseif (empty($softMissing)) {
                        $jobDescription->compliance = 'Approved';
                        $jobDescription->reason     = null;
                    } else {
                        // Left Rejected until HR answers the advisory pop-up.
                        $jobDescription->compliance = 'Rejected';
                        $jobDescription->reason     = 'Awaiting HR decision on: ' . implode(', ', $softMissing) . '.';
                        $advisory = $this->buildAdvisory($jobDescription, array_keys($softMissing));
                    }
                    $jobDescription->save();
                }
            } catch (\Throwable $e) {
                \Log::error("JD compliance check error (jd #{$jobDescription->id}): " . $e->getMessage());
                $jobDescription->compliance = 'Rejected';
                $jobDescription->reason     = 'Automated compliance check could not be completed; please review manually.';
                $jobDescription->save();
            }

            return response()->json(['success' => true, 'message' => 'Job Description Added successfully.', 'advisory' => $advisory],200);

    }

    /**
     * Cheap regex sanity checks on the JD body, independent of the AI verdict.
     * Deliberately blunt (English only, number words limited) — hence used
     * downgrade-only. Keys match the AI `compliance` keys they gate.
     */
    private function backstopChecks(string $html, $resort): array
    {
        $text = html_entity_decode(strip_tags(preg_replace('#</(p|li|h\d|div|tr|br)>|<br\s*/?>#i', ' ', $html)), ENT_QUOTES | ENT_HTML5);
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        $duties = str_word_count($text) >= 30 || preg_match_all('/<li[\s>]/i', $html) >= 2;

        $placeholder = preg_match('/\[[^\]]+\]|<[^>]+>|\bTBD\b|XXX|_{3,}/i', $text);
        $named = false;
        foreach ([$resort->resort_name ?? null, $resort->address1 ?? null] as $needle) {
            if ($needle && mb_strlen(trim($needle)) >= 3 && stripos($text, trim($needle)) !== false) {
                $named = true;
            }
        }
        $place = !$placeholder && ($named
            || preg_match('/(place of (employment|work)|work location|location|island|atoll)\W{0,5}[a-z]{3,}/i', $text));

        $words = 'one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|forty|forty-eight|thirty|thirty-six|thirty-eight|forty-five|fifty';
        $hours = preg_match('/\d+\s*(hours?|hrs?)\b/i', $text)
            || preg_match('/\b(' . $words . ')[\s-]+hours?\b/i', $text)
            || preg_match('/\d{1,2}[:.]\d{2}\s*(am|pm)?\s*(-|–|to)\s*\d{1,2}[:.]\d{2}/i', $text)
            || preg_match('/\bshifts?\b[^.]{0,40}\d/i', $text);

        return [
            'job_title_duties'    => (bool) $duties,
            'place_of_employment' => (bool) $place,
            'working_hours'       => (bool) $hours,
        ];
    }

    /** Pending advisory item keys, parsed from the parked "Awaiting HR decision on: ..." reason. */
    private function pendingAdvisoryKeys(string $reason): array
    {
        return array_keys(array_filter([
            'working_hours' => stripos($reason, 'Working hours') !== false,
            'place_of_employment' => stripos($reason, 'Place of employment') !== false,
        ]));
    }

    private function buildAdvisory(JobDescription $jd, array $keys): array
    {
        $resort = Resort::find($jd->Resort_id);
        $address = trim(implode(', ', array_filter([$resort->address1 ?? null, $resort->address2 ?? null, $resort->city ?? null, $resort->country ?? null])));
        $items = [
            'working_hours' => [
                'key' => 'working_hours',
                'label' => 'Working hours',
                'law' => 'Section 7, Employment Act requires the working hours to be stated. As many organizations run rotating shifts an exact clock schedule is not required, but stating a total hours figure satisfies the law better.',
                'suggestion' => "Given the organization's shift-based operations, the employee's exact shift will be shared weekly; the normal working day will not exceed 8 hours.",
            ],
            'place_of_employment' => [
                'key' => 'place_of_employment',
                'label' => 'Place of employment',
                'law' => "The organization's own address is the implied place of employment; stating it makes the position legally complete.",
                'suggestion' => 'The place of employment is ' . ($resort->resort_name ?? 'the organization') . ($address ? ', ' . $address : '') . '.',
            ],
        ];
        return ['jd_id' => $jd->id, 'items' => array_values(array_intersect_key($items, array_flip($keys)))];
    }

    /** Rebuild the advisory pop-up for a JD still awaiting HR's decision. */
    public function getAdvisory($id)
    {
        $jd = JobDescription::where('Resort_id', $this->resort->resort_id)->find($id);
        $scopedDeptIds = Common::getScopedDepartmentIds();
        if (!$jd || (is_array($scopedDeptIds) && !in_array($jd->Department_id, $scopedDeptIds))) {
            return response()->json(['success' => false, 'message' => 'Job description not found.'], 404);
        }
        $reason = (string) $jd->reason;
        if ($jd->compliance !== 'Rejected' || strpos($reason, 'Awaiting HR decision on') !== 0) {
            return response()->json(['success' => false, 'message' => 'No pending advisory for this job description.'], 422);
        }
        return response()->json(['success' => true, 'advisory' => $this->buildAdvisory($jd, $this->pendingAdvisoryKeys($reason))]);
    }

    /**
     * HR's answer to the advisory pop-up: per item either insert text (as-is
     * or edited) or skip. All inserted => Approved (genuine pass, no AI
     * re-call needed for text HR just wrote); any skipped => HR Approved
     * with the skipped items recorded in `reason`.
     */
    public function resolveAdvisory(Request $request, $id)
    {
        $jd = JobDescription::where('Resort_id', $this->resort->resort_id)->find($id);
        if (!$jd) {
            return response()->json(['success' => false, 'message' => 'Job description not found.'], 404);
        }
        $scopedDeptIds = Common::getScopedDepartmentIds();
        if (is_array($scopedDeptIds) && !in_array($jd->Department_id, $scopedDeptIds)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access to this department.'], 403);
        }
        // Only a JD parked at the advisory step can be resolved.
        if ($jd->compliance !== 'Rejected' || strpos((string) $jd->reason, 'Awaiting HR decision on') !== 0) {
            return response()->json(['success' => false, 'message' => 'No pending advisory for this job description.'], 422);
        }

        $labels = ['working_hours' => 'Working hours', 'place_of_employment' => 'Place of employment'];
        $decisions = (array) $request->input('items', []);
        $skipped = [];
        $inserted = [];
        // Pending set comes from the parked reason, not the client: a pending
        // item with no decision counts as skipped, decisions for items that
        // were never pending are ignored.
        foreach ($this->pendingAdvisoryKeys((string) $jd->reason) as $key) {
            $label = $labels[$key];
            $text = trim((string) ($decisions[$key]['text'] ?? ''));
            if (($decisions[$key]['action'] ?? '') === 'insert' && $text !== '') {
                $inserted[] = $text;
            } else {
                $skipped[] = $label;
            }
        }
        if ($inserted) {
            // JD body is CKEditor HTML (rendered raw), so append as paragraphs.
            $jd->jobdescription = $jd->jobdescription . implode('', array_map(fn ($t) => '<p>' . e($t) . '</p>', $inserted));
        }
        if ($skipped) {
            $jd->compliance = 'HR Approved';
            $jd->reason = implode(' and ', $skipped) . ' not specified — issued on HR\'s decision.';
        } else {
            $jd->compliance = 'Approved';
            $jd->reason = null;
        }
        $jd->save();
        return response()->json(['success' => true, 'compliance' => $jd->compliance]);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {

        try{

            $j = JobDescription::where('Resort_id', $this->resort->resort_id)->find($id);
            if (!$j) {
                return response()->json(['success' => false, 'message' => 'Job description not found.'], 404);
            }
            return response()->json(['success' => true, 'data'=> strip_tags($j->jobdescription)],200);

        }
        catch( \Exception $e )
        {


            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to Get job description  .'], 500);

        }
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        try{

            $j = JobDescription::where('Resort_id', $this->resort->resort_id)->find($id);
            if (!$j) {
                return response()->json(['success' => false, 'message' => 'Job description not found.'], 404);
            }
            return response()->json(['success' => true, 'data'=> $j->jobdescription],200);

        }
        catch( \Exception $e )
        {


            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to Get job description  .'], 500);

        }

    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        DB::beginTransaction();
        try{

            $j = JobDescription::where('Resort_id', $this->resort->resort_id)->find($id);
            if (!$j) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Job description not found.'], 404);
            }
            $j->jobdescription = \Mews\Purifier\Facades\Purifier::clean((string) $request->jobdescription, 'richtext');   // rendered raw in the PDF/HTML views
            $j->save();
            DB::commit();
            return response()->json(['success' => true, 'message' => 'Suceessfully Updated Job description  .'],200);

        }
        catch( \Exception $e )
        {

            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to Update job description  .'], 500);

        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        DB::beginTransaction();
        try{

            $j = JobDescription::where('Resort_id', $this->resort->resort_id)->find($id);
            if (!$j) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Job description not found.'], 404);
            }
            $j->delete();
            DB::commit();
            return response()->json(['success' => true, 'message' => 'Suceessfully Removed Job description  .'],200);

        }
        catch( \Exception $e )
        {

            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to Remove the job description  .'], 500);

        }
    }

    public function download($slug)
    {
        $j = JobDescription::where('Resort_id', $this->resort->resort_id)->where("slug",$slug)->firstOrFail();   // was any resort's JD by slug
        $sitesettings = ResortSiteSettings::where('resort_id', $this->resort->resort_id)->first(['resort_id','header_img','footer_img','Footer']);
        $ResortData = Resort::find($this->resort->resort_id);

        $resort_id = $ResortData->resort_id;
        return view('resorts.talentacquisition.jobdescription.download',compact('sitesettings','j','ResortData',));
    }

   
    public function fetchByPosition(Request $request, $positionId)
    {
        // $positionId = $request->input('position_id');
    
        $j = JobDescription::where('Position_id', $positionId)
            ->where('Resort_id', auth()->user()->resort_id)
            ->first();
    
        if (!$j) {
            return response()->json(['html' => '<p>No job description found.</p>']);
        }
    
        $sitesettings = ResortSiteSettings::where('resort_id', $this->resort->resort_id)->first(['resort_id','header_img','footer_img','Footer']);
        $ResortData = Resort::find($this->resort->resort_id);

        $resort_id = $ResortData->resort_id;
        return view('resorts.talentacquisition.jobdescription.download',compact('sitesettings','j','ResortData',));
    }

    /**
     * No fixed "HR Director" role exists anywhere in this app (checked
     * ResortAdmin/roles) — the employer signature is snapshotted from
     * whichever resort-admin actually clicks Issue, same identity the JD
     * template itself was authored/approved under.
     */
    private const EMPLOYER_TYPE_OF_WORK = 'Hospitality Operations';
    private const EMPLOYER_NATIONALITY = 'Maldivian';

    /**
     * Part 2.2-2.4: find every employee currently in this JD's Division/
     * Department/Position/Section who doesn't already have a record for
     * this template, snapshot employer+employee identity and the
     * employer's signature, generate the per-employee PDF, save it to
     * File Management, and notify the employee. Re-running this for an
     * already-issued JD only picks up employees who joined the position
     * since — this is also 2.7's "send to new employees" action, same
     * endpoint, no separate code path needed.
     */
    public function issueToEmployees($id)
    {
        $jd = JobDescription::where('Resort_id', $this->resort->resort_id)->find($id);
        if (!$jd) {
            return response()->json(['success' => false, 'message' => 'Job description not found.'], 404);
        }
        if (!in_array($jd->compliance, ['Approved', 'HR Approved'])) {
            return response()->json(['success' => false, 'message' => 'This job description has not passed compliance yet.'], 422);
        }

        $scopedDeptIds = Common::getScopedDepartmentIds();
        if (is_array($scopedDeptIds) && !in_array($jd->Department_id, $scopedDeptIds)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access to this department.'], 403);
        }

        $resortData = Resort::find($jd->Resort_id);

        // Employer signatory is the resort's HR Director, never whoever
        // clicks Issue. Resolved and validated once, before any record is
        // created, so a bad setup blocks the whole batch instead of
        // producing "signed" PDFs with no signature.
        $director = Common::resolveHrDirector($jd->Resort_id);
        $directorEmp = $director['employee'];
        if (!$directorEmp) {
            return response()->json(['success' => false, 'message' => 'No HR Director configured for this organization.'], 422);
        }
        $directorAdmin = $directorEmp->resortAdmin;
        $directorName = trim(collect([optional($directorAdmin)->first_name, optional($directorAdmin)->middle_name, optional($directorAdmin)->last_name])->filter()->implode(' ')) ?: $directorEmp->Emp_id;
        if (!$directorAdmin || !Common::signatureImageDataUri($directorAdmin->signature_img)) {
            return response()->json(['success' => false, 'message' => "HR Director {$directorName} has no e-signature on file; ask them to add one in their profile."], 422);
        }

        $employeeQuery = Employee::where('resort_id', $jd->Resort_id)
            ->where('division_id', $jd->Division_id)
            ->where('Dept_id', $jd->Department_id);
        if (!empty($jd->Position_id)) {
            $employeeQuery->where('Position_id', $jd->Position_id);
        }
        if (!empty($jd->Section_id)) {
            $employeeQuery->where('Section_id', $jd->Section_id);
        }

        $existingEmpIds = JobDescriptionEmployeeRecord::where('job_description_id', $jd->id)->pluck('employee_id')->all();
        $newEmployees = $employeeQuery->whereNotIn('id', $existingEmpIds)->get();

        if ($newEmployees->isEmpty()) {
            return response()->json(['success' => true, 'message' => 'No new employees to issue this job description to.', 'issued_count' => 0]);
        }

        $employerAddress = implode(', ', array_filter([
            optional($resortData)->address1,
            optional($resortData)->address2,
            optional($resortData)->city,
            optional($resortData)->state,
            optional($resortData)->zip,
            optional($resortData)->country,
        ]));

        $issuedCount = 0;
        foreach ($newEmployees as $employee) {
            $record = null;
            try {
                // employees has no first_name/last_name of its own — that
                // identity lives on the linked resort_admins row.
                $admin = $employee->resortAdmin;
                $fullName = trim(collect([optional($admin)->first_name, optional($admin)->middle_name, optional($admin)->last_name])->filter()->implode(' ')) ?: $employee->Emp_id;

                $record = JobDescriptionEmployeeRecord::create([
                    'resort_id'                  => $jd->Resort_id,
                    'job_description_id'         => $jd->id,
                    'employee_id'                => $employee->id,
                    'employer_name'               => optional($resortData)->resort_name,
                    'employer_address'            => $employerAddress ?: null,
                    'employer_nationality'        => self::EMPLOYER_NATIONALITY,
                    'employer_type_of_work'       => self::EMPLOYER_TYPE_OF_WORK,
                    'employer_signatory_employee_id'    => $directorEmp->id,
                    'employer_signatory_name'           => $directorName,
                    'employer_signatory_designation'    => optional($directorEmp->position)->position_title,
                    'employer_signatory_id_card_number' => $directorEmp->nid ?: $directorEmp->passport_number,
                    'employee_full_name'          => $fullName,
                    'employee_permanent_address'  => $employee->permanent_address ?: $employee->present_address,
                    'employee_current_address'    => $employee->current_address ?: $employee->present_address,
                    'employee_id_card_number'     => $employee->nid ?: $employee->passport_number,
                    'employee_dob'                => $employee->dob ?: null,
                    'employee_nationality'        => $employee->nationality,
                    'status'                      => 'Pending',
                    'sent_at'                     => now(),
                ]);

                $signature = Common::snapshotSignature($directorEmp->Admin_Parent_id, 'job_description_employer', $record->id);
                if (empty($signature['signature_img']) || !Common::signatureImageDataUri($signature['signature_img'])) {
                    throw new \Exception('Employer signature snapshot unusable');
                }
                $record->employer_signature_path = $signature['signature_img'];
                $record->save();

                Common::generateAndStoreJobDescriptionPdf($record);

                Common::notifyEmployees(
                    $jd->Resort_id,
                    [$employee->id],
                    'Job Description Ready for Review',
                    'A job description for your position is ready for your review and consent.',
                    'TalentAcquisition',
                    $record->id,
                    'job-description-employee-record'
                );

                $issuedCount++;
            } catch (\Throwable $e) {
                // Don't leave a half-built record behind — it would make the
                // employee look "already issued" and block a retry.
                if ($record) {
                    $record->delete();
                }
                \Log::error('issueToEmployees failed for employee #' . $employee->id . ' / jd #' . $jd->id . ': ' . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Issued to {$issuedCount} employee(s)." . ($director['warning'] ? ' ' . $director['warning'] : ''),
            'issued_count' => $issuedCount,
        ]);
    }

    /**
     * Part 2.6: per-employee sign-off breakdown for one JD template, shown
     * in a modal on the existing JD list page rather than a new dashboard.
     */
    public function GetEmployeeRecordsList(Request $request, $id)
    {
        $jd = JobDescription::where('Resort_id', $this->resort->resort_id)->find($id);
        if (!$jd) {
            return response()->json(['success' => false, 'message' => 'Job description not found.'], 404);
        }
        $scopedDeptIds = Common::getScopedDepartmentIds();
        if (is_array($scopedDeptIds) && !in_array($jd->Department_id, $scopedDeptIds)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access to this department.'], 403);
        }

        // employee_full_name is already snapshotted on the record itself —
        // only need Emp_id from the live employee for the badge.
        $records = JobDescriptionEmployeeRecord::with('employee:id,Emp_id')
            ->where('job_description_id', $jd->id)
            ->orderBy('id', 'DESC');

        return datatables()->of($records)
            ->addColumn('EmployeeName', function ($row) {
                return e($row->employee_full_name) . ' <span class="badge badge-themeLight">' . htmlspecialchars(optional($row->employee)->Emp_id, ENT_QUOTES, 'UTF-8') . '</span>';
            })
            ->addColumn('Status', function ($row) {
                $map = [
                    'Pending'  => 'text-warning',
                    'Signed'   => 'text-successTheme',
                    'Declined' => 'text-danger',
                ];
                $class = $map[$row->status] ?? '';
                return '<span class="' . $class . '">' . htmlspecialchars($row->status, ENT_QUOTES, 'UTF-8') . '</span>';
            })
            ->addColumn('DeclineReason', function ($row) {
                return $row->status === 'Declined' ? htmlspecialchars($row->decline_reason ?? '-', ENT_QUOTES, 'UTF-8') : '-';
            })
            ->addColumn('action', function ($row) {
                if ($row->status !== 'Declined') {
                    return '';
                }
                return '<a href="javascript:void(0)" class="btn btn-sm btn-themeBlue resend-jd-btn" data-id="' . $row->id . '">Resend</a>';
            })
            ->rawColumns(['EmployeeName', 'Status', 'action'])
            ->make(true);
    }

    /**
     * Part 2.5 step 3: HR's resend action on a Declined record — resets
     * the SAME record to Pending rather than creating a new one, so this
     * stays a loop on one row instead of a growing list of attempts.
     */
    public function resendDeclined($id)
    {
        $record = JobDescriptionEmployeeRecord::with('jobDescription')->where('resort_id', $this->resort->resort_id)->find($id);
        if (!$record) {
            return response()->json(['success' => false, 'message' => 'Record not found.'], 404);
        }
        $scopedDeptIds = Common::getScopedDepartmentIds();
        if (is_array($scopedDeptIds) && !in_array(optional($record->jobDescription)->Department_id, $scopedDeptIds)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access to this department.'], 403);
        }
        if ($record->status !== 'Declined') {
            return response()->json(['success' => false, 'message' => 'Only declined records can be resent.'], 422);
        }

        $record->status = 'Pending';
        $record->decline_reason = null;
        $record->resend_count = $record->resend_count + 1;
        $record->sent_at = now();
        $record->save();

        Common::notifyEmployees(
            $record->resort_id,
            [$record->employee_id],
            'Job Description Ready for Review',
            'A job description for your position is ready for your review and consent.',
            'TalentAcquisition',
            $record->id,
            'job-description-employee-record'
        );

        return response()->json(['success' => true, 'message' => 'Resent to employee.']);
    }

}
