<?php
namespace App\Http\Controllers\Resorts\Support;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Mail;
use App\Mail\SupportEmail;
use App\Mail\SupportReplyEmail;
use App\Models\SupportCategory;
use App\Models\Support;
use App\Models\SupportMessages;
use App\Models\Resort;
use App\Models\Settings;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use Config;
use Auth;
use DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule; 
class SupportController extends Controller
{
    public $resort;
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    public function index(Request $request)
    {
        
        $resort = Resort::findOrFail( $this->resort->resort_id);
        $supportPreferences = explode(",",$resort->support_preference);

        $page_title ="Support List";
        $categories = SupportCategory::where('status','active')->get();
        return view('resorts.support.index',compact('page_title','categories','supportPreferences'));
    }

    public function getSupportData(Request $request)
    {
        $loggedInEmployee = $this->resort->getEmployee;
        if (!$loggedInEmployee) {
            abort(403, "Access Denied");
        }

        // SLA & Business hours logic
        $currentDay = now()->format('l');
        $currentTime = now()->format('H:i:s');
        $resort = Resort::findOrFail($this->resort->resort_id);
        $is24x7 = $resort->Support_SLA === '24/7 support';

        $isWithinBusinessHours = $is24x7;
        if (!$is24x7) {
            $businessHour = $resort->businessHours->firstWhere('day_of_week', $currentDay);
            if ($businessHour) {
                $isWithinBusinessHours = $currentTime >= $businessHour->start_time && $currentTime <= $businessHour->end_time;
            }
        }

        $settings = Settings::first();
        $supportEmail = $settings->support_email;

        $rank = config('settings.Position_Rank');
        $current_rank = $loggedInEmployee->rank ?? null;
        $available_rank = $rank[$current_rank] ?? '';
        $isHR = ($available_rank === "HR");

        // Define sortable columns (DataTables index => DB column)
        $columns = [
            0 => 'ticketID',
            1 => null, // employee_name is not sortable
            2 => 'support_categories.name',
            3 => 'subject',
            4 => 'created_at',
            5 => 'status',
        ];

        // Build query — always scope by resort so HR users don't accidentally
        // see other tenants' tickets.
        $query = Support::with(['support_category', 'createdBy'])
            ->where('resort_id', $this->resort->resort_id);

        if (!$isHR) {
            // Support::boot() writes created_by = Auth::guard('resort-admin')->user()->id
            // (the resort_admins row id), NOT the employee id. Filter against the
            // logged-in resort_admin id to actually find the user's own tickets.
            $query->where('created_by', $this->resort->id);
        }

        // Apply filters
        if ($request->filled('searchTerm')) {
            $query->where(function ($q) use ($request) {
                $q->where('subject', 'like', '%' . $request->searchTerm . '%')
                ->orWhereHas('support_category', function ($q2) use ($request) {
                    $q2->where('name', 'like', '%' . $request->searchTerm . '%');
                });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->date);
        }

        // Handle ordering
        $orderColumnIndex = $request->input('order.0.column');
        $orderDirection = $request->input('order.0.dir', 'desc');

        if (isset($columns[$orderColumnIndex]) && $columns[$orderColumnIndex] !== null) {
            $orderColumn = $columns[$orderColumnIndex];

            if ($orderColumn === 'support_categories.name') {
                $query->leftJoin('support_categories', 'support_categories.id', '=', 'support_tickets.category_id')
                    ->select('support_tickets.*', 'support_categories.name as category_name');
            }

            $query->orderBy($orderColumn, $orderDirection);
        } else {
            // Default order
            $query->orderBy('created_at', 'desc');
        }

        return datatables()->of($query)
            ->editColumn('ticketID', fn($support) => $support->ticketID ?? 'N/A')

            ->addColumn('employee_name', function ($support) {
                $image = Common::getResortUserPicture($support->createdBy->id);
                $name = optional($support->createdBy)->first_name
                    ? ucwords($support->createdBy->first_name . ' ' . $support->createdBy->last_name)
                    : 'N/A';
                return '<div class="tableUser-block">
                            <div class="img-circle"><img src="'.$image.'" alt="user"></div>
                            <span class="userApplicants-btn">'.e($name).'</span>
                        </div>';
            })

            ->editColumn('category', fn($support) => $support->support_category->name ?? ($support->category_name ?? 'N/A'))

            ->editColumn('subject', fn($support) => $support->subject)

            ->editColumn('created_at', fn($support) => \Carbon\Carbon::parse($support->created_at)->format('d M Y'))

            ->editColumn('status', function ($support) {
                $statusClasses = [
                    'New' => 'badge-themeSuccess',
                    'On Hold' => 'badge-warning',
                    'In Progress' => 'badge-info',
                    'Close' => 'badge-danger'
                ];
                $class = $statusClasses[$support->status] ?? 'badge-secondary';
                return '<span class="badge ' . $class . '">' . $support->status . '</span>';
            })

            ->addColumn('action', function ($support) use ($supportEmail, $isWithinBusinessHours) {
                if (!$isWithinBusinessHours) {
                    return '<span class="badge badge-warning">Support available during business hours</span>';
                }

                // Support preference UI hidden — show all available actions
                // regardless of the per-ticket preference. (Original gated
                // behaviour kept commented below for restoration.)
                $email_url = route('resort.email.replypage', base64_encode($support->id));
                $view_url  = route('resort.supports.view',   base64_encode($support->id));
                $chat_url  = route('support.chat.system',    base64_encode($support->id));

                $buttons = '';
                if (!empty($supportEmail)) {
                    $buttons .= '<a href="'.$email_url.'" title="Reply via Email" class="btn-lg-icon icon-bg-yellow mx-1 reply-email">
                                    <i class="fas fa-envelope"></i>
                                </a>';
                }
                $buttons .= '<a href="'.$chat_url.'" title="Open Chat" class="btn-lg-icon icon-bg-blue mx-1">
                                <i class="fas fa-comments"></i>
                            </a>';
                $buttons .= '<a href="'.$view_url.'" title="View Ticket" class="btn-lg-icon icon-bg-skyblue">
                                <i class="fas fa-eye"></i>
                            </a>';

                /*
                if ($support->support_preference == "LiveChat") {
                    $buttons .= '<a href="'.$chat_url.'" title="Open Chat" class="btn-lg-icon icon-bg-blue mx-1"><i class="fas fa-comments"></i></a>';
                }
                if ($support->support_preference == "Email" && !empty($supportEmail)) {
                    $buttons .= '<a href="'.$email_url.'" title="Reply via Email" class="btn-lg-icon icon-bg-yellow mx-1 reply-email"><i class="fas fa-envelope"></i></a>';
                    $buttons .= '<a href="'.$view_url.'" class="btn-lg-icon icon-bg-skyblue"><img src="'.asset('resorts_assets/images/eye.svg').'" alt="icon"></a>';
                }
                */

                return $buttons;
            })

            ->rawColumns(['employee_name', 'status', 'action'])
            ->make(true);
    }

    public function store(Request $request)
    {
        $currentDay = now()->format('l');
        $currentTime = now()->format('H:i:s');
        $resort = Resort::findOrFail($this->resort->resort_id);
        $supportPreferences = explode(",", $resort->support_preference);
        $is24x7 = $resort->Support_SLA === '24/7 support';
        
        $businessHour = optional($resort->businessHours->firstWhere('day_of_week', $currentDay));
        $isWithinBusinessHours = $is24x7 
        ? true 
        : ($businessHour 
            ? ($currentTime >= $businessHour->start_time && $currentTime <= $businessHour->end_time) 
            : false);
        if (!$isWithinBusinessHours) {
            return response()->json(['success' => false, 'message' => 'Support available during business hours.'], 403);
        }
       
        $validator = Validator::make($request->all(), [
            'category' => [
                'required',
            ],
            'subject' => [
                'required',
                'string',
                'max:255',
            ],
            'description' => [
                'max:255',
                'string',
            ],
            'attachments.*' => [
                'nullable',
                'file',
                'mimes:jpg,jpeg,png,gif,webp,heic,heif,pdf',
                'max:51200', // 50MB max size
            ],
        ], [
            'category.required' => 'Please  Select Category.',
            'subject.required' => 'Please Enter subject.',
            'description.max' => 'The description  must not exceed 255 characters.',
            'attachments.in' => 'Please select file as jpg,jpeg,png,gif,webp,heic,heif,pdf".',
        ]);

        
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }


        $employee = $this->resort->getEmployee;
        
        if (!$employee) 
        {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 404);
        }
        // $encoded_employee_id = base64_encode($employee->id);
        // $baseUploadPath = config('settings.support_ticket_attachments'); 
        // $uploadPath = $baseUploadPath . '/' . $encoded_employee_id . '/';
        // if (!file_exists(public_path($uploadPath))) {
        //     mkdir(public_path($uploadPath), 0755, true);
        // }
        // $uploadedFiles = [];
       
        do {
            $ticketId = 'TKT-' . strtoupper(Str::random(8)); // Example: TKT-A1B2C3D4
        } 
        while (Support::where('ticketID', $ticketId)->exists());
        // Store support ticket

        $ticket = Support::create([
            'resort_id' => $this->resort->resort_id,
            'ticketID' => $ticketId,
            // Support preference field hidden from the form per request — keep
            // the column write commented so it can be re-enabled later.
            // 'support_preference' => $request->supportPreference,
            'category_id' => $request->category,
            'subject' => $request->subject,
            'description' => $request->description,
            // Opt-in only: the chat can hold confidential HR data and the ticket is read by the vendor's support console.
            'ai_transcript' => $request->boolean('share_ai_chat') ? $this->wisdomTranscript($employee, $resort) : null,
            'status' => 'New',
        ]);

        $uploadedFiles=[];
        if($ticket)
        {
            if ($request->hasFile('attachments')) 
            {
                foreach ($request->file('attachments') as $file) 
                {
                    $status =   Common::AWSEmployeeFileUpload($this->resort->resort_id, $file, $employee->Emp_id, null, true);
                  
                    if ($status['status'] == false) 
                    {
                        break;
                    }
                    else
                    {
                        if($status['status'] == true && isset($status['Chil_file_id']) && !empty($status['Chil_file_id']))
                        {

                            $filename = $file->getClientOriginalName();
                            $uploadedFiles[] = ['Filename' => $filename, 'Child_id' => $status['Chil_file_id']];
                        }
                       

                    }
                }

            }
      
            if(!empty($uploadedFiles))
            {
                $newticket = Support::findOrFail($ticket->id);
                $newticket->attachments = json_encode($uploadedFiles);
                $newticket->save();
            }

        }

        if($request->supportPreference == "Email")
        {
            SupportMessages::create([
                'ticket_id' => $ticket->id,
                'sender' => 'employee',
                'sender_id' => $employee->id,
                'message' => $request->description,
                'attachments' => count($uploadedFiles) > 0 ? json_encode($uploadedFiles) : null,
            ]);
    
            // Send Email Notification if enabled
            $settings = Settings::first();

            $supportEmail = $settings->support_email;
            
            Mail::to($supportEmail)->send(new SupportEmail($ticket, $resort));
        }

        // No dedicated "Support" department exists in this codebase (grepped
        // ResortDepartment aliases) — fall back to HR as the reasonable
        // handler of record so a non-Email-preference ticket isn't silent.
        try {
            Common::notifyEmployees(
                $this->resort->resort_id,
                Common::getResortHrEmployeeIds($this->resort->resort_id),
                'New Support Ticket',
                'A new support ticket (' . $ticket->ticketID . ') has been submitted: ' . $ticket->subject,
                'Support',
                $ticket->id
            );
        } catch (\Exception $e) {
            \Log::warning('Support ticket notification failed: ' . $e->getMessage());
        }

        // Wave C 2b: queued triage suggestion; handoff summary when the user shared their Wisdom chat (opt-in).
        \App\Services\Support\TicketAi::queueTriage('support', (int) $ticket->id);
        \App\Services\Support\TicketAi::attachHandoff('support', (int) $ticket->id);

        return response()->json(['success' => true, 'message' => 'Ticket submitted successfully!', 'data' => $ticket]);
    }

    /**
     * People AI sprint 3: the user's earlier Wisdom AI chat this session (WisdomChatController::SESSION_KEY; role and
     * text only, never the lookups) plus who they are, kept on the ticket so support never asks them to repeat it.
     */
    private function wisdomTranscript($employee, Resort $resort): ?string
    {
        $history = session(\App\Http\Controllers\Resorts\WisdomChatController::SESSION_KEY, []);
        if (empty($history)) {
            return null;
        }
        $role = implode(', ', array_filter([
            optional($employee->position)->position_title,
            config('settings.Position_Rank')[$employee->rank ?? ''] ?? null,
            optional($employee->department)->name,
        ]));
        $lines = ['Role: ' . ($role ?: '-'), 'Resort: ' . $resort->resort_name, ''];
        foreach ($history as $turn) {
            $lines[] = (($turn['role'] ?? '') === 'assistant' ? 'Wisdom AI: ' : 'User: ') . trim((string) ($turn['content'] ?? ''));
        }
        return mb_substr(implode("\n", $lines), 0, 60000);
    }

    public function view($ticketId){
        $resort = Resort::findOrFail( $this->resort->resort_id);
        $loggedInEmployee = $this->resort->getEmployee->id;
        $page_title ="Support Email View";
        $support = Support::where('id', base64_decode($ticketId))->visibleTo($this->resort)->firstOrFail();
        $supportEmails = SupportMessages::where('ticket_id',base64_decode($ticketId))->get();
        return view('resorts.support.email-ticket',compact('page_title','support','supportEmails','loggedInEmployee'));
    }

    public function replyEMail($ticketId){
        $ticketId = base64_decode($ticketId);
        $resort = Resort::findOrFail($this->resort->resort_id);
        // Guard: resort-admin users without a linked Employee record would
        // otherwise hit "property on null" before the page can render.
        $loggedInEmployee = optional($this->resort->getEmployee)->id ?? 0;
        $page_title = 'Support Email View';
        $support = Support::where('id', $ticketId)->visibleTo($this->resort)->firstOrFail();
        // Resort user opened the email-reply page → mark every admin-sent
        // message for this ticket as read so the resort-side bell stops
        // showing the unread count.
        SupportMessages::where('ticket_id', $ticketId)
            ->where('sender', 'admin')
            ->where('is_read', 0)
            ->update(['is_read' => 1]);
        $supportEmails = SupportMessages::where('ticket_id', $ticketId)->get();
        $settings = Settings::first();
        $supportEmail = optional($settings)->support_email ?? '';
        return view('resorts.support.email-reply', compact('page_title','support','supportEmails','loggedInEmployee','ticketId','supportEmail'));
    }

    public function sendReply(Request $request)
    {
        $request->validate([
            'ticket_id'      => ['required', 'integer'],
            'subject'        => 'required|string|max:255',
            'message'        => 'required|string',
            // Loosened from `mimes:pdf,xlsx|max:2048` — users routinely
            // attach screenshots / docs / spreadsheets / videos when
            // explaining a problem, so allow common file types up to 25 MB.
            // Type-restricted (no .php/.html/.svg/etc) to close an upload ->
            // web-root code-execution / stored-XSS path (S3-02).
            'attachments.*'  => 'nullable|file|max:25600|mimes:jpg,jpeg,png,gif,webp,heic,heif,pdf,doc,docx,xls,xlsx,csv,txt,mp4,mov',
        ]);

        $ticket = Support::where('id', $request->ticket_id)->visibleTo($this->resort)->firstOrFail();
        $resort = Resort::findOrFail($ticket->resort_id);

        $uploadedFiles = [];
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                // Random per-file path (not the guessable time()+original-name
                // scheme) through StorageHelper, not a raw storeAs('public').
                $basePath = 'support_attachments/' . $ticket->id . '/' . Str::uuid();
                $result = StorageHelper::uploadFile($basePath, $file);
                if ($result['status']) {
                    $uploadedFiles[] = $result['path'];
                }
            }
        }

        // Guard the employee lookup — resort-admins without a linked Employee
        // would otherwise hit "property on null" on sender_id.
        $employee = optional(Auth::guard('resort-admin')->user())->GetEmployee;
        $message = SupportMessages::create([
            'ticket_id'   => $ticket->id,
            'message'     => strip_tags($request->message),
            'attachments' => count($uploadedFiles) > 0 ? json_encode($uploadedFiles) : null,
            'sender'      => 'employee',
            'sender_id'   => optional($employee)->id ?? 0,
            // Stays unread until an admin opens the ticket — drives the
            // unread count badge on the admin Supports list & sidebar.
            'is_read'     => 0,
        ]);

        $replyBy = Auth::guard('resort-admin')->user()->first_name . ' ' . Auth::guard('resort-admin')->user()->last_name;
        // Send to the configured support address / assigned admin, never to
        // an address the requester typed in — otherwise any portal user
        // could turn this into an open mail relay (S3-06).
        $settings = Settings::first();
        $toEmail = optional($ticket->assignedAdmin)->email ?: optional($settings)->support_email;
        try {
            if ($toEmail) {
                Mail::to($toEmail)->send(new SupportReplyEmail($ticket, $resort, $message->message, $replyBy, $message->id));
            }
        } catch (\Exception $mailErr) {
            \Log::warning('Support reply email failed: ' . $mailErr->getMessage());
            // Don't fail the request — the message is already stored in DB.
        }

        // Reply was email-only: tell the ticket's original submitter and HR
        // (minus the replier) so the thread activity isn't invisible in-app.
        try {
            $submitterId = SupportMessages::where('ticket_id', $ticket->id)->where('sender', 'employee')->orderBy('id')->value('sender_id');
            $recipients = array_diff(
                array_merge(Common::getResortHrEmployeeIds($ticket->resort_id), [$submitterId]),
                [optional($employee)->id]
            );
            Common::notifyEmployees(
                $ticket->resort_id,
                $recipients,
                'Support Ticket Reply',
                $replyBy . ' replied to support ticket ' . $ticket->ticketID . ': ' . $ticket->subject,
                'Support',
                $ticket->id
            );
        } catch (\Throwable $e) {
            \Log::warning('Support reply notification failed: ' . $e->getMessage());
        }

        // Return JSON for AJAX callers, fall back to redirect for legacy
        // form posts (any caller without X-Requested-With).
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Reply sent successfully!',
            ]);
        }
        return redirect()->back()->with('success', 'Reply sent successfully!');
    }
}