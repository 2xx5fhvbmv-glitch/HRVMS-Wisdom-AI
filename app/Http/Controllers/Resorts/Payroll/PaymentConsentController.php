<?php

namespace App\Http\Controllers\Resorts\Payroll;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\Earnings;
use App\Models\Deduction;
use App\Models\PayrollConfig;
use App\Models\PublicHoliday;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\LeaveCategory;
use App\Models\ResortDepartment;
use App\Models\ParentAttendace;
use App\Models\ResortPosition;
use App\Models\ResortSection;
use App\Models\Payment;
use App\Models\ResortSiteSettings;
use App\Models\Payroll;
use App\Models\PayrollDeduction;
use App\Models\PayrollEmployees;
use App\Models\PayrollReview;
use App\Models\PayrollServiceCharge;
use App\Models\PayrollTimeAndAttendance;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use App\Events\ResortNotificationEvent;
use Auth;
use Config;
use DB;
use Common;

class PaymentConsentController extends Controller
{
    public $resort;
    public function __construct()
    {
        // P-01: shopkeeper payment consent is HR/Finance only.
        $this->middleware('payroll.access');

        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    public function index(Request $request,$employee_id)
    {
        $page_title ='Payment Consent Request';
        // dd($employee_id);
        $resort_id = $this->resort->resort_id;
        $employee_id = $employee_id;
        if ($request->ajax()) {
            $query = Payment::join('employees as e', 'e.id', '=', 'payments.emp_id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->join('shopkeepers as s', 's.id', '=', 'payments.shopkeeper_id')
                ->where('payments.emp_id', base64_decode($employee_id))
                ->where('e.resort_id', $resort_id)
                ->select([
                    'payments.id',
                    'payments.order_id',
                    'ra.first_name',
                    'ra.last_name',
                    'payments.purchased_date',
                    'payments.quantity',
                    'payments.price',
                    'payments.status',
                    'payments.consent_channel',
                    'payments.created_at',
                    'e.Emp_id',
                    's.name as shopkeeper_name',
                ])
                ->orderBy('payments.created_at', 'DESC');
                    // dd($query->get());
            return datatables()->of($query)
                ->addColumn('status', function ($row) {
                    $statusClasses = [
                        'Paid' => 'badge-success',
                        'Partial Paid' => 'badge-info',
                        'Pending Consent' => 'badge-warning',
                        'Consented' => 'badge-theme',
                        'Expired' => 'badge-theme',
                    ];
                    $class = $statusClasses[$row->status] ?? 'badge-secondary';
                    return '<span class="badge ' . $class . '">' . $row->status . '</span>';
                })
                ->addColumn('action', function ($payment) {
                    if( $payment->status == 'Pending Consent') {
                        return '<a href="#" class="btn payroll-btn-positive btn-sm consent-payment" data-id="'.base64_encode($payment->id).'">Record consent in person</a>';
                    }
                    if ($payment->consent_channel === 'in_person_hr') {
                        return '<span class="text-muted">Consented in person (HR)</span>';
                    }
                    return '<span class="text-muted">—</span>';
                })
               ->escapeColumns([])
                ->make(true);
        }

       
        return view('resorts.payroll.payment.index',compact('page_title','employee_id'));
    }

    public function confirmPurchased(Request $request)
    {
        // Shop rule 2 / QA H1: only the employee consents (on the phone). HR may only record a consent the
        // employee gave in person, with a required reason; it is marked as such on the purchase.
        $request->validate(['reason' => 'required|string|min:5|max:500']);
        $id = $request->input('paymentID');
        $resort_id = $this->resort->resort_id;
        // dd($id);
        // Find the payment by ID or fail. Payment has no resort_id column
        // of its own — scope it via the owning employee's resort_id.
        $payment = Payment::whereHas('employee', function ($q) use ($resort_id) {
                $q->where('resort_id', $resort_id);
            })
            ->findOrFail(base64_decode($id));

        // Audit run-3 §5: only a purchase still waiting for consent can be consented (not a Paid / Partial Paid one —
        // that would put an already-recovered amount back into the payroll deduction).
        if ($payment->status !== 'Pending Consent') {
            return response()->json(['success' => false, 'message' => "This purchase is {$payment->status}; it can't be consented again."], 422);
        }
        $payment->status = "Consented";
        $payment->consent_channel = 'in_person_hr';
        $payment->consented_by = $this->resort->id;
        $payment->consent_reason = $request->input('reason');
        $payment->save();

        // dd($request->all());
        $shopkeeperId = $payment->shopkeeper_id;
        $emp_id = $payment->emp_id;
        // $sender = $this->resort->getEmployee->id;

        $employee = Employee::with(['resortAdmin', 'position'])->where('id', $emp_id )->first();
       
        // Build a notification message
        $names = $employee->resortAdmin->first_name." ".$employee->resortAdmin->last_name;
       
        $hrName = trim(($this->resort->first_name ?? '') . ' ' . ($this->resort->last_name ?? ''));
        $notificationMessage = "Consent for order {$payment->order_id} ($names) was recorded in person by HR" . ($hrName !== '' ? " ($hrName)" : '') . '.';
        // dd($notificationMessage );

        // config('settings.Notifications') is a 0-indexed array of the string
        // type codes '1'..'11' — index 9 is '10' (the generic employee
        // notification type, which does ResortNotification::create(['user_id'
        // => $sendto, ...]) and a device-token push; $sendto is never passed
        // here, so that branch silently wrote nothing and pushed nothing).
        // Index 10 ('11') is the type this call's own argument shape already
        // matches — nofitication()'s type==11 branch reinterprets
        // ($resortid,$Msgid,$Budget_id) as ($shopkeeper_id,$content,$payment)
        // specifically for this shopkeeper consent-approval notification.
        $type = config('settings.Notifications');
        // event() returns listener response values, not a broadcast delivery
        // receipt — for a ShouldBroadcast event with no registered Listener
        // class (this one), it's always an empty array regardless of whether
        // the broadcast actually goes out. Gating the success response on it
        // meant this endpoint never returned success, even though the payment
        // status update above already completed — the caller's AJAX request
        // always looked like it failed.
        try {
            event(new ResortNotificationEvent(Common::nofitication($shopkeeperId, $type[10], $notificationMessage,  $payment)));
        } catch (\Exception $e) {
            \Log::warning('Payment consent notification failed: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Consent recorded in person.',
        ]);
    }
}