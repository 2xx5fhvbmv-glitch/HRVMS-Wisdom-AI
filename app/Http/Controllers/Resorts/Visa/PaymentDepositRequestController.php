<?php

namespace App\Http\Controllers\Resorts\Visa;

use DB;
use Str;
use Auth;
use Validator;
use Excel;
use Carbon\Carbon;
use App\Helpers\Common;
use App\Models\Resorts;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\VisaRenewal;
use App\Models\Employee;
use App\Models\EmployeeResignation;
use App\Models\VisaWallets;
use App\Models\TotalExpensessSinceJoing;
use App\Models\VisaTransectionHistory;
use App\Models\DepositRefound;
class PaymentDepositRequestController extends Controller
{
    protected $resort;
    protected $underEmp_id=[];
    public function __construct()
    {
        $this->resort = $resortId = auth()->guard('resort-admin')->user();
        if(!$this->resort) return;
        if($this->resort->is_master_admin == 0){
            if($this->resort->GetEmployee) {
                $reporting_to = $this->resort->GetEmployee->id;
                $this->underEmp_id = Common::getSubordinates($reporting_to);
            }
        }
    }

    public function index(Request $request)
    {
     
        $EmployeeResignation = $this->GetIndex();
        $VisaWallets  = VisaWallets::orderBy("id","DESC")->where('resort_id', $this->resort->resort_id)->get();
        $page_title = 'Deposit Refund Request';
        return view('resorts.Visa.deposit.index', compact( 'page_title','EmployeeResignation','VisaWallets'));
    }

    public function DepositeRefundStore(Request $request)
    {

        $wallet_option = $request->input('wallet_option', []);
        // Employees HR marked "No": defer (snooze) the deposit refund instead of
        // paying it out now. Carries the employee ids.
        $no_refund = array_values(array_filter(array_map('intval', (array) $request->input('no_refund', []))));


        $validator = Validator::make($request->all(), [
            'wallet_option' => 'nullable|array',
            'wallet_option.*' => 'required|integer|min:1',
            'no_refund' => 'nullable|array',
            'no_refund.*' => 'integer|min:1',
        ]);

            if ($validator->fails())
            {

                return response()->json([
                    'success' => false,
                    'msg' => 'Validation failed',
                    'errors' => $validator->errors()->first()
                ], 422);
            }

            if (empty($wallet_option) && empty($no_refund)) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Validation failed',
                    'errors' => 'Please tick an employee and choose Yes (with a wallet) or No.'
                ], 422);
            }

            DB::beginTransaction();
            try
            {

                $insufficientWallets = [];
                $updates = [];
                // One locked copy per wallet, so two employees refunded from the same
                // wallet both come off its balance (separate copies overwrote each other).
                $wallets = [];

                foreach ($wallet_option as $EmployeeId => $walletId)
                {
                    $EmployeeId = (int) $EmployeeId;
                    $emp = Employee::with('resortAdmin')->where('resort_id', $this->resort->resort_id)->find($EmployeeId);
                    $nm  = ($emp && $emp->resortAdmin)
                        ? trim($emp->resortAdmin->first_name . ' ' . $emp->resortAdmin->last_name)
                        : "Employee #{$EmployeeId}";

                    if (!isset($wallets[$walletId])) {
                        $wallets[$walletId] = VisaWallets::where('resort_id', $this->resort->resort_id)
                            ->where('id', $walletId)
                            ->lockForUpdate()
                            ->first();
                    }
                    $from_wallet_Amt = $wallets[$walletId];

                    if (!$from_wallet_Amt) {
                        $insufficientWallets[] = "Wallet ID {$walletId} not found.";
                        continue;
                    }

                    // Rule 3: refund only for an approved resignation whose last working
                    // day has passed, and only once. The list screen filtered this; the
                    // action trusted any posted employee id.
                    $resignation = EmployeeResignation::where('resort_id', $this->resort->resort_id)
                        ->where('employee_id', $EmployeeId)
                        ->where('hr_status', 'Approved')
                        ->whereIn('status', ['Approved', 'Completed'])
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->first();
                    if (!$resignation) {
                        $insufficientWallets[] = "{$nm} has no approved resignation, so the deposit cannot be refunded.";
                        continue;
                    }
                    $alreadyRefunded = EmployeeResignation::where('resort_id', $this->resort->resort_id)
                        ->where('employee_id', $EmployeeId)
                        ->where('Deposit_withdraw', 'Yes')
                        ->exists();
                    if ($alreadyRefunded) {
                        $insufficientWallets[] = "The deposit for {$nm} has already been refunded.";
                        continue;
                    }
                    if (empty($resignation->last_working_day)
                        || !Carbon::parse($resignation->last_working_day)->startOfDay()->lt(Carbon::today())) {
                        $insufficientWallets[] = "The last working day of {$nm} has not passed yet.";
                        continue;
                    }

                    $TotalExpensessSinceJoing = TotalExpensessSinceJoing::where('resort_id', $this->resort->resort_id)
                        ->where('employees_id', $EmployeeId)
                        ->lockForUpdate()
                        ->first();

                    if (!$TotalExpensessSinceJoing || (float) $TotalExpensessSinceJoing->Deposit_Amt <= 0)
                    {
                        $insufficientWallets[] = "No deposit on record for {$nm} to refund.";
                        continue;
                    }

                    $Employee_Deposite = (float) $TotalExpensessSinceJoing->Deposit_Amt;

                    if ($from_wallet_Amt->Amt < $Employee_Deposite) {
                        $insufficientWallets[] = "Insufficient balance in the " . $from_wallet_Amt->WalletName . ' wallet for ' . $nm . '. Available: ' . $from_wallet_Amt->Amt . ', Required: ' . $Employee_Deposite;
                    }
                    else
                    {
                        // Reserve it now so the next employee on this wallet is checked
                        // against what is left.
                        $from_wallet_Amt->Amt -= $Employee_Deposite;
                        $updates[] = [
                            'wallet' => $from_wallet_Amt,
                            'employee_id' => $EmployeeId,
                            'employee_deposit' => $Employee_Deposite,
                            'resignation' => $resignation,
                        ];
                    }
                }

                // If any validation errors, rollback and return
                if (!empty($insufficientWallets)) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'msg' => 'Error processing deposit refund',
                        'errors' => ['from_wallet' => $insufficientWallets]
                    ], 422);
                }

                // Balance before this request, so each history row shows the
                // balance right after its own refund.
                $runningBalance = [];
                foreach ($wallets as $w) {
                    if ($w) {
                        $runningBalance[$w->id] = (float) $w->getOriginal('Amt');
                        $w->save();
                    }
                }

                // Process the valid updates
                foreach ($updates as $update)
                {
                    $wallet = $update['wallet'];
                    $EmployeeId = $update['employee_id'];
                    $Employee_Deposite = $update['employee_deposit'];
                    $runningBalance[$wallet->id] -= $Employee_Deposite;

                    VisaTransectionHistory::create([
                        'resort_id' => $this->resort->resort_id,
                        'Amt' => $Employee_Deposite,
                        'from_wallet' => $wallet->id,
                        'to_wallet_realAmt' => 0.00,
                        'from_wallet_realAmt' => $runningBalance[$wallet->id],
                        'Payment_Date' => Carbon::now(),
                        'comments' => "Deposit Refund",
                        'Employee_id' => $EmployeeId
                    ]);

                    // Only the approved resignation being refunded (was every resignation
                    // of the employee, in any organization and any status).
                    $update['resignation']->update([
                        'Deposit_withdraw' => 'Yes',
                        'Deposit_Amt' => $Employee_Deposite
                    ]);

                    // W3: with the deposit ledger on, the leaver's deposit moves to Withdrawn / Refund pending (no-op while off).
                    try {
                        \App\Services\Visa\DepositWallets::releaseOnExit((int) $this->resort->resort_id, (int) $EmployeeId);
                    } catch (\Throwable $e) {
                        \Log::warning('visa deposit release failed: ' . $e->getMessage());
                    }
                }

                // "No" decisions: snooze these employees off the deposit-request
                // list until the follow-up reminder window passes; the row then
                // reappears so HR is reminded again.
                if (!empty($no_refund)) {
                    $cfg = DepositRefound::where('resort_id', $this->resort->resort_id)->first();
                    $followupDays = (int) (optional($cfg)->followup_reminder ?: 2);
                    if ($followupDays < 1) {
                        $followupDays = 2;
                    }
                    EmployeeResignation::where('resort_id', $this->resort->resort_id)
                        ->whereIn('employee_id', $no_refund)
                        ->update(['deposit_refund_snooze_until' => Carbon::today()->addDays($followupDays)->toDateString()]);
                }

                DB::commit();

                // Neither an issued refund nor a deferred ("No") decision told
                // the affected employee anything — both only updated internal
                // resignation/wallet rows.
                foreach ($updates as $update) {
                    try {
                        Common::notifyEmployees(
                            $this->resort->resort_id,
                            [$update['employee_id']],
                            'Deposit Refund Issued',
                            'Your deposit refund of ' . number_format($update['employee_deposit'], 2) . ' MVR has been processed.',
                            'Visa',
                            $update['wallet']->id
                        );
                    } catch (\Exception $e) {
                        \Log::warning('Deposit refund issued notification failed: ' . $e->getMessage());
                    }
                }
                if (!empty($no_refund)) {
                    try {
                        Common::notifyEmployees(
                            $this->resort->resort_id,
                            $no_refund,
                            'Deposit Refund Deferred',
                            'Your deposit refund request has been deferred and will be reviewed again shortly.',
                            'Visa'
                        );
                    } catch (\Exception $e) {
                        \Log::warning('Deposit refund deferred notification failed: ' . $e->getMessage());
                    }
                }

                $EmployeeResignation = $this->GetIndex();
                $VisaWallets  = VisaWallets::orderBy("id","DESC")->where('resort_id', $this->resort->resort_id)->get();

                $html = view('resorts.renderfiles.deposit_refund_table', compact('EmployeeResignation','VisaWallets'))->render();
                return response()->json(['success' => true,'html'=>$html, 'msg' => 'Deposit refund processed successfully.']);

            } catch (\Exception $e) {
                DB::rollBack();
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::emergency("Message: " . $e->getMessage());

                return response()->json([
                    'success' => false,
                    'msg' => 'Failed to process deposit refund',
                ], 500);
            }



         
    
        
    }
    public function GetIndex()
    {
        return $EmployeeResignation = EmployeeResignation::with(['employee.department','employee.position','employee.resortAdmin'])->where('hr_status','Approved')->where('resort_id', $this->resort->resort_id)
                            // Hide rows HR snoozed via "No" until the snooze window passes.
                            ->where(function($q) {
                                $q->whereNull('deposit_refund_snooze_until')
                                  ->orWhereDate('deposit_refund_snooze_until', '<=', Carbon::today());
                            })
                            ->get()
                            ->filter(function($resignation) {
                                // Filter out resignations that have already been processed for deposit refund
                                return $resignation->Deposit_withdraw !== 'Yes';
                            })
                            ->map(function($resignation) {
                               
                                return [
                                    'Hod_status'      => $resignation->hod_status,
                                    'hr_status'       => $resignation->hr_status,
                                    'id'               => $resignation->id,
                                    'employee_id'      => $resignation->employee_id,
                                    'Emp_id'           => $resignation->employee->Emp_id,
                                    'employee_name'    => $resignation->employee->resortAdmin->first_name . ' ' . $resignation->employee->resortAdmin->last_name,
                                    'department'       => $resignation->employee->department->name ?? '',
                                    'position'         => $resignation->employee->position->position_title ?? '',
                                    'resignation_date' => $resignation->resignation_date,
                                    'profile_pic'      =>   Common::getResortUserPicture($resignation->employee->resortAdmin->id),
                                    // Whether a deposit was recorded for this employee. Without it the
                                    // refund has nothing to pay back, so the row shows a clear notice
                                    // instead of offering a wallet to refund from.
                                    'has_deposit'      => TotalExpensessSinceJoing::where('resort_id', $this->resort->resort_id)
                                                            ->where('employees_id', $resignation->employee_id)->exists(),

                                ];
                            });

    }

    public function DepositRequestSearch(Request $request)
    {
        $search = $request->input('search', '');
        $EmployeeResignation = EmployeeResignation::with(['employee.department','employee.position','employee.resortAdmin'])
            ->where('hr_status', 'Approved')
            ->where('resort_id', $this->resort->resort_id)
            ->where(function($q) {
                $q->whereNull('deposit_refund_snooze_until')
                  ->orWhereDate('deposit_refund_snooze_until', '<=', Carbon::today());
            })
            ->where(function($query) use ($search) {
                $query->whereHas('employee.resortAdmin', function($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%");
                });
            })
            ->get()
            ->filter(function($resignation) {
                return $resignation->Deposit_withdraw !== 'Yes';
            })
            ->map(function($resignation) {
                return [
                    'id'               => $resignation->id,
                    'employee_id'      => $resignation->employee_id,
                    'Emp_id'           => $resignation->employee->Emp_id,
                    'employee_name'    => $resignation->employee->resortAdmin->first_name . ' ' . $resignation->employee->resortAdmin->last_name,
                    'department'       => $resignation->employee->department->name ?? '',
                    'position'         => $resignation->employee->position->position_title ?? '',
                    'resignation_date' => $resignation->resignation_date,
                    'profile_pic'      =>   Common::getResortUserPicture($resignation->employee->resortAdmin->id),
                    'has_deposit'      => TotalExpensessSinceJoing::where('resort_id', $this->resort->resort_id)
                                            ->where('employees_id', $resignation->employee_id)->exists(),
                ];
            });

              $VisaWallets  = VisaWallets::orderBy("id","DESC")->where('resort_id', $this->resort->resort_id)->get();
              $html = view('resorts.renderfiles.deposit_refund_table', compact('EmployeeResignation','VisaWallets'))->render(); 
            return response()->json(['html' => $html]);
    }


    public function DashboardDepositRequest(Request $request)
    {
        
  

            if ($request->ajax()) 
            {
                $position = $request->input('position', null);
                $Date = $request->input('date', null);
                $EmployeeResignation = EmployeeResignation::with(['employee.department','employee.position','employee.resortAdmin'])->where('hr_status','Approved')->where('resort_id', $this->resort->resort_id)
                            ->whereHas('employee', function($query) use ($position) 
                            {
                                if ($position) 
                                {
                                    $query->where('position_id', base64_decode($position));
                                }
                            })
                            ->where(function ($q) {
                                $q->whereNull('Deposit_withdraw')
                                  ->orWhere('Deposit_withdraw', '!=', 'Yes');
                            })
                            ->when($Date, function ($query, $Date)
                            {
                                $query->whereDate('resignation_date', Carbon::parse($Date)->format('Y-m-d'));
                            })
                            ->get()

                            ->map(function($resignation)
                            {
                                $resignation->RequestStatus = '<span class="badge badge-themeBlue">Requested</span>';

                                    $DepositeAmount                = TotalExpensessSinceJoing::where('resort_id', $this->resort->resort_id)->where('employees_id', $resignation->employee_id)->first('Deposit_Amt');
                                    $resignation->DepositeAmount   = isset($DepositeAmount->Deposit_Amt) ? $DepositeAmount->Deposit_Amt : '-';
                                    $resignation->Hod_status       = $resignation->hod_status;
                                    $resignation->hr_status        = $resignation->hr_status;
                                    $resignation->id               = $resignation->id;
                                    $resignation->employee_id      = $resignation->employee_id;
                                    $resignation->Emp_id           = $resignation->employee->Emp_id;
                                    $resignation->employee_name    = $resignation->employee->resortAdmin->first_name . ' ' . $resignation->employee->resortAdmin->last_name;
                                    $resignation->department       = $resignation->employee->department->name ?? '';
                                    $resignation->position         = $resignation->employee->position->position_title ?? '';
                                    $resignation->resignation_date = $resignation->resignation_date;
                                    $resignation->Nationality      = $resignation->employee->nationality ?? '-';
                                    $resignation->profile_pic      =   Common::getResortUserPicture($resignation->employee->resortAdmin->id);

                                return $resignation;
                            }); 
                         
             return datatables()->of($EmployeeResignation)
                ->editColumn('ID', function ($row) 
                    {
                        return $row->Emp_id;
                    })
                    ->editColumn('Name', function ($row)
                    {
                        return e($row->employee_name);
                    })
                    ->editColumn('Nationality', function ($row) 
                    {
                        return $row->Nationality;
                    })      
                    ->editColumn('DepositAmount', function ($row) 
                    {
                        return $row->DepositeAmount;
                    }) 
                    ->editColumn('Status', function ($row) 
                    {
                        return $row->RequestStatus;
                    })      
                    ->rawColumns(['ID','Name','Nationality','DepositAmount','Status'])
                    ->make(true);
        }      
      

    }
}
