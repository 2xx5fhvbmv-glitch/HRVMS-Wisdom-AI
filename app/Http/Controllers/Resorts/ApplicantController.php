<?php
namespace App\Http\Controllers\Resorts;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Support\Facades\Session;
use DB;
use BrowserDetect;
use Route;
use File;
use App\Models\Resort;
use App\Models\ResortAdmin;
use App\Models\ResortDivision;
use App\Models\Division;
use App\Models\State;
use App\Models\Country;
use App\Models\City;
use App\Models\Vacancies;
use App\Models\Questionnaire;
use App\Models\QuestionnaireChild;
use App\Models\VideoQuestion;
use App\Models\ResortLanguages;
use App\Models\Temp_language_video_store;
use App\Models\Applicant_form_data;
use App\Models\Work_experience_applicant_form;
use App\Models\Education_applicant_form;
use App\Models\Applicant_form_job_assessment;
use App\Models\ApplicantLanguage;
use App\Models\TermsAndCondition;
use App\Models\ApplicantWiseStatus;
use App\Models\FilemangementSystem;
use App\Models\ApplicationLink;
use App\Helpers\Common;
use App\Events\ResortNotificationEvent;
class ApplicantController extends Controller
{
    public function showapplicantForm(Request $request,$id)
    {
        $page_title = 'Job Applicant Form';
        $source = base64_decode($request->get('source'));

        // Auto-detect source from referrer if no source param provided
        if (empty($source)) {
            $referrer = $request->headers->get('referer', '');
            $referrerMap = [
                'facebook.com' => 'Facebook',
                'fb.com' => 'Facebook',
                'instagram.com' => 'Instagram',
                'linkedin.com' => 'LinkedIn',
                'twitter.com' => 'Twitter',
                'x.com' => 'Twitter',
                'indeed.com' => 'Indeed',
            ];
            foreach ($referrerMap as $domain => $sourceName) {
                if (stripos($referrer, $domain) !== false) {
                    $source = $sourceName;
                    break;
                }
            }
            if (empty($source)) {
                $source = 'Direct';
            }
        }

        $resort_id_de = base64_decode($id);

        $get_ids = explode("/", $resort_id_de);
        $resort_id = @$get_ids['0'];
        $ta_childid = @$get_ids['1'];
        $v_id = @$get_ids['2'];

        $linkDetails = ApplicationLink::where('Resort_id', $resort_id)
                        ->where('ta_child_id', $ta_childid)
                        ->first();

        // Check if link exists and validate expiry date
        if (!$linkDetails) {
            return redirect()->back()->with('error', 'Application link not found.');
        }

        // Validate link expiry
        if ($linkDetails->link_Expiry_date) {
            $expiryDate = \Carbon\Carbon::parse($linkDetails->link_Expiry_date);
            $today = \Carbon\Carbon::now();

            if ($today->greaterThan($expiryDate)) {
                return redirect()->back()->with('error', 'This application link has expired.');
            }
        }

        // Only the vacancy this link was issued for (child -> parent -> V_id); the v_id in the URL can be edited.
        $linkVacancyId = \App\Models\TAnotificationParent::whereKey(\App\Models\TAnotificationChild::whereKey($ta_childid)->value('Parent_ta_id'))->value('V_id');
        $get_vacancies = (int) $linkVacancyId === (int) $v_id ? Vacancies::where('id', $v_id)->where('Resort_id', $resort_id)->first() : null;
        if (!$get_vacancies) {
            return redirect()->back()->with('error', 'Application link not found.');
        }
        // TA audit H2 (rule 2): only an Active vacancy takes applications.
        if ($get_vacancies->status !== 'Active') {
            return redirect()->back()->with('error', 'This vacancy is no longer accepting applications.');
        }

        // Pin resort_id/vacancy_id to the validated link for this browser
        // session — applicant_formStore / applicant_tempVideoStore trust
        // these session values instead of the client-supplied hidden
        // fields of the same name, so a tampered resort_id/vacancy_id in
        // the posted form can no longer file an application into a
        // different resort's vacancy.
        Session::put('applicant_link', [
            'resort_id' => (int) $resort_id,
            'vacancy_id' => (int) $v_id,
            'ta_child_id' => $ta_childid,
        ]);
        $get_questionnaire = Questionnaire::where('Resort_id',$resort_id)
                        ->where('Department_id',$get_vacancies->department)
                        ->where('Division_id',$get_vacancies->division)
                        ->where('Position_id',$get_vacancies->position)
                        ->first();
        $get_Languages = ResortLanguages::select('name','id')->get();
        $countries = Country::all();

        //question get
        $termsAndCondition = TermsAndCondition::where('resort_id', $resort_id)->first();

   	    $get_questionnaireVideo = VideoQuestion::where('Q_Parent_id',$get_questionnaire->id)->groupBy('lang_id')->get();
   	    $get_questionnaireVideoshow = VideoQuestion::where('Q_Parent_id',$get_questionnaire->id)->get();
   	    $get_questionnaireChild = QuestionnaireChild::where('Q_Parent_id',$get_questionnaire->id)->get();
   	    $levelList = config('settings.levels');
        
        $logo = Resort::where('id', $resort_id)->first('id');
        return view('resorts.applicant_form.index',compact('logo','page_title','v_id','resort_id','termsAndCondition','get_questionnaireChild','get_questionnaireVideo','get_questionnaire','get_Languages','get_questionnaireVideoshow','levelList','countries','source'));
    }

    public function saveDraft(Request $request)
    {
        try {
            $step = $request->step;
            $sessionData = $request->except('step', '_token', 'video');

            // Handle video file upload
            if ($request->hasFile('video')) {
                $request->validate([
                    'video' => 'file|mimetypes:video/mp4,video/webm,video/ogg,video/quicktime|max:51200',
                ]);
                $video = $request->file('video');
                $extension = $video->extension() ?: 'mp4';
                $path = 'temp/applicant-drafts/' . Session::getId() . '/' . \Illuminate\Support\Str::uuid() . '.' . $extension;
                \App\Helpers\StorageHelper::put($path, file_get_contents($video->getRealPath()));
                $sessionData['video_path'] = $path; // Save file path instead of the file object
            }

            // Retrieve existing session data
            $existingData = Session::get('applicant_form', []);
            $existingData[$step] = $sessionData;

            Session::put('applicant_form', $existingData);

            return response()->json(['success' => true, 'message' => 'Step data saved successfully.']);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function getDraftStepData(Request $request)
    {
        $step = $request->step; // Get the step identifier
        $sessionData = Session::get('applicant_form', []);

        if (isset($sessionData[$step])) {
            $data = $sessionData[$step];
            if (isset($data['video_path'])) {
                unset($data['video_path']);
                $data['has_video'] = true;
            }
            return response()->json(['success' => true, 'data' => $data]);
        }

        return response()->json(['success' => false, 'message' => 'No data found for this step.']);
    }

    /**
     * Parse an uploaded CV via the FastAPI /extract_job_info endpoint
     * and return structured fields the front-end can use to pre-fill
     * the applicant form. Saves the applicant a few minutes of typing
     * and reduces transcription errors on name/email/phone.
     *
     * Accepts a single `cv` file (pdf | doc | docx, <= 5 MB). Returns
     * a normalised payload keyed by the form's `name=` attributes so
     * the JS layer can dumb-fill without per-field special-casing.
     */
    public function extractCv(Request $request)
    {
        $request->validate([
            'cv' => 'required|file|mimes:pdf,doc,docx|max:5120',
        ]);

        $file = $request->file('cv');
        // /extract_cv (CV-tuned prompt + structured Pydantic response).
        // Previously this called /extract_job_info, which was tuned for
        // JDs — the LLM emitted loose keys we had to normalise here.
        // The new endpoint returns the form-field schema directly.
        $url  = rtrim((string) config('services.cv_extractor.url'), '/') . '/extract_cv';

        // Same file = same fields: cached by sha256 of the bytes, per resort (the signed-in admin's, else the
        // vacancy of the applicant link this session opened; 0 when neither). Errors are not cached.
        $pinned   = Session::get('applicant_link');
        $resortId = (int) (Auth::guard('resort-admin')->user()->resort_id
            ?? ($pinned ? Vacancies::where('id', $pinned['vacancy_id'])->value('resort_id') : 0));
        $httpCode = 200;
        $decoded = \App\Services\AiProcessingCache::remember($resortId, 'ai_service.extract_cv', (string) file_get_contents($file->getRealPath()),
            function () use ($url, $file, &$httpCode) {
                try {
                    // Scanned PDFs hit the OCR fallback which adds 30-60s on top
                    // of the 5-15s LLM inference — verified ~74s on the user's
                    // actual labour-document PDF. 120s covers worst-case while
                    // text-layer PDFs still complete in <20s. The applicant is
                    // staring at a spinner; the UX cost of a slow response is
                    // patience, not a 502.
                    // The Wisdom AI service has no auth of its own beyond the
                    // shared-secret header (see config/services.php 'wisdom_ai').
                    $resp = \Illuminate\Support\Facades\Http::withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
                        ->connectTimeout(5)->timeout(120)
                        ->attach('pdf_file', (string) file_get_contents($file->getRealPath()), $file->getClientOriginalName(), ['Content-Type' => $file->getClientMimeType()])
                        ->post($url);
                } catch (\Throwable $e) {
                    \Log::warning("CV extract failed (url={$url}): " . $e->getMessage());
                    return ['__error' => 'unreachable'];
                }
                $httpCode = $resp->status();
                $body = $resp->json();
                if (!is_array($body)) {
                    return ['__error' => $resp->body() === '' ? 'unreachable' : 'shape'];
                }
                return $httpCode >= 400 ? ['__error' => 'http', 'body' => $body] : $body;
            }, null, ['feature' => 'ai_service.extract_cv', 'provider' => 'ai_service', 'record_call' => true]);

        if (($decoded['__error'] ?? null) === 'unreachable') {
            return response()->json([
                'success' => false,
                'message' => 'Could not parse the CV. You can fill the form manually.',
            ], 502);
        }

        if (($decoded['__error'] ?? null) === 'shape') {
            return response()->json([
                'success' => false,
                'message' => 'AI returned an unexpected response. Fill the form manually.',
            ], 502);
        }
        if (($decoded['__error'] ?? null) === 'http') {
            $decoded = $decoded['body'];
        }

        // FastAPI HTTPException emits {"detail": {...}} with a non-2xx
        // status. Previously we ignored the HTTP code, decoded the error
        // body, and reported success with empty fields[] — so applicants
        // who uploaded a scanned PDF saw "Read the CV but found nothing
        // new to pre-fill" instead of the actual "we couldn't OCR this
        // PDF" message.
        if ($httpCode >= 400) {
            $detail = $decoded['detail'] ?? null;
            $msg    = is_array($detail) ? (string) ($detail['message'] ?? 'CV could not be parsed.') : 'CV could not be parsed.';
            $stage  = is_array($detail) ? (string) ($detail['stage'] ?? '') : '';
            \Log::info("CV extract returned {$httpCode} (stage={$stage}): {$msg}");
            return response()->json([
                'success' => false,
                'stage'   => $stage,
                'message' => $msg . ' You can fill the form manually.',
            ], 422);
        }

        // The new /extract_cv response is already keyed by the form's
        // `name=` attributes — first_name, last_name, email,
        // mobile_number, dob, gender, etc. Plus structured arrays for
        // work_experience, education, languages, skills.
        //
        // We only need to filter out nulls and pass through. No key
        // mapping needed.
        $scalarKeys = [
            'first_name', 'last_name', 'email', 'mobile_number', 'dob',
            'gender', 'nationality', 'country', 'address_line_one',
            'city', 'state', 'pin_code', 'passport_no',
        ];

        $fields = [];
        foreach ($scalarKeys as $k) {
            $v = $decoded[$k] ?? null;
            if ($v !== null && $v !== '') {
                $fields[$k] = trim((string) $v);
            }
        }

        return response()->json([
            'success'         => true,
            'message'         => 'CV parsed.',
            'fields'          => $fields,
            // Structured arrays surfaced separately for future UI
            // (work-experience block, education block) — current JS
            // pre-fill ignores these for now.
            'work_experience' => is_array($decoded['work_experience'] ?? null) ? $decoded['work_experience'] : [],
            'education'       => is_array($decoded['education']       ?? null) ? $decoded['education']       : [],
            'languages'       => is_array($decoded['languages']       ?? null) ? $decoded['languages']       : [],
            'skills'          => is_array($decoded['skills']          ?? null) ? $decoded['skills']          : [],
            'raw'             => $decoded,
        ]);
    }

    public function applicant_formStore(Request $request)
    {
            // Vacancy closed after this applicant opened the form — the link is
            // expired but their session still carries the pinned context.
            // Checked before validation so they aren't asked to fix fields
            // and re-upload files for a vacancy that can't accept them.
            $pinned = Session::get('applicant_link');
            // TA audit H2 (rule 2): anything but Active (Closed, Cancelled, Draft, Inactive) stops taking applications.
            if ($pinned && !Vacancies::where('id', $pinned['vacancy_id'])->where('status', 'Active')->exists()) {
                return response()->json(['success' => false, 'message' => 'This vacancy is no longer accepting applications.'], 422);
            }

            // Validation rules
            $validatedData = $request->validate([
                'first_name' => 'required|string|max:100',
                'last_name' => 'required|string|max:100',
                'gender' => 'required',
                'dob' => 'required|date_format:d/m/Y',
                'country_phone_code' => 'required',
                'mobile_number' => 'required|string|max:20',
                'email' => 'required|email|max:150',
                'marital_status' => 'required',
                'number_of_children' => 'nullable|integer|min:0',
                'address_line_one' => 'required|string|max:255',
                'country' => 'required|integer|exists:countries,id',
                'city' => 'required|string|max:100',
                'pin_code' => 'required',
                'passport_no' => 'required|string|max:50',
                'passport_expiry_date' => 'required|date_format:d/m/Y',
                'job_title' => 'required|array|min:1',
                'job_title.*' => 'required|string|max:150',
                'employer_name' => 'required|array|min:1',
                'employer_name.*' => 'required|string|max:150',
                'work_start_date' => 'required|array|min:1',
                'work_start_date.*' => 'required|date_format:d/m/Y',
                'job_description_work' => 'required|array|min:1',
                'job_description_work.*' => 'required|string',
                'institute_name' => 'required|array|min:1',
                'institute_name.*' => 'required|string|max:150',
                'terms_conditions' => 'required',
                'select_months' => 'nullable|required_without:select_years|integer|between:1,12',
                'select_years' => 'nullable|required_without:select_months|integer|between:1,5',
                'curriculum_file' => 'required|file|mimes:pdf,doc,docx|max:5120',
                'passport' => 'required|file|mimes:pdf,jpg,jpeg,png,heic,heif|max:5120',
                'profile_picture' => 'required|mimes:jpeg,jpg,png,webp,heic,heif|max:5120',
                'full_length_photo' => 'required|mimes:jpeg,jpg,png,webp,heic,heif|max:5120',
                'other_document' => 'nullable|array|max:5',
                'other_document.*' => 'file|mimes:pdf,doc,docx,jpg,jpeg,png,heic,heif|max:5120',
                'resort_id' => 'required|integer',
                'vacancy_id' => 'required|integer',
            ]);

            // Trust only the resort_id/vacancy_id pinned to this session
            // when the applicant opened a valid, unexpired application
            // link (showapplicantForm) — never the client-supplied hidden
            // fields of the same name (T-06: those let anyone file an
            // application into any resort/vacancy without ever having a
            // link).
            $linkContext = Session::get('applicant_link');
            if (!$linkContext) {
                return response()->json(['success' => false, 'message' => 'Your application link has expired or is invalid. Please reopen the application link and try again.'], 422);
            }
            $request->merge(['resort_id' => $linkContext['resort_id'], 'vacancy_id' => $linkContext['vacancy_id']]);
            $vacancy_id = $request->vacancy_id;

            // TA audit M5 (rule 9): 18 or older, and the passport valid for at least 12 more months, on the application date.
            $dob = \Carbon\Carbon::createFromFormat('d/m/Y', $request->dob)->startOfDay();
            if ($dob->gt(now()->subYears(18)->startOfDay())) {
                return response()->json(['success' => false, 'message' => 'You must be 18 or older to apply.', 'errors' => ['dob' => ['You must be 18 or older to apply.']]], 422);
            }
            $passportExpiry = \Carbon\Carbon::createFromFormat('d/m/Y', $request->passport_expiry_date)->startOfDay();
            if ($passportExpiry->lt(now()->addMonthsNoOverflow(12)->startOfDay())) {
                return response()->json(['success' => false, 'message' => 'Your passport must be valid for at least 12 more months.', 'errors' => ['passport_expiry_date' => ['Your passport must be valid for at least 12 more months.']]], 422);
            }

            // TA audit H11 (rule 8): one application per person per vacancy, matched on email or passport number. This
            // also keeps a person HR rejected from applying again to the same vacancy (a new vacancy is fine).
            $alreadyApplied = Applicant_form_data::where('resort_id', $linkContext['resort_id'])
                ->where('Parent_v_id', $vacancy_id)
                ->where(function ($q) use ($request) {
                    $q->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim((string) $request->email))])
                        ->orWhereRaw('UPPER(REPLACE(passport_no, " ", "")) = ?', [strtoupper(str_replace(' ', '', (string) $request->passport_no))]);
                })
                ->exists();
            if ($alreadyApplied) {
                return response()->json(['success' => false, 'message' => 'You have already applied for this vacancy.'], 422);
            }

            // Matches the DB::commit() below / rollBack() in the catch (the begin used to sit, dead, after the return).
            DB::beginTransaction();
            try {

            // Fetch country and timezone
            $country = Country::where('id', $request->country)->first();
            $timezone = Common::getTimezoneByCountry($country->shortname);
            $applicant = new Applicant_form_data();
            $applicant->resort_id = $request->resort_id;
            $applicant->Parent_v_id = $request->vacancy_id;
            $applicant->Application_date = now();
            $applicant->passport_no = $request->passport_no;
            $applicant->passport_expiry_date = $this->parseDate($request->passport_expiry_date);
            $applicant->first_name = $request->first_name;
            $applicant->last_name = $request->last_name;
            $applicant->gender = $request->gender;
            $applicant->dob = $this->parseDate($request->dob);
            $applicant->country_phone_code = $request->country_phone_code;
            $applicant->mobile_number = $request->mobile_number;
            $applicant->email = $request->email;
            $applicant->marital_status = $request->marital_status;
            $applicant->number_of_children = $request->number_of_children;
            $applicant->address_line_one = $request->address_line_one;
            $applicant->address_line_two = $request->address_line_two;
            $applicant->country = $request->country;
            $applicant->state = $request->state;
            $applicant->city = $request->city;
            $applicant->pin_code = $request->pin_code;
            $applicant->Joining_availability = $request->Joining_availability;
            $applicant->reference = $request->reference;
            $applicant->terms_conditions = $request->terms_conditions;
            $applicant->data_retention_month = $request->select_months;
            $applicant->data_retention_year = $request->select_years;
            $applicant->NotiesPeriod = $request->notice_period;
            $applicant->SalaryExpectation = $request->expected_salary;
            $applicant->TimeZone = $timezone[0];

            // Resolve Applicant_Source to hiring_sources ID
            $sourceValue = $request->source;
            if (!empty($sourceValue)) {
                if (is_numeric($sourceValue)) {
                    $applicant->Applicant_Source = $sourceValue;
                } else {
                    // Source is a name (e.g. "Facebook", "Direct") - find or create
                    $defaultColours = ['Facebook' => '#1877F2', 'Instagram' => '#E4405F', 'LinkedIn' => '#0A66C2', 'Twitter' => '#1DA1F2', 'Indeed' => '#003A9B', 'Direct' => '#6c757d'];
                    $hiringSource = \App\Models\HiringSource::firstOrCreate(
                        ['resort_id' => $request->resort_id, 'source_name' => $sourceValue],
                        ['colour' => $defaultColours[$sourceValue] ?? '#' . substr(md5($sourceValue), 0, 6)]
                    );
                    $applicant->Applicant_Source = $hiringSource->id;
                }
            }

            $applicant->save(); // Save applicant data first to get ID



            // Define dynamic folder path

            $applicant_id = $applicant->id; // Get newly created applicant I
            $encoded_applicant_id = base64_encode($applicant_id);
            $resort = Resort::where('id', $request->resort_id)->first();
            $uniqueString = substr(md5(uniqid($applicant_id, true)), 0, 10);
            // $fileManagement = FilemangementSystem::where('Folder_Name',$encoded_applicant_id)->where('resort_id',$request->resort_id)->first();
           
            // if(!$fileManagement){
            //     $fileManagement = Common::createFolderByName($request->resort_id, $applicant_id, 'uncategorized');
            // }
            
            // if($fileManagement)
            // {
            //     $folderName = $fileManagement->Folder_Name;
            // }

            
            // Handle Passport Upload
            if ($request->hasFile('passport')) {
                $file = $request->file('passport');
               
            
                $aws= Common::ApplicantWiseStorefileaws($request->resort_id, $vacancy_id,$file);
                if (empty($aws['status'])) throw new \RuntimeException('Applicant upload failed');   // TA audit L7
                $applicant->passport_img = $aws['path']; // Save relative file path
            }

            // Handle Curriculum Vitae Upload
            if ($request->hasFile('curriculum_file')) {
                $file = $request->file('curriculum_file');
              
                $aws= Common::ApplicantWiseStorefileaws($request->resort_id, $vacancy_id,$file);
                if (empty($aws['status'])) throw new \RuntimeException('Applicant upload failed');   // TA audit L7
          
                $applicant->curriculum_vitae = $aws['path']; // Save relative file path
            }

            // Handle Passport Photo Upload
            if ($request->hasFile('profile_picture')) {
                $file = $request->file('profile_picture');
                $aws= Common::ApplicantWiseStorefileaws($request->resort_id, $vacancy_id,$file);
                if (empty($aws['status'])) throw new \RuntimeException('Applicant upload failed');   // TA audit L7
                $applicant->passport_photo = $aws['path']; // Save relative file path
            }

            // Handle Full-Length Photo Upload
            if ($request->hasFile('full_length_photo')) {
                $file = $request->file('full_length_photo');
                $aws= Common::ApplicantWiseStorefileaws($request->resort_id, $vacancy_id,$file);
                if (empty($aws['status'])) throw new \RuntimeException('Applicant upload failed');   // TA audit L7
                $applicant->full_length_photo = $aws['path']; // Save relative file path
            }

            // Handle Other Document Upload (multiple files)
            if ($request->hasFile('other_document')) {
                $otherDocPaths = [];
                foreach ($request->file('other_document') as $otherFile) {
                    $aws = Common::ApplicantWiseStorefileaws($request->resort_id, $vacancy_id, $otherFile);
                    if (!empty($aws['path'])) {
                        $otherDocPaths[] = $aws['path'];
                    }
                }
                if (!empty($otherDocPaths)) {
                    $applicant->other_document = json_encode($otherDocPaths);
                }
            }

            // Save updated file paths
            $applicant->save();

            // Handle work experience data
            $totalExperience = 0;
            $employmentStatus = 'Available';  // Default status is "Available"

            foreach ($request->job_title as $key => $job_data) {
                if (
                    !isset($request->employer_name[$key], $request->work_country_name[$key],
                        $request->work_city[$key], $request->total_experience[$key],
                        $request->work_start_date[$key], $request->job_description_work[$key])
                ) {
                    continue; // Skip if any required field is missing
                }

                $work_experience = new Work_experience_applicant_form();
                $work_experience->applicant_form_id = $applicant->id;
                $work_experience->job_title = $job_data;
                $work_experience->employer_name = $request->employer_name[$key];
                $work_experience->work_country_name = $request->work_country_name[$key];
                $work_experience->work_city = $request->work_city[$key];
                $work_experience->total_work_exp = $request->total_experience[$key]; // Ensure parsing if needed
                $work_experience->work_start_date = $this->parseDate($request->work_start_date[$key]);
                $work_experience->work_end_date = isset($request->work_end_date[$key]) && $request->work_end_date[$key]
                    ? $this->parseDate($request->work_end_date[$key])
                    : null;
                $work_experience->job_description_work = $request->job_description_work[$key];
                $work_experience->currently_working = $request->currently_working[$key] ?? 0;

                // Calculate total experience in months/years if numeric value is not given
                $totalExperience += (float)$request->total_experience[$key];

                if ($work_experience->currently_working == 1) {
                    $employmentStatus = 'Working'; // Set status if currently working
                }

                $work_experience->save();
            }
            // dd( $totalExperience , $employmentStatus);
            // Update total experience and employment status
            $applicant->Total_Experiance = $totalExperience;
            $applicant->employment_status = $employmentStatus;
            $applicant->save();

            // Handle education data
            foreach ($request->institute_name as $key => $education_data) {
                $education = new Education_applicant_form();
                $education->applicant_form_id = $applicant->id;
                $education->institute_name = $request->institute_name[$key];
                $education->educational_level = $request->educational_level[$key];
                $education->country_educational = $request->country_educational[$key];
                $education->city_educational = $request->city_educational[$key];
                $education->pass_out_year = $request->pass_out_year[$key] ?? null;
                $education->save();
            }

            // step 4 : Handle job assessment
            // dd($request->all() );
            foreach ($request->all() as $key => $value) 
            {

                if (str_starts_with($key, 'question_')) {
                    $questionId = str_replace('question_', '', $key);
                    $data = [
                        'applicant_form_id' => $applicant->id,
                        'question_id' => $questionId,
                        'question_type' => $request->get("question_type_$questionId") ?? null,
                    ];

                    try {
                        // Defensive handling of different input types
                        if (is_array($value)) {
                            $data['multiple_responses'] = json_encode($value);
                            $data['response'] = null;
                        } elseif (is_scalar($value)) {
                            $data['response'] = (string)$value;
                            $data['multiple_responses'] = null;
                        } else {
                            $data['response'] = null;
                            $data['multiple_responses'] = null;
                        }
                        Applicant_form_job_assessment::create($data);
                    } catch (\Exception $e) {
                        \Log::error('Job Assessment Creation Error', [
                            'data' => $data,
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                if (str_starts_with($key, 'tempVideoReference_')) {
                    $questionId = str_replace('tempVideoReference_', '', $key);
                    // $questionId = str_replace($questionId, '', 'video_questionid_');
                    // R11-L4: only a video THIS session uploaded, for this resort — the id used to be any row's.
                    $tempVideo = is_scalar($value) && in_array((int) $value, Session::get('applicant_temp_video_ids', []), true)
                        ? Temp_language_video_store::where('id', (int) $value)->where('resort_id', $request->resort_id)->first()
                        : null;
                    if ($tempVideo) {
                        $videoLanguage = $request->get("language_$key");
                        $sourcePath = null;

                        // The temp upload already sits in this vacancy's talent-acquisition folder (TalentAcquisitionFolder,
                        // keyed by the same session link) — keep that file. This used to re-upload "$file", i.e. whatever
                        // document the form handled last, so the applicant's video was never saved.
                        $awsResult = ['path' => $tempVideo->video];

                        if (!empty($awsResult['path'])) {
                            Applicant_form_job_assessment::create([
                                'applicant_form_id' => $applicant->id,
                                'question_id' => $request['video_questionid_'.$questionId],
                                'question_type' => 'video',
                                'video_language_test' => $videoLanguage,
                                'video_path' => $awsResult['path'],
                            ]);
                            // Delete the temporary video record after uploading
                            $tempVideo->delete();
                        } else {
                            \Log::error("AWS upload failed for video: $sourcePath");
                        }
                    }
                }
                // if (str_starts_with($key, 'tempVideoReference_')) {
                //     $questionId = str_replace('tempVideoReference_', '', $key);
                //     // $questionId = str_replace($questionId, '', 'video_questionid_');
                //     $tempVideo = Temp_language_video_store::find($value); // Use video ID from the request
                //     // dd($tempVideo);
                //     if ($tempVideo) {
                //         $videoLanguage = $request->get("language_$key");
                //         $extension = pathinfo($tempVideo->video, PATHINFO_EXTENSION);
                //         $fileName = "{$videoLanguage}_test_video.{$extension}";
                //         $sourcePath = public_path($tempVideo->video);
                //         // Ensure dynamic path is properly formatted
                //         $dynamic_path = rtrim($dynamic_path, '/');

                //         // File name (from source path)
                //         $fileName = basename($sourcePath); // Extracts "video_67528e1c23bca8.57595350.webm"

                //         // Destination file path
                //         $destinationPath = $dynamic_path . '/' . $fileName;
                //         // dd($destinationPath);
                //         try {
                //             // Ensure the destination folder exists
                //             if (!file_exists($dynamic_path)) {
                //                 if (!mkdir($dynamic_path, 0755, true) && !is_dir($dynamic_path)) {
                //                     throw new Exception("Failed to create directory: $dynamic_path");
                //                 }
                //             }

                //             // Move the file
                //             if (copy($sourcePath, $destinationPath)) {
                //                 \Log::info("File successfully moved to: $destinationPath");
                //                 // Save the record in your database (if necessary)
                //                 Applicant_form_job_assessment::create([
                //                     'applicant_form_id' => $applicant->id,
                //                     'question_id' => $request['video_questionid_'.$questionId],
                //                     'question_type' => 'video',
                //                     'video_language_test' => $videoLanguage,
                //                     'video_path' => "{$dynamic_path}/{$fileName}",
                //                 ]);
                //                 // Delete the temporary video record after moving
                //                 $tempVideo->delete();
                //             } else {
                //                 throw new Exception("Failed to copy the file from $sourcePath to $destinationPath");
                //             }
                //         } catch (Exception $e) {
                //             \Log::error("Error moving file: " . $e->getMessage());
                //             echo "Error: " . $e->getMessage();
                //         }
                //     }
                // }

                if (str_starts_with($key, 'video_file_')) {
                    $questionId = str_replace('tempVideoReference_', '', $key);
                    // R11-L4: same own-session + resort rule as tempVideoReference_ above.
                    $tempVideo = is_scalar($value) && in_array((int) $value, Session::get('applicant_temp_video_ids', []), true)
                        ? Temp_language_video_store::where('id', (int) $value)->where('resort_id', $request->resort_id)->first()
                        : null;
                    if ($tempVideo) {
                        $videoLanguage = $request->get("language_$key");
                        $file = $request->file($key);
                        $extension = pathinfo($tempVideo->video, PATHINFO_EXTENSION);
                        $fileName = "{$videoLanguage}_test_video.{$extension}";
                        $sourcePath = public_path(config('settings.Resort_Applicant') . '/' . $tempVideo->video);
                        
                        $awsResult = Common::AWSEmployeeFileUpload($request->resort_id, $sourcePath, $folderName);
                        if (!empty($awsResult['path'])) {
                            $res = Applicant_form_job_assessment::create([
                                'applicant_form_id' => $applicant->id,
                                'question_id' => $request['video_questionid_'.$questionId],
                                'question_type' => 'video',
                                'video_language_test' => $videoLanguage,
                                'video_path' => $awsResult['path'],
                            ]);
                            // Delete temporary record
                            $tempVideo->delete();
                        }
                    }
                }


                // if (str_starts_with($key, 'video_file_')) {
                //     $questionId = str_replace('tempVideoReference_', '', $key);
                //     $tempVideo = Temp_language_video_store::find($value); // Use video ID from the request
                //     if ($tempVideo) {
                //         $videoLanguage = $request->get("language_$key");
                //         $file = $request->file($key);
                //         $extension = pathinfo($tempVideo->video, PATHINFO_EXTENSION);
                //         $fileName = "{$videoLanguage}_test_video.{$extension}";
                //         $sourcePath = public_path(config('settings.Resort_Applicant') . '/' . $tempVideo->video);
                //         Common::uploadFile($sourcePath, $fileName, $dynamic_path);
                //         $res = Applicant_form_job_assessment::create([
                //             'applicant_form_id' => $applicant->id,
                //             'question_id' => $request['video_questionid_'.$questionId],
                //             'question_type' => 'video',
                //             'video_language_test' => $videoLanguage,
                //             'video_path' => "{$dynamic_path}/{$fileName}",
                //         ]);
                //         // Delete temporary record
                //         $tempVideo->delete();
                //     }
                // }
            }

            //step 5 :  Handle language proficiency data
            if ($request->has('select_level')) {

                foreach ($request->select_level as $key => $language) {
                    ApplicantLanguage::create([
                        'applicant_form_id' => $applicant->id,
                        'language' => array_key_exists($key, $request->preliminary_language) ? $request->preliminary_language[$key]:16,
                        'level' => $language ,
                    ]);
                }
            }

            // Create applicant status
            ApplicantWiseStatus::create([
                'Applicant_id' => $applicant->id,
                'As_ApprovedBy' => 0,
                'status' => 'Sortlisted By Wisdom AI',
            ]);

            // Notify HR — this endpoint is candidate-facing/unauthenticated
            // (no resort-admin session), so the type=7 "FreshVacancies"
            // pattern VacancyController uses doesn't fit: it reads
            // Auth::guard('resort-admin')->user() internally. type=10 is the
            // generic, session-free notification type (see
            // PaymentRequestController.php:1287-1298 for the same
            // getResortHrEmployeeIds + type=10 combo) — self-contained DB
            // insert + push, no session dependency. A new application never
            // triggered any notification before; this adds it.
            try {
                $hrIds = Common::getResortHrEmployeeIds($request->resort_id);
                $applicantName = trim($applicant->first_name . ' ' . $applicant->last_name);
                $title = 'New Job Application';
                $msg = $applicantName . ' applied for a job vacancy.';
                foreach ($hrIds as $hr_id) {
                    event(new ResortNotificationEvent(Common::nofitication(
                        $request->resort_id,
                        10,
                        $title,
                        $msg,
                        0,
                        $hr_id,
                        'Talent Acquisition'
                    )));
                }
            } catch (\Exception $e) {
                \Log::warning('Applicant notification failed: ' . $e->getMessage());
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Application submitted successfully!',
                'application_id' => $applicant->id,
            ]);
            } catch (\Throwable $e) {
                DB::rollBack();
                \Log::error('Job Assessment Error', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine()
                ]);
                // Public endpoint: no exception text in the response (it is in the log).
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Failed to submit application. Please try again.',
                ]);
            }
    }


    public function applicant_tempVideoloadfile(Request $request)
    {
    	$html = view('resorts.applicant_form.modal-content')->with(compact('request'))->render();
        return $html;
    }

    public function applicant_tempVideoStore(Request $request)
    {
        $request->validate([
            'video' => 'required|file|mimetypes:video/mp4,video/webm,video/ogg,video/quicktime|max:51200',
        ]);

        // Never trust resort_id/vacancy_id from the request (T-06) — an
        // anonymous caller could otherwise drop a video into any resort's
        // talent-acquisition storage. Resolve them from the same
        // session context showapplicantForm pinned after validating the
        // application link.
        $linkContext = Session::get('applicant_link');
        if (!$linkContext) {
            return response()->json(['message' => 'Your application link has expired or is invalid.'], 422);
        }

        try
        {
            $ipAddress = $request->ip();

            $status = Common::TalentAcquisitionFolder($linkContext['resort_id'], $linkContext['vacancy_id'], $request->file('video'));

            if($status == true)
            {
                $tempData = Temp_language_video_store::create([
                    'resort_id' => $linkContext['resort_id'],
                    'video' =>$status['path'],
                    'os' => '',
                    'ipAddress' => $ipAddress,
                ]);
                Session::push('applicant_temp_video_ids', $tempData->id);

                return response()->json([
                    'message' => 'Video uploaded successfully!',
                    'path' => $status['path'],
                    'video_id' => $tempData->id,
                ]);
            }
            else
            {
                return response()->json(['message' => 'Failed to create folder'], 500);
            }

            return response()->json(['message' => 'Failed to upload video'], 400);
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Validation failed:', $e->errors());
            return response()->json(['message' => 'Validation failed', 'errors' => $e->errors()], 422);
        }
    }

    public function applicant_tempVideoremove(Request $request)
    {
        $ownVideoIds = Session::get('applicant_temp_video_ids', []);
        $videoId = $request->input('video_id');

        if ($videoId) {
            // Remove one specific temp video — only if it's one this
            // session itself uploaded.
            if (!in_array((int) $videoId, $ownVideoIds, true)) {
                return response()->json(['message' => 'Video not found.'], 404);
            }
            Temp_language_video_store::where('id', $videoId)->delete();
            Session::put('applicant_temp_video_ids', array_values(array_diff($ownVideoIds, [(int) $videoId])));
        } elseif (!empty($ownVideoIds)) {
            // No id given (page-unload cleanup) — clear only this
            // session's own temp videos, never row #1 for every visitor.
            Temp_language_video_store::whereIn('id', $ownVideoIds)->delete();
            Session::forget('applicant_temp_video_ids');
        }

        return response()->json(['message' => 'Video removed.']);
    }

    /**
     * Parse date string from multiple possible formats to Y-m-d
     */
    private function parseDate($dateString)
    {
        if (!$dateString) return null;

        $formats = ['d/m/Y', 'd-m-Y', 'Y-m-d', 'm/d/Y'];
        foreach ($formats as $format) {
            try {
                return \Carbon\Carbon::createFromFormat($format, $dateString)->format('Y-m-d');
            } catch (\Exception $e) {
                continue;
            }
        }
        // Last resort fallback
        try {
            return \Carbon\Carbon::parse($dateString)->format('Y-m-d');
        } catch (\Exception $e) {
            return null;
        }
    }

}
