<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Incidents;
use App\Models\IncidentsWitness;
use Illuminate\Support\Facades\Auth;
use App\Helpers\Common;
use Validator;
use DB;
use App\Models\IncidentCategory;
use Illuminate\Support\Facades\File;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\IncidentsMeeting;
use App\Models\IncidentsEmployeeStatements;
use App\Models\IncidentCommitteeMember;
use App\Events\ResortNotificationEvent;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

if (!function_exists('parseIds')) {
    function parseIds($value): array
    {
        if (!$value) return [];

        if (is_array($value)) {
            return array_filter(array_map('intval', $value));
        }

        return array_filter(array_map('intval', explode(',', $value)));
    }
}

class IncidentController extends Controller
{
    protected $user;
    protected $resort_id;

    public function __construct()
    {

        if (Auth::guard('api')->check()) {
            $this->user             =   Auth::guard('api')->user();
            $this->resort_id        =   $this->user->resort_id;
        }
    }

    /**
     * Attachments are stored as [['Filename' => .., 'Child_id' => ..], ...]
     * (a file-management reference, not a raw path). Resolve each Child_id to
     * its stored path and sign a temporary URL, same pattern as the exit
     * clearance attachment viewer. Skips anything that fails to resolve.
     */
    private function resolveAttachmentUrls($items): array
    {
        $urls = [];
        foreach ((array) $items as $item) {
            $childId = is_array($item) ? ($item['Child_id'] ?? null) : $item;
            if (empty($childId)) {
                continue;
            }
            try {
                // GetApplicantAWSFile() never decrypts (its $isEncrypted check
                // is hardcoded false) — findings are uploaded with is_secure=true
                // (AES-256-CBC + .enc extension), so it served the raw ciphertext
                // as if it were the real PDF. GetAWSFile() checks is_secure and
                // actually decrypts before generating the link.
                $aws = Common::GetAWSFile($childId, $this->resort_id);
                if (!empty($aws['success'])) {
                    $urls[] = $aws['NewURLshow'];
                }
            } catch (\Throwable $e) {
                // Skip entries that fail to resolve rather than 500ing the whole request.
            }
        }
        return $urls;
    }

    /**
     * The mobile client sends multi-value id fields two different ways:
     * a JSON-encoded string (e.g. "[182]") or PHP bracket-array form fields
     * (witness_id[0]=177&witness_id[1]=180, which Laravel already parses into
     * a real array). json_decode() on the latter crashes with a TypeError, so
     * detect which shape arrived before decoding.
     */
    private function normalizeIdInput($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter($value, fn ($v) => $v !== null && $v !== ''));
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            return array_values(array_filter(explode(',', $value), fn ($v) => $v !== ''));
        }
        return [];
    }

    public function incidentDashboard()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try{
            $employee                                       = $this->user->GetEmployee;
            $emp_id                                         = $employee->id;
            $rank                                           = config('settings.Position_Rank');
            $current_rank                                   = $employee->rank ?? null;
            $available_rank                                 = $rank[$current_rank] ?? '';


            $incidentData                                   =   [];

            $baseQuery = Incidents::where("resort_id", $this->resort_id)->Where('created_by', $this->user->id);
            // ->where(function ($query) use ($emp_id) {
            //     $query->whereRaw("FIND_IN_SET(?, victims)", [$emp_id])
            //           ->orWhereRaw("FIND_IN_SET(?, involved_employees)", [$emp_id])
            //           ->orWhereIn('id', function ($subQuery) use ($emp_id) {
            //               $subQuery->select('incident_id')
            //                        ->from('incidents_witness')
            //                        ->where('witness_id', $emp_id);
            //           })
            //           ->orWhere('created_by', $this->user->id);
            // });
        
            $reportedIncidents              =   Incidents::where('resort_id', $this->resort_id)
                                                    ->where('created_by', $this->user->id)
                                                    ->where('status', 'Reported')
                                                    ->count();

            $acknowledgedIncidents          =   Incidents::where('resort_id', $this->resort_id)
                                                    ->where('created_by', $this->user->id)
                                                    ->where('status', 'Acknowledged')
                                                    ->count();

            $underInvestigationIncidents    =   Incidents::where('resort_id', $this->resort_id)
                                                    ->where('created_by', $this->user->id)
                                                    ->where('status', 'Investigation In Progress')
                                                    ->count();

            $resolvedIncidents              =   Incidents::where('resort_id', $this->resort_id)
                                                    ->where('created_by', $this->user->id)
                                                    ->where('status', 'Resolved')
                                                    ->count();

            $incidents = (clone $baseQuery)
            ->select(['id', 'incident_id', 'incident_name', 'incident_date', 'status'])
            ->orderBy("id","DESC")
            ->get();
        
            $formattedIncidents = $incidents->map(function($incident) {
                return [
                    'id' => $incident->id,
                    'incident_id' => $incident->incident_id,
                    'incident_name' => $incident->incident_name,
                    'incident_date' => date('d M Y', strtotime($incident->incident_date)),
                    'status' => $incident->status,
                ];                                     
            });
        

            $incidentData['total_reported']                 =   $reportedIncidents;
            $incidentData['total_acknowledged']             =   $acknowledgedIncidents;
            $incidentData['total_under_investigation']      =   $underInvestigationIncidents;
            $incidentData['total_resolved']                 =   $resolvedIncidents;
            $incidentData['incidents']                      =   $formattedIncidents;

            $response['status']                             =   true;
            $response['message']                            =   'Incidents ' . $available_rank . ' Dashboard';
            $response['incident_data']                      =   $incidentData;

            return response()->json($response);

        }catch(\Exception $e){
             \Log::emergency("File: " . $e->getFile());
             \Log::emergency("Line: " . $e->getLine());
             \Log::error($e->getMessage());
             return response()->json(['success' => false, 'message' => 'Server error'], 500);
         }
    }

    public function getPreventiveInsights($incidentId)
    {

        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try{
                $incidentId              =   base64_decode($incidentId);

                // IN-03: any employee in the resort could read another
                // employee's incident's preventive measures by guessing an
                // id — mirrors the reporter-only gate incidentDetails()
                // already applies (~485-487) rather than leaving this one
                // endpoint open to the whole resort.
                $incident               = Incidents::where("resort_id", $this->resort_id)
                                                    ->where('created_by', $this->user->id)
                                                    ->where('id', $incidentId)
                                                    ->select(['id', 'preventive_measures'])
                                                    ->first();

                if (!$incident) {
                return response()->json(['success' => false, 'message' => 'Incident not found.'], 200);
                }

                return response()->json([
                'success' => true,
                'message' => 'Insights fetched successfully',
                'preventive_insights' => $incident->preventive_measures
                ]);
        }
        catch(\Exception $e){
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getCategories()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try{
            // QA 18-M1: only this organization's categories.
            $categories   =  IncidentCategory::where('resort_id', $this->resort_id)->select(['id','category_name'])->get();

            return response()->json([
                'message'   => 'Incident categories recieved successfully',
                'data'      => $categories,
            ], 200);
        }catch(\Exception $e){
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::error($e->getMessage());
                return response()->json(['success' => false, 'message' => 'Server error'], 500);
            }
    }

    public function getSubCategories(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
      
        $validator = Validator::make($request->all(), [
            'category_id'                    => ['required', Rule::exists('incident_categories', 'id')->where('resort_id', $this->resort_id)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try{
            $categoryId = $request->category_id;

            $subcategories=IncidentCategory::join('incident_subcategories as is','incident_categories.id','=','is.category_id')
                                                ->where('is.resort_id',$this->resort_id)
                                                ->where('incident_categories.resort_id',$this->resort_id)
                                                ->where('is.category_id',$categoryId)                               
                                                ->select(['is.id','is.subcategory_name'])->get();

           if($subcategories->isEmpty()){
            return response()->json([
                'message' => 'No sub category found for given category',
                ], 200);     
            }else{
                return response()->json([
                    'message' => 'Incident subcategories recieved successfully',
                    'data' => $subcategories,
                    ], 200);
            }

        }catch(\Exception $e){
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::error($e->getMessage());
                return response()->json(['success' => false, 'message' => 'Server error'], 500);
            }
    }

    public function AddIncident(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $request->merge([
            'involved_emp_ids' => $this->normalizeIdInput($request->input('involved_emp_ids')),
            'victim_ids' => $this->normalizeIdInput($request->input('victim_ids')),
            'witness_id' => $this->normalizeIdInput($request->input('witness_id')),
        ]);

        $validator = Validator::make($request->all(), [
            'reporting_for_someone'         => 'required|in:Yes,No',
            'incident_name'                 => 'required|string',
            'victim_ids'                    => 'required_if:reporting_for_someone,Yes|array',
            // exists:employees,id only proves the row exists somewhere —
            // never that it belongs to the caller's resort. An employee
            // from any resort could be named as a victim/witness/involved
            // party on an incident.
            // QA 18-H6: working staff of this organization only; category and
            // sub-category must be this organization's and match each other;
            // the incident cannot be dated in the future.
            'victim_ids.*'                  => [Rule::exists('employees', 'id')->where('resort_id', $this->resort_id)->whereIn('status', ['Active', 'Onboarding'])],
            'date'                          => 'required|date_format:Y-m-d|before_or_equal:today',
            'time'                          => 'required|date_format:h:i A',
            'location'                      => 'nullable|string',
            'category_id'                   => ['required', Rule::exists('incident_categories', 'id')->where('resort_id', $this->resort_id)],
            'subcategory_id'                => ['required', Rule::exists('incident_subcategories', 'id')->where('resort_id', $this->resort_id)->where('category_id', (int) $request->input('category_id'))],
            'isWitness'                     => 'required|in:Yes,No',
            'witness_id'                    => 'required_if:isWitness,Yes|array',
            'witness_id.*'                  => [Rule::exists('employees', 'id')->where('resort_id', $this->resort_id)->whereIn('status', ['Active', 'Onboarding'])],
            'involved_emp_ids'              => 'required|array',
            'involved_emp_ids.*'            => [Rule::exists('employees', 'id')->where('resort_id', $this->resort_id)->whereIn('status', ['Active', 'Onboarding'])],
            'description'                   => 'nullable|string',
            'attatchements.*'               => 'nullable|file|mimes:jpeg,png,jpg,heic,heif,mp4,mov,doc,docx,pdf'
        ]);
            
         if ($validator->fails()) {
               return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        // QA 18-H6: today's date with a time later than now is still in the future.
        $reportedAt = \Carbon\Carbon::createFromFormat('Y-m-d h:i A', $request->date . ' ' . $request->time);
        if ($reportedAt && $reportedAt->isFuture()) {
            return response()->json(['success' => false, 'errors' => ['time' => ['The incident date and time cannot be in the future.']]], 400);
        }
       
        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;

        DB::beginTransaction();

        try{
            $data = $validator->validated();
            $incidentID = Common::generateIncidentID();
            $imagePaths = [];
            if ($request->hasFile('attatchements')) {

                foreach ($request->file('attatchements') as $file) {
                    $SubFolder="IncidentAttatchements";
                    $status =   Common::AWSEmployeeFileUpload($this->resort_id,$file, $employee->Emp_id,$SubFolder,true);
                    
                    if ($status['status'] == false) {
                        break;
                    } else {
                        if($status['status'] == true && isset($status['Chil_file_id']) && !empty($status['Chil_file_id'])) {
                            $filename = $file->getClientOriginalName();
                            $imagePaths[] = ['Filename' => $filename, 'Child_id' => $status['Chil_file_id']];
                        }
                    }
                }
            }
            
            // if ($request->hasFile('attatchements')) {
            //     $incident_doc_path                           =   config('settings.incident_attatchements');
            //     $dynamic_path                               =   $incident_doc_path . '/' . $incidentID;

            //     // Create the directory if it doesn't exist
            //     if (!Storage::exists($dynamic_path)) {
            //         Storage::makeDirectory($dynamic_path);
            //     }


            //     foreach ($request->file('attatchements') as $uploadedFile) {

            //         // Handle file upload if any attachments are provided
            //         $fileName = $uploadedFile->getClientOriginalName();
            //         Common::uploadFile($uploadedFile, $fileName, $dynamic_path);
            //         $file_path= $incident_doc_path . '/'. $incidentID. '/' . $fileName;
            //         $imagePaths[] = $file_path; 
            //     }
            // }

            if(!empty($request->victim_ids)){
                $victimIdsArray = $request->victim_ids;
                $victimIdsCommaSeparated = implode(',', $victimIdsArray); 
            }

            $empIdsArray = $request->involved_emp_ids;
            $empIdsCommaSeparated = implode(',', $empIdsArray); 

            $incident = Incidents::create([
                'resort_id'         => $this->resort_id,
                'incident_id'       => $incidentID,
                'reporter_id'       => $emp_id,
                'incident_name'     => $data['incident_name'],
                'victims'           => $victimIdsCommaSeparated ?? $emp_id,
                'incident_date'     => $data['date'],
                'incident_time'     => $data['time'],
                'location'          => $data['location'] ?? null,
                'category'          => $data['category_id'],
                'subcategory'       => $data['subcategory_id'],
                'isWitness'         => $data['isWitness'],
                'involved_employees'=> $empIdsCommaSeparated,
                'status'            => 'Reported', 
                'description'       => $data['description'] ?? null,
                'attachements'      => json_encode($imagePaths) ?? null,
            ]);
         
            if ($data['isWitness'] === 'Yes') {
                foreach($data['witness_id'] as $witness_id){
                    IncidentsWitness::create([
                        'incident_id' => $incident->id,
                        'witness_id'  =>   $witness_id,
                    ]);
                }
            }
    
            DB::commit();

            // Nothing told HR or the reporter's own manager a new incident had
            // come in — mirrors the notify pattern already used for statement
            // submissions further down this controller (provideStatement()).
            // Wrapped in its own try/catch and kept OUTSIDE the DB transaction
            // logic above: the incident is already committed at this point, so
            // a notification failure must never turn into a 500 that makes the
            // app think the whole submission failed.
            try {
                $notifyIds = array_values(array_unique(array_filter(array_merge(
                    Common::getResortHrEmployeeIds($this->resort_id),
                    [$employee->reporting_to]
                ))));
                $notifyIds = array_diff($notifyIds, [$emp_id]);

                if (!empty($notifyIds)) {
                    $submitterName = trim(($employee->resortAdmin->first_name ?? '') . ' ' . ($employee->resortAdmin->last_name ?? ''));
                    $title = 'New Incident Reported';
                    $msg = ($submitterName ?: 'An employee') . ' reported incident "' . $incident->incident_name . '" (#' . $incident->incident_id . ').';
                    $ModuleName = "Incident";

                    foreach ($notifyIds as $notifyId) {
                        event(new ResortNotificationEvent(Common::nofitication(
                            $this->resort_id,
                            10,
                            $title,
                            $msg,
                            0,
                            $notifyId,
                            $ModuleName
                        )));

                        Common::sendMobileNotification(
                            $this->resort_id,
                            2,
                            '',
                            '',
                            $title,
                            $msg,
                            $ModuleName,
                            [$notifyId],
                            $incident->id,
                            true,
                            'incident-notification'
                        );
                    }
                }
            } catch (\Exception $e) {
                \Log::error('AddIncident notification failed: ' . $e->getMessage());
            }

            return response()->json([
                'message' => 'Incident created successfully',
                'data' => $incident,
            ], 200);

        }catch(\Exception $e){
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function incidentDetails($incidentId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;

        try{
            $incidentId                                     =   base64_decode($incidentId);

            $incident = Incidents::where("resort_id", $this->resort_id)
                                    ->where('created_by',$this->user->id)
                                    ->where('id', $incidentId)
                                    ->first();

            if(empty($incident)){
                return response()->json([
                    'message' => 'No such incident found',
                ], 200);
            }

            // Was selecting only id/incident_id/incident_name/incident_date/
            // status/priority — incident_time, location, category,
            // subcategory, isWitness, description, attachements all exist on
            // this same row (see AddIncident) but were never selected, so
            // the mobile detail screen had nothing to display for them.
            $incidents =Incidents::with(['categoryName','subcategoryName'])
            ->where("resort_id", $this->resort_id)
            ->where('id',$incidentId)
            ->where('created_by',$this->user->id)
            ->select(['id','incident_id','incident_name','incident_date','incident_time','location','category','subcategory','status','priority','isWitness'])
            ->get()
            ->map(function ($item) {
                $item->category_name    = $item->categoryName->category_name ?? null;
                $item->subcategory_name = $item->subcategoryName->subcategory_name ?? null;
                unset($item->categoryName, $item->subcategoryName);
                return $item;
            });

            // description came back as a Collection-of-one (`[{"description":".."}]`)
            // instead of a plain string — that's the "formatting broken" complaint,
            // it's not actually a text-formatting bug, it's a wrong data shape.
            $summary = (string) ($incident->description ?? '');

            $victimIds    = parseIds($incident->victims);
            $involvedIds  = parseIds($incident->involved_employees);

            // Witnesses and Involved Employees were merged into one flat id
            // list with no role tag, then dumped under a single "participants"
            // key — that's the mislabeled "Participants" section. Query and
            // tag each group separately instead.
            $witnessIds = [];
            if ($incident->isWitness == 'Yes') {
                // Was ->first() — silently dropped every witness past the
                // first when an incident had more than one.
                $witnessIds = IncidentsWitness::where('incident_id', $incidentId)
                    ->pluck('witness_id')
                    ->toArray();
            }

            // No resort filter here compounded I1 above — once a
            // cross-resort id got into victims/involved_employees/witness_id
            // (fixed above), viewing the incident leaked that other
            // resort's employee's name/photo/position.
            $employeeDetailsFor = function (array $ids) {
                if (empty($ids)) return collect();
                return Employee::whereIn('employees.id', $ids)
                    ->where('employees.resort_id', $this->resort_id)
                    ->join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                    ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
                    ->select(['employees.id',
                                't1.first_name',
                                't1.last_name',
                                't2.code',
                                't2.position_title',
                                'employees.Admin_Parent_id as Parentid',
                            ])
                    ->get()
                    ->map(function ($item) {
                        $item->profile_picture = Common::getResortUserPicture($item->Parentid);
                        unset($item->Parentid);
                        return $item;
                    });
            };

            $incidentData['incidents']             =   $incidents;
            $incidentData['summary']               =   $summary;
            $incidentData['victims']                =   $employeeDetailsFor($victimIds);
            $incidentData['involved_employees']     =   $employeeDetailsFor($involvedIds);
            $incidentData['witnesses']              =   $employeeDetailsFor($witnessIds);

            $attachments = json_decode($incident->attachements, true);
            $incidentData['attachments']           =   !empty($attachments) ? $this->resolveAttachmentUrls($attachments) : [];

            $meeting=IncidentsMeeting::where('incident_id', $incidentId)->first();

            if ($meeting) {

                $meetings=IncidentsMeeting::join('incidents_investigation_meetings_participants as t1','t1.meeting_id','=','incidents_investigation_meetings.id')
                                            ->join('employees as e','e.id','=','t1.participant_id')
                                            ->where('incidents_investigation_meetings.incident_id',$incidentId)
                                            ->select(['incidents_investigation_meetings.id as meeting_id',
                                            'incidents_investigation_meetings.meeting_date',
                                            'incidents_investigation_meetings.meeting_time',
                                            'incidents_investigation_meetings.location',
                                            'incidents_investigation_meetings.meeting_type',
                                            'incidents_investigation_meetings.attachments',
                                            'e.Admin_Parent_id as Parentid',])
                                            ->get()
                                            ->groupBy('meeting_id')
                                            ->map(function ($group) {
                                                $first = $group->first();
                                        
                                                $meeting_attachments = json_decode($first->attachments, true);
                                                $meeting_attachmentUrls = !empty($meeting_attachments)
                                                    ? $this->resolveAttachmentUrls($meeting_attachments)
                                                    : [];

                                                return [
                                                    'id' => $first->meeting_id,
                                                    'meeting_date' => date('d M', strtotime($first->meeting_date)),
                                                    'meeting_time' => date('H:i', strtotime($first->meeting_time)),
                                                    'location' => $first->location,
                                                    'meeting_type' => $first->meeting_type,
                                                    'attachments' => $meeting_attachmentUrls,
                                                    'profile_pictures' => $group->pluck('Parentid')
                                                                                ->unique()
                                                                                ->map(fn($id) => Common::getResortUserPicture($id))
                                                                                ->values()
                                                ];
                                            })->values();

                    $incidentData['meetings']             =   $meetings;

                }

            return response()->json([
                'message' => 'Incident fetched successfully',
                'data'    => $incidentData,
            ], 200);

        }catch(\Exception $e){
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function incidentCalender(Request $request)
    {

        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'year'                    => 'date_format:Y', 
            'month'                   => 'date_format:m',   
            'filter'                  => 'in:weekly,monthly,daily',
            // QA 18-L4: this organization's categories only.
            'category_id'             => [Rule::exists('incident_categories', 'id')->where('resort_id', $this->resort_id)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
       
        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;
        $filter                                             =   request('filter');

        try{   
            $data               =           $validator->validated();

            $meetingsQuery      =       IncidentsMeeting::join('incidents', 'incidents.id', '=', 'incidents_investigation_meetings.incident_id');

            if ($request->filled('month') && $request->filled('year')) {
                $meetingsQuery->whereMonth('meeting_date', $data['month'])
                              ->whereYear('meeting_date', $data['year']);
            }

            if ($filter === 'daily') {
                $meetingsQuery->whereDate('meeting_date', now()->toDateString());
            } elseif ($filter === 'weekly') {
                $meetingsQuery->whereBetween('meeting_date', [now()->startOfWeek(), now()->endOfWeek()]);
            } elseif ($filter === 'monthly') {
                $meetingsQuery->whereMonth('meeting_date', now()->month)
                            ->whereYear('meeting_date', now()->year);
            }

            // Apply Participant or Creator Filter
            $meetingsQuery->where(function ($q) use ($emp_id) {
                $q->where('incidents_investigation_meetings.created_by', $this->user->id)
                ->orWhereIn('incidents_investigation_meetings.id', function ($sub) use ($emp_id) {
                    $sub->select('meeting_id')
                        ->from('incidents_investigation_meetings_participants')
                        ->where('participant_id', $emp_id);
                });
            });

            if ($request->filled('category_id')) {
                $meetingsQuery->where('incidents.category', $request->category_id);
            }

            // Fetch Data With Participants
            $meetings   =   $meetingsQuery
                            ->leftJoin('incidents_investigation_meetings_participants as t1', 't1.meeting_id', '=', 'incidents_investigation_meetings.id')
                            ->leftJoin('employees as e', 'e.id', '=', 't1.participant_id')
                            ->select([
                                'incidents_investigation_meetings.id as meeting_id',
                                'incidents_investigation_meetings.meeting_date',
                                'incidents_investigation_meetings.meeting_time',
                                'incidents_investigation_meetings.location',
                                'incidents_investigation_meetings.meeting_type',
                                'incidents_investigation_meetings.incident_id',
                                'incidents_investigation_meetings.created_by',
                                'incidents_investigation_meetings.attachments',
                                'e.Admin_Parent_id as Parentid',
                            ])
                            ->get()
                            ->groupBy('meeting_id')
                            ->map(function ($group) {
                                $first = $group->first();

                                $meeting_attachments = json_decode($first->attachments, true);
                                $meeting_attachmentUrls = !empty($meeting_attachments)
                                    ? $this->resolveAttachmentUrls($meeting_attachments)
                                    : [];

                                $status = 'scheduled';
                                if (strtotime($first->meeting_date) < strtotime(date('Y-m-d'))) {
                                    $status = 'overdue';
                                }

                                return [
                                    'id'                => $first->meeting_id,
                                    'meeting_date'      => date('d M', strtotime($first->meeting_date)),
                                    'meeting_time'      => date('H:i', strtotime($first->meeting_time)),
                                    'location'          => $first->location,
                                    'meeting_type'      => $first->meeting_type,
                                    'attachments'       => $meeting_attachmentUrls,
                                    'status'            => $status,
                                    'profile_pictures'  => $group->pluck('Parentid')->filter()->unique()
                                                                ->map(fn($id)   => Common::getResortUserPicture($id))
                                                                ->values()
                                                        ];
                            })
                            ->values(); 

            if($meetings->isEmpty()){
                return response()->json([
                    'status'   => false,
                    'message' => 'No meetings found',
                ], 200);
            }else{
                return response()->json([
                    'status'   => true,
                    'message'   => 'Incident meetings fetched successfully',
                    'data'      => $meetings,
                ], 200);
            }

        }catch(\Exception $e){
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * What an involved employee or witness fetches after receiving the
     * "please provide a statement" push (requestEmployeeStatements() ->
     * sendMobileNotification with request_id = incidents.id). Deliberately
     * NOT scoped to created_by like incidentDetails() — that endpoint is
     * for the person who logged the incident, this one is for someone the
     * incident was logged ABOUT, who has no relationship to created_by at
     * all. Mirrors provideStatement()'s own involved/witness authorization
     * check so "can I see this" and "can I submit for this" never drift
     * apart, and returns just enough context (what/when/where + category)
     * plus the caller's own existing statement, if any, so re-opening the
     * screen after a partial submit shows what was already sent instead of
     * a blank form.
     */
    /**
     * Shared "is this employee authorized on this incident, and how" check
     * for getStatementRequest() and provideStatement() — these two used to
     * carry independent copies of this logic and drifted apart (provideStatement
     * required incidents.isWitness = 'Yes', getStatementRequest didn't), so a
     * witness could be shown the statement form and then rejected on submit.
     * Route both through here so they can't diverge again.
     */
    private function resolveIncidentAuthorization($incident, $emp_id)
    {
        $witness = null;
        if ($incident->isWitness === 'Yes') {
            $witness = IncidentsWitness::where('incident_id', $incident->id)
                ->where('witness_id', $emp_id)
                ->first();
        }

        $involvedEmployeeIds = array_filter(explode(',', (string) $incident->involved_employees));
        $isInvolved = in_array((string) $emp_id, $involvedEmployeeIds, true);
        $isWitness  = (bool) $witness;

        return [$isInvolved, $isWitness, $witness];
    }

    public function getStatementRequest($incidentId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user     = Auth::guard('api')->user();
        $employee = $user->GetEmployee;
        $emp_id   = $employee->id;

        try {
            $incidentId = base64_decode($incidentId, true) ?: $incidentId;

            $incident = Incidents::with(['categoryName', 'subcategoryName'])
                ->where('resort_id', $this->resort_id)
                ->where('id', $incidentId)
                ->first();

            if (!$incident) {
                return response()->json(['success' => false, 'message' => 'No such incident found'], 200);
            }

            [$isInvolved, $isWitness, $witness] = $this->resolveIncidentAuthorization($incident, $emp_id);

            if (!$isInvolved && !$isWitness) {
                return response()->json(['success' => false, 'message' => 'You are not authorized to view this incident.'], 200);
            }

            $existingStatement = null;
            $alreadySubmitted  = false;
            if ($isInvolved) {
                $row = IncidentsEmployeeStatements::where('incident_id', $incident->id)
                    ->where('employee_id', $emp_id)
                    ->orderByDesc('id')
                    ->first();
                if ($row) {
                    $existingStatement = $row->statement;
                    $alreadySubmitted  = $row->status === 'submitted';
                }
            } elseif ($isWitness) {
                $existingStatement = $witness->witness_statements;
                $alreadySubmitted  = !empty($witness->witness_statements);
            }

            $attachments = json_decode($incident->attachements, true);

            return response()->json([
                'success' => true,
                'message' => 'Incident statement request fetched successfully',
                'data' => [
                    'incident' => [
                        'id'              => $incident->id,
                        'incident_id'     => $incident->incident_id,
                        'incident_name'   => $incident->incident_name,
                        'incident_date'   => $incident->incident_date ? date('d M Y', strtotime($incident->incident_date)) : null,
                        'incident_time'   => $incident->incident_time,
                        'location'        => $incident->location,
                        'category_name'   => optional($incident->categoryName)->category_name,
                        'subcategory_name'=> optional($incident->subcategoryName)->subcategory_name,
                        'description'     => (string) ($incident->description ?? ''),
                        'attachments'     => !empty($attachments) ? $this->resolveAttachmentUrls($attachments) : [],
                    ],
                    'your_role'          => $isWitness ? 'witness' : 'involved_employee',
                    'existing_statement' => $existingStatement,
                    'already_submitted'  => $alreadySubmitted,
                    'can_submit'         => !$alreadySubmitted,
                ],
            ], 200);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * GET incident/my-statements — the "employee statement dashboard/history"
     * the mobile app has nowhere to fetch from yet. Every incident the
     * employee is involved in or a witness for, one row each, with status
     * derived the same way getStatementRequest() derives already_submitted
     * (there's no separate "pending request" row — a statement only exists
     * once submitted, per docs/mobile-incident-statement.md).
     */
    public function myStatements()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $emp_id = $this->user->GetEmployee->id;

        try {
            $involvedIncidents = Incidents::with(['categoryName', 'subcategoryName'])
                ->where('resort_id', $this->resort_id)
                ->where(function ($q) use ($emp_id) {
                    $q->whereRaw("FIND_IN_SET(?, involved_employees)", [$emp_id]);
                })
                ->get()
                ->map(function ($incident) use ($emp_id) {
                    $statement = IncidentsEmployeeStatements::where('incident_id', $incident->id)
                        ->where('employee_id', $emp_id)
                        ->orderByDesc('id')
                        ->first();
                    return $this->formatMyStatementRow($incident, 'involved_employee', $statement->statement ?? null, $statement ? $statement->status === 'submitted' : false, $statement->document_path ?? null);
                });

            $witnessIncidentIds = IncidentsWitness::where('witness_id', $emp_id)->pluck('incident_id');
            $witnessIncidents = Incidents::with(['categoryName', 'subcategoryName'])
                ->where('resort_id', $this->resort_id)
                ->whereIn('id', $witnessIncidentIds)
                ->get()
                ->map(function ($incident) use ($emp_id) {
                    $witness = IncidentsWitness::where('incident_id', $incident->id)->where('witness_id', $emp_id)->first();
                    $stmt = $witness->witness_statements ?? null;
                    return $this->formatMyStatementRow($incident, 'witness', $stmt, !empty($stmt), $witness->witness_statement_file ?? null);
                });

            // ->map() on an Eloquent query result keeps the Eloquent
            // Collection class even though every item is now the plain
            // array formatMyStatementRow() returns — Eloquent Collection's
            // own merge() assumes Model items and calls ->getKey() on
            // each, which crashes on a plain array. ->toBase() drops back
            // to a plain Collection first, where merge()/unique() work on
            // arrays fine.
            $all = $involvedIncidents->toBase()->merge($witnessIncidents->toBase())
                ->unique('id')
                ->sortByDesc('id')
                ->values();

            return response()->json([
                'success' => true,
                'message' => 'Employee statement history fetched successfully',
                'data' => [
                    'pending_count'   => $all->where('status', 'pending')->count(),
                    'submitted_count' => $all->where('status', 'submitted')->count(),
                    'statements'      => $all,
                ],
            ], 200);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    private function formatMyStatementRow($incident, $role, $statementText, $submitted, $documentPathJson = null)
    {
        // document_path / witness_statement_file are stored as a JSON array
        // of StorageHelper-relative paths (see provideStatement()) — never
        // read back here before, so the mobile statement history had
        // nowhere to show what was attached even though the file itself
        // was saved correctly.
        $paths = json_decode($documentPathJson ?? '', true) ?: [];
        $attachments = collect($paths)->filter()->map(function ($path) {
            return [
                'file_name' => basename($path),
                'url'       => \App\Helpers\StorageHelper::temporaryUrl($path),
            ];
        })->values();

        return [
            'id'            => $incident->id,
            'incident_id'   => $incident->incident_id,
            'incident_name' => $incident->incident_name,
            'incident_date' => $incident->incident_date ? date('d M Y', strtotime($incident->incident_date)) : null,
            'category_name' => optional($incident->categoryName)->category_name,
            'your_role'     => $role,
            'status'        => $submitted ? 'submitted' : 'pending',
            'statement'     => $statementText,
            'attachments'   => $attachments,
        ];
    }

    public function provideStatement(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            // QA 18-L2: another organization's incident id is a 400, not a 500.
            'incident_id'                  => ['required', Rule::exists('incidents', 'id')->where('resort_id', $this->resort_id)],
            'statement'                    => 'required',
            // Voice-recording submission (per the mobile statement form) —
            // was image/video/document mimes only, no audio at all, so any
            // recorded statement attachment failed validation outright.
            'attatchements.*'              => 'file|mimes:jpeg,png,jpg,heic,heif,mp4,mov,doc,docx,pdf,mp3,m4a,wav,aac,ogg'
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;

        try{
            $data               =           $validator->validated();

            $incident           =       Incidents::where("resort_id", $this->resort_id)
                                                    ->where('id',$data['incident_id'])
                                                    ->select(['id','incident_name','incident_date','involved_employees','incident_id','assigned_to','isWitness','status'])
                                                    ->first();

            [$isInvolved, $isWitness, $witness] = $this->resolveIncidentAuthorization($incident, $emp_id);

            if (!$isInvolved && !$isWitness) {
                return response()->json(['success' => false, 'message' => 'You are not authorized to submit a statement for this incident.'], 200);
            }

            // QA 18-H3 (rule 5): one signed statement per person, locked once
            // submitted, nothing accepted after the case is approved/closed.
            if (in_array($incident->status, Incidents::LOCKED_STATUSES, true)) {
                return response()->json(['success' => false, 'message' => 'This incident is closed; statements can no longer be submitted.'], 422);
            }
            if ($isInvolved && IncidentsEmployeeStatements::where('incident_id', $incident->id)->where('employee_id', $emp_id)->exists()) {
                $isInvolved = false;
            }
            if ($isWitness && trim((string) $witness->witness_statements) !== '') {
                $isWitness = false;
            }
            if (!$isInvolved && !$isWitness) {
                return response()->json(['success' => false, 'message' => 'You have already submitted your statement for this incident.'], 422);
            }

            $admin = $employee->Admin_Parent_id ? ResortAdmin::find($employee->Admin_Parent_id) : null;
            if (!$admin || empty($admin->signature_img)) {
                return response()->json(['success' => false, 'message' => 'Authorized signature is missing. Please upload it first from your profile page.'], 422);
            }

              $imagePaths = [];

                // Was public_path()/mkdir()/Common::uploadFile() — a raw
                // filesystem write that never touches the configured
                // storage disk, same root cause as the accommodation
                // maintenance-request attachments (never viewable once
                // STORAGE_DRIVER=wasabi, prod's setting).
                if ($request->hasFile('attatchements')) {
                    $incident_doc_path  = config('settings.incident_statements');
                    $absolute_path      =  $incident_doc_path . '/' . $incident->incident_id . '/' . $emp_id;

                        foreach ($request->file('attatchements') as $uploadedFile) {
                            $fileName = $uploadedFile->getClientOriginalName();
                            $file_path = $absolute_path . '/' . $fileName;
                            \App\Helpers\StorageHelper::put($file_path, file_get_contents($uploadedFile->getRealPath()));
                            $imagePaths[]   = $file_path;
                        }
                }

                if ($isWitness) {
                    // Frozen HERE, at the moment the witness statement is
                    // submitted — never re-derived later from the live
                    // ResortAdmin.signature_img.
                    $witnessSignature       =   Common::snapshotSignature(
                        $employee->Admin_Parent_id,
                        'incident-witness-statement',
                        $data['incident_id'] . '-' . $emp_id
                    );

                    $witness_statement      =   IncidentsWitness::where('id', $witness->id)
                                                                    ->update([
                                                                        'witness_statements'      => $data['statement'],
                                                                        'witness_statement_file'  =>  json_encode($imagePaths),
                                                                        'witness_status'          => 'Acknowledged',
                                                                        'witness_signature_img'   => $witnessSignature['signature_img'] ?? null,
                                                                        'witness_signature_name'  => $witnessSignature['name'] ?? null,
                                                                        'witness_signed_at'       => $witnessSignature['timestamp'] ?? null,
                                                                    ]);

                        $incidentData['witness_statement']             =   'Witness statement given successfully';
                 }

            if($isInvolved){
                $employeeSignature      =   Common::snapshotSignature(
                    $employee->Admin_Parent_id,
                    'incident-employee-statement',
                    $data['incident_id'] . '-' . $emp_id
                );

                $employee_statement     =       IncidentsEmployeeStatements::create([
                    'incident_id'       =>$data['incident_id'],
                    'employee_id'       =>$emp_id,
                    'statement'         => $data['statement'],
                    'document_path'     =>  json_encode($imagePaths),
                    'status'            =>'submitted',
                    'signature_img'     => $employeeSignature['signature_img'] ?? null,
                    'signature_name'    => $employeeSignature['name'] ?? null,
                    'signed_at'         => $employeeSignature['timestamp'] ?? null,
                ]);
                $incidentData['employee_statement']             =   'Employee statement given successfully';
             }
             
            $formattedIncident = [
                'id' => $incident->id,
                'incident_name' => $incident->incident_name,
                'incident_date' => date('d M Y', strtotime($incident->incident_date)),  
            ];

            $incidentData['incident']                       =   $formattedIncident;

            // Notify the committee members assigned to this incident that a
            // statement has come in — mirrors the notify-on-request flow in
            // Resorts\Incident\IncidentController::requestStatement(), just
            // the other direction (submission instead of request). Nothing
            // told them a mobile-submitted statement had arrived before this.
            $assignedCommitteeIds = json_decode($incident->assigned_to ?? '[]', true) ?: [];
            if (!empty($assignedCommitteeIds)) {
                $committeeMembers = IncidentCommitteeMember::whereIn('commitee_id', $assignedCommitteeIds)
                    ->get()
                    ->unique('member_id')
                    ->values();

                $submitterName = trim(($employee->resortAdmin->first_name ?? '') . ' ' . ($employee->resortAdmin->last_name ?? ''));
                $title = 'Incident Statement Submitted';
                $msg = ($submitterName ?: 'An employee') . ' submitted a statement for incident #' . $incident->incident_id . '.';
                $ModuleName = "Incident";

                foreach ($committeeMembers as $member) {
                    event(new ResortNotificationEvent(Common::nofitication(
                        $this->resort_id,
                        10,
                        $title,
                        $msg,
                        0,
                        $member->member_id,
                        $ModuleName
                    )));

                    Common::sendMobileNotification(
                        $this->resort_id,
                        2,
                        '',
                        '',
                        $title,
                        $msg,
                        $ModuleName,
                        [$member->member_id],
                        $incident->id,
                        true,
                        'incident-notification'
                    );
                }
            }

            $response['status']                             =   true;
            $response['message']                            =   'Your statement for incident #'. $incident->incident_id .' has been successfully submitted';
            $response['incident_data']                      =   $incidentData;

            return response()->json($response);
        }catch(\Exception $e){
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
}
