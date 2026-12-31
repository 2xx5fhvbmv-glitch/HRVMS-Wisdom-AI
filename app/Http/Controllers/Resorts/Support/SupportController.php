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
        $outsideSupportHours = !self::insideSupportHours($resort); // rule 6 note, nothing is blocked
        return view('resorts.support.index',compact('page_title','categories','supportPreferences','outsideSupportHours'));
    }

    public function getSupportData(Request $request)
    {
        // H5 / rule 1: one visibility rule (Support::scopeVisibleTo) — HR people (HR Director, HR Head and
        // other HR staff) and the master admin see every ticket of the organization, everyone else their own.
        // The master admin has no employee row and is no longer refused.
        // M3 / rule 6: business hours no longer hide the actions; the page only notes it.

        $settings = Settings::first();
        $supportEmail = optional($settings)->support_email;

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
            ->select('support.*')
            ->visibleTo($this->resort);

        // Apply filters
        if ($request->filled('searchTerm')) {
            $query->where(function ($q) use ($request) {
                $q->where('support.subject', 'like', '%' . $request->searchTerm . '%')
                ->orWhereHas('support_category', function ($q2) use ($request) {
                    $q2->where('name', 'like', '%' . $request->searchTerm . '%');
                });
            });
        }

        if ($request->filled('status')) {
            $query->where('support.status', $request->status);
        }

        if ($request->filled('date')) {
            $query->whereDate('support.created_at', $request->date);
        }

        // Handle ordering
        $orderColumnIndex = $request->input('order.0.column');
        $orderDirection = $request->input('order.0.dir', 'desc');

        if (isset($columns[$orderColumnIndex]) && $columns[$orderColumnIndex] !== null) {
            $orderColumn = $columns[$orderColumnIndex];

            // L1: the table is `support` (was `support_tickets`), and the order columns are prefixed.
            if ($orderColumn === 'support_categories.name') {
                $query->leftJoin('support_categories', 'support_categories.id', '=', 'support.category_id')
                    ->addSelect('support_categories.name as category_name');
            } else {
                $orderColumn = 'support.' . $orderColumn;
            }

            $query->orderBy($orderColumn, $orderDirection === 'asc' ? 'asc' : 'desc');
        } else {
            // Default order
            $query->orderBy('support.created_at', 'desc');
        }

        return datatables()->of($query)
            ->editColumn('ticketID', fn($support) => $support->ticketID ?? 'N/A')

            ->addColumn('employee_name', function ($support) {
                // L4: a ticket whose requester's login was deleted shows N/A instead of breaking the list.
                $image = Common::getResortUserPicture(optional($support->createdBy)->id);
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

            // M4: the accessor formats created_at per Site Settings (d/m/Y can't be re-parsed) — use the raw value.
            ->editColumn('created_at', fn($support) => \Carbon\Carbon::parse($support->getRawOriginal('created_at'))->format('d M Y'))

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

            ->addColumn('action', function ($support) use ($supportEmail) {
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

            // L1: ordering is applied above (category via the join); stop DataTables adding `support.category`.
            ->order(function ($q) {})
            ->rawColumns(['employee_name', 'status', 'action'])
            ->make(true);
    }

    public function store(Request $request)
    {
        // M3 / rule 6: tickets can be raised at any time; outside business hours the answer says when support replies.
        $resort = Resort::findOrFail($this->resort->resort_id);
        $isWithinBusinessHours = self::insideSupportHours($resort);

        $validator = Validator::make($request->all(), [
            // M5: an active category, and a description.
            'category' => [
                'required',
                \Illuminate\Validation\Rule::exists('support_categories', 'id')->where('status', 'active'),
            ],
            'subject' => [
                'required',
                'string',
                'max:255',
            ],
            'description' => [
                'required',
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
            'category.exists' => 'Please select a valid category.',
            'description.required' => 'Please enter a description.',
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
        while (Support::where('ticketID', $ticketId)->exists()); // L5: also backed by a unique key on ticketID

        // M5: the ticket, its files and its first thread message are saved together — a file that fails
        // to store rolls the ticket back and is reported, instead of a silent "submitted".
        DB::beginTransaction();
        try {
            $ticket = Support::create([
                'resort_id' => $this->resort->resort_id,
                'ticketID' => $ticketId,
                // Support preference field hidden from the form; kept as a value so the NOT NULL column is satisfied.
                'support_preference' => '',
                'category_id' => $request->category,
                'subject' => $request->subject,
                'description' => $request->description,
                // Opt-in only: the chat can hold confidential HR data and the ticket is read by the vendor's support console.
                'ai_transcript' => $request->boolean('share_ai_chat') ? $this->wisdomTranscript($employee, $resort) : null,
                'status' => 'New',
            ]);

            $uploadedFiles = [];
            foreach ((array) $request->file('attachments', []) as $file) {
                $status = Common::AWSEmployeeFileUpload($this->resort->resort_id, $file, $employee->Emp_id, null, true);
                if (empty($status['status']) || empty($status['Chil_file_id'])) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'The file "' . $file->getClientOriginalName() . '" could not be uploaded. Please try again.'], 422);
                }
                $uploadedFiles[] = ['Filename' => $file->getClientOriginalName(), 'Child_id' => $status['Chil_file_id']];
            }
            if (!empty($uploadedFiles)) {
                $ticket->attachments = json_encode($uploadedFiles);
                $ticket->save();
            }

            // H1: the description is the first message of the thread.
            SupportMessages::create([
                'ticket_id' => $ticket->id,
                'sender' => 'employee',
                'sender_id' => $employee->id,
                'message' => strip_tags((string) $request->description),
                'attachments' => count($uploadedFiles) > 0 ? json_encode($uploadedFiles) : null,
            ]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Support ticket store failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'The ticket could not be submitted. Please try again.'], 500);
        }

        // H1 / rule 2: every new ticket is emailed to the Wisdom support address.
        try {
            $supportEmail = optional(Settings::first())->support_email;
            if ($supportEmail) {
                Mail::to($supportEmail)->send(new SupportEmail($ticket, $resort));
            }
        } catch (\Throwable $e) {
            \Log::warning('Support new-ticket email failed for ticket ' . $ticket->id . ': ' . $e->getMessage());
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

        return response()->json([
            'success' => true,
            'message' => $isWithinBusinessHours
                ? 'Ticket submitted successfully!'
                : 'Ticket submitted successfully! We will reply during business hours.',
            'data' => $ticket,
        ]);
    }

    /**
     * Rule 6: whether now is inside the organization's support hours (24/7 = always). Used only for the
     * "we reply during business hours" note — nothing is blocked. An overnight window (end before start) wraps.
     */
    public static function insideSupportHours(Resort $resort): bool
    {
        if ($resort->Support_SLA === '24/7 support') {
            return true;
        }
        $hours = $resort->businessHours->firstWhere('day_of_week', now()->format('l'));
        if (!$hours) {
            return false;
        }
        $now = now()->format('H:i:s');
        return $hours->start_time <= $hours->end_time
            ? ($now >= $hours->start_time && $now <= $hours->end_time)
            : ($now >= $hours->start_time || $now <= $hours->end_time);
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
        // H5: the master admin has no employee row.
        $loggedInEmployee = optional($this->resort->getEmployee)->id ?? 0;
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

        // M2 / rule 5: a reply on a Closed ticket reopens it (the assigned support person gets the email below).
        $reopened = $ticket->reopenIfClosed();

        $replyBy = Auth::guard('resort-admin')->user()->first_name . ' ' . Auth::guard('resort-admin')->user()->last_name;
        // Send to the configured support address / assigned admin, never to
        // an address the requester typed in — otherwise any portal user
        // could turn this into an open mail relay (S3-06).
        $settings = Settings::first();
        $toEmail = optional($ticket->assignedAdmin)->email ?: optional($settings)->support_email;
        $emailSent = false;
        try {
            if ($toEmail) {
                Mail::to($toEmail)->send(new SupportReplyEmail($ticket, $resort, $message->message, $replyBy, $message->id));
                $emailSent = true;
            }
        } catch (\Exception $mailErr) {
            \Log::warning('Support reply email failed: ' . $mailErr->getMessage());
        }
        // H3: the message is stored either way, but the employee is told when the email did not go out.
        $replyText = $emailSent
            ? ($reopened ? 'Reply sent successfully! The ticket has been reopened.' : 'Reply sent successfully!')
            : 'Your reply was saved on the ticket, but the email to the support team could not be sent.';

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
                'email_sent' => $emailSent,
                'message' => $replyText,
            ]);
        }
        return redirect()->back()->with($emailSent ? 'success' : 'error', $replyText);
    }
}