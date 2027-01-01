<?php

namespace App\Http\Controllers\Resorts\Visa;
use DB;
use Auth;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Carbon\Carbon;
use App\Helpers\Common;
use App\Models\Resorts;
use App\Models\VisaTransectionHistory;
use App\Models\VisaWallets;
use App\Models\Employee;
use App\Models\WorkPermit;
use App\Models\QuotaSlotRenewal;
use App\Models\EmployeeInsurance;
use App\Models\WorkPermitMedicalRenewal;
use App\Models\VisaRenewal;
class FundTransferController extends Controller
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


    public function VisaWalletToWalletTransfer(Request $request)
    {
        // No file validation existed on this endpoint at all — any file
        // type (including .php) was accepted and, per the write-side fix
        // below, previously landed directly in the public webroot.
        // Amount must be a positive number and the two wallets different; a
        // negative or same-wallet transfer used to invent or destroy money.
        $fileValidator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'transectionFile' => 'nullable|file|mimes:jpeg,png,jpg,heic,heif,pdf|max:10240',
            'Amt'             => 'required|numeric|gt:0',
            'from_wallet'     => 'required|string',
            'to_wallet'       => 'required|string|different:from_wallet',
        ], [
            'to_wallet.different' => 'Choose two different wallets.',
        ]);
        if ($fileValidator->fails()) {
            return response()->json(['success' => false, 'errors' => $fileValidator->errors()], 422);
        }

        $from_wallet = (int) base64_decode($request->from_wallet);
        $to_wallet = (int) base64_decode($request->to_wallet);
        // The visa module is MVR end-to-end: the AMOUNT field is entered in MVR
        // and wallet balances are stored in MVR, so use the raw value for all
        // math (balance check, debit, credit, transaction record).
        $Amt      =  round((float) $request->Amt, 2);
        $comments = $request->comments;
        if ($from_wallet === $to_wallet) {
            return response()->json(['success' => false, 'errors' => ['to_wallet' => ['Choose two different wallets.']]], 422);
        }

        // Same folder TransectionHistory reads from (the organization's code).
        $path_path = config('settings.FundTransfer') . '/' . optional($this->resort->resort)->resort_id;

        DB::beginTransaction();
        try {
                // Both wallets locked and read inside the transaction (they were
                // read before it and saved from stale copies).
                $wallets = VisaWallets::where('resort_id', $this->resort->resort_id)
                    ->whereIn('id', [$from_wallet, $to_wallet])
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $from_wallet_Amt = $wallets->get($from_wallet);
                $to_wallet_Amt   = $wallets->get($to_wallet);
                if (!$from_wallet_Amt || !$to_wallet_Amt) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'msg' => 'Validation failed', 'errors' => ['to_wallet' => ['Wallet not found.']]], 422);
                }
                if ((float) $from_wallet_Amt->Amt < $Amt) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'msg' => 'Validation failed',
                        'errors' => [
                            'from_wallet' => ['Insufficient balance in the ' . $from_wallet_Amt->WalletName]
                        ]
                    ], 422);
                }

                $to_wallet_Amt->Amt += $Amt;
                $to_wallet_Amt->save();
                $from_wallet_Amt->Amt = $from_wallet_Amt->Amt - $Amt;
                $from_wallet_Amt->save();

                // Proof file stored only once the transfer is known to go through,
                // under a generated name (the original name overwrote earlier proofs).
                $collection = '';
                if ($request->hasFile('transectionFile'))
                {
                    $imageFile = $request->file('transectionFile');
                    $imageName = \Illuminate\Support\Str::uuid() . '.' . strtolower($imageFile->getClientOriginalExtension());
                    \App\Helpers\StorageHelper::put($path_path . '/' . $imageName, file_get_contents($imageFile->getRealPath()));
                    $collection = $imageName;
                }

                $VisaTransectionHistory = VisaTransectionHistory::create([
                                                                            'resort_id' => $this->resort->resort_id,
                                                                            'Amt' => $Amt,
                                                                            'to_wallet_realAmt' => $to_wallet_Amt->Amt,
                                                                            'from_wallet_realAmt' => $from_wallet_Amt->Amt, 
                                                                            'Payment_Date' => Carbon::now(),
                                                                            'file' => $collection,
                                                                            'comments' => $comments
                                                                        ]);
            VisaTransectionHistory::where("id", $VisaTransectionHistory->id)->update(['to_wallet' => $to_wallet, 'from_wallet' => $from_wallet,]);
            DB::commit();

            // Wallets aren't tied to an employee, so notify HR (the role
            // that oversees visa fund movement, same recipient as the rest
            // of the Visa module's audit-trail notifications) — real money
            // moved between wallets with previously zero notification.
            $hrIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
            if (!empty($hrIds)) {
                try {
                    Common::notifyEmployees(
                        $this->resort->resort_id,
                        $hrIds,
                        'Wallet Fund Transfer',
                        'MVR ' . number_format($Amt, 2) . ' transferred from ' . $from_wallet_Amt->WalletName . ' to ' . $to_wallet_Amt->WalletName . '.',
                        'Visa',
                        $VisaTransectionHistory->id
                    );
                } catch (\Exception $e) {
                    \Log::warning('Wallet transfer notification failed: ' . $e->getMessage());
                }
            }
            return response()->json([
                                        'success' => true,
                                        'msg' => 'Fund Transferred  successfully',
                                    ], 200);
        } 
        catch (\Exception $e) 
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'msg' => 'Failed to add Fund Transferred',
            ], 500);
        }

    }

    public function TransectionHistory(Request $request)
    {
        $resort_id = $this->resort->resort_id;
        $unified  = collect();

        // Folder that wallet-transfer attachments are stored under — see
        // VisaWalletToWalletTransfer(): config('settings.FundTransfer')/<resort_id>.
        $resortFolder = optional($this->resort->resort)->resort_id;
        $fundTransferBase = config('settings.FundTransfer');

        // ── 1. Wallet → Wallet transfers (and wallet → employee refunds) ──
        VisaTransectionHistory::with(['toWallet', 'fromWallet'])
            ->where('resort_id', $resort_id)
            ->orderBy('id', 'desc')
            ->get()
            ->each(function ($t) use (&$unified, $resortFolder, $fundTransferBase) {
                $fromLabel = !empty($t->fromWallet) ? $t->fromWallet->WalletName : 'Wallet Not Found';

                if ($t->entry_type === 'adjustment') {
                    // Balance typed by hand (rule 2): shown with its old/new figure and reason in the comment.
                    $fromLabel = $t->from_wallet ? $fromLabel : 'Balance set by hand';
                    $toLabel   = $t->to_wallet ? (optional($t->toWallet)->WalletName ?? 'Wallet Not Found') : 'Balance set by hand';
                } elseif (!$t->to_wallet) {
                    // Deposit refund — money left the wallet and went to an employee.
                    $emp = Employee::with(['resortAdmin'])->where('id', $t->Employee_id)->where('resort_id', $resort_id)->first();
                    $toLabel = ($emp && $emp->resortAdmin)
                        ? trim($emp->resortAdmin->first_name . ' ' . $emp->resortAdmin->last_name) . ' (Deposit Refund)'
                        : 'Employee Not Found';
                } else {
                    $toLabel = !empty($t->toWallet) ? $t->toWallet->WalletName : 'Wallet Not Found';
                }

                $attachment = '—';
                if (!empty($t->file)) {
                    $fileUrl = \App\Helpers\StorageHelper::temporaryUrl($fundTransferBase . '/' . $resortFolder . '/' . $t->file);
                    $attachment = '<a href="' . e($fileUrl) . '" target="_blank" rel="noopener">View</a>';
                }

                $unified->push((object) [
                    'Date'       => optional($t->Payment_Date)->format('d M Y') ?: '',
                    'FromWallet' => $fromLabel,
                    'ToWallet'   => $toLabel,
                    'Amount'     => (float) $t->Amt,
                    'Comment'    => !empty($t->comments) ? e($t->comments) : '—',
                    'Attachment' => $attachment,
                    'sort_ts'    => optional($t->Payment_Date)->timestamp ?? 0,
                ]);
            });

        // Helper: render "Fee Type — Employee Name" for fee-payment rows.
        $feeRecipientLabel = function ($emp, string $feeLabel) {
            if ($emp && $emp->resortAdmin) {
                $name = trim($emp->resortAdmin->first_name . ' ' . $emp->resortAdmin->last_name);
                return $feeLabel . ' — ' . $name;
            }
            return $feeLabel;
        };

        // ── 2. Work Permit fees actually paid through the system ──
        // Only rows with a real Payment_Date count as transactions; sync-backfilled
        // 'Paid' rows (no Payment_Date) are historical state, not wallet payments,
        // and were flooding this list with identical-looking entries.
        WorkPermit::with(['employee.resortAdmin'])
            ->where('resort_id', $resort_id)
            ->where('Status', 'Paid')
            ->whereNotNull('Payment_Date')
            ->get()
            ->each(function ($r) use (&$unified, $feeRecipientLabel) {
                $date = $r->Payment_Date ?: $r->updated_at;
                $unified->push((object) [
                    'Date'       => $date ? Carbon::parse($date)->format('d M Y') : '',
                    'FromWallet' => '—',
                    'ToWallet'   => $feeRecipientLabel($r->employee, 'Work Permit Fee'),
                    'Amount'     => (float) $r->Amt,
                    'Comment'    => '—',
                    'Attachment' => '—',
                    'sort_ts'    => $date ? Carbon::parse($date)->timestamp : 0,
                ]);
            });

        // ── 3. Quota Slot fees actually paid through the system (real Payment_Date) ──
        QuotaSlotRenewal::with(['employee.resortAdmin'])
            ->where('resort_id', $resort_id)
            ->where('Status', 'Paid')
            ->whereNotNull('Payment_Date')
            ->get()
            ->each(function ($r) use (&$unified, $feeRecipientLabel) {
                $date = $r->Payment_Date ?: $r->updated_at;
                $unified->push((object) [
                    'Date'       => $date ? Carbon::parse($date)->format('d M Y') : '',
                    'FromWallet' => '—',
                    'ToWallet'   => $feeRecipientLabel($r->employee, 'Slot Fee'),
                    'Amount'     => (float) $r->Amt,
                    'Comment'    => '—',
                    'Attachment' => '—',
                    'sort_ts'    => $date ? Carbon::parse($date)->timestamp : 0,
                ]);
            });

        // ── 4. Insurance — intentionally NOT listed: insurance premiums are paid to
        // the insurer, not from a visa wallet, so they don't belong in the wallet
        // transaction history (they were also showing as 0.00 noise rows).

        // ── 5. Work Permit Medical actually paid through the system (real paid_date) ──
        WorkPermitMedicalRenewal::with(['employee.resortAdmin'])
            ->where('resort_id', $resort_id)
            ->where('Status', 'Paid')
            ->whereNotNull('paid_date')
            ->get()
            ->each(function ($r) use (&$unified, $feeRecipientLabel) {
                $date = $r->paid_date ?: $r->start_date;
                $unified->push((object) [
                    'Date'       => $date ? Carbon::parse($date)->format('d M Y') : '',
                    'FromWallet' => '—',
                    'ToWallet'   => $feeRecipientLabel($r->employee, 'Work Permit Medical'),
                    'Amount'     => (float) $r->Amt,
                    'Comment'    => '—',
                    'Attachment' => '—',
                    'sort_ts'    => $date ? Carbon::parse($date)->timestamp : 0,
                ]);
            });

        // ── 6. Visa Renewal actually paid through the system (real paid_date) ──
        VisaRenewal::with(['employee.resortAdmin'])
            ->where('resort_id', $resort_id)
            ->where('Status', 'Paid')
            ->whereNotNull('paid_date')
            ->get()
            ->each(function ($r) use (&$unified, $feeRecipientLabel) {
                $date = $r->paid_date ?: $r->start_date;
                $unified->push((object) [
                    'Date'       => $date ? Carbon::parse($date)->format('d M Y') : '',
                    'FromWallet' => '—',
                    'ToWallet'   => $feeRecipientLabel($r->employee, 'Visa Renewal'),
                    'Amount'     => (float) $r->Amt,
                    'Comment'    => '—',
                    'Attachment' => '—',
                    'sort_ts'    => $date ? Carbon::parse($date)->timestamp : 0,
                ]);
            });

        // Newest first.
        $unified = $unified->sortByDesc('sort_ts')->values();

        if ($request->ajax()) {
            return datatables()->of($unified)
                ->editColumn('Date', fn ($row) => $row->Date)
                ->editColumn('FromWallet', fn ($row) => $row->FromWallet)
                ->editColumn('ToWallet', fn ($row) => $row->ToWallet)
                ->editColumn('Amount', fn ($row) => 'MVR ' . number_format($row->Amount, 2))
                ->editColumn('Comment', fn ($row) => $row->Comment)
                ->editColumn('Attachment', fn ($row) => $row->Attachment)
                ->rawColumns(['Date', 'FromWallet', 'ToWallet', 'Amount', 'Comment', 'Attachment'])
                ->make(true);
        }
    }

    /**
     * Full-page listing of wallet-to-wallet transfer + deposit refund
     * transactions. Linked from the "View All" link on the dashboard's
     * "Transfer Between Wallet" card. Reuses the existing TransectionHistory
     * AJAX endpoint to populate the DataTable.
     */
    public function TransectionHistoryIndex()
    {
        $page_title = 'Transaction History';
        return view('resorts.Visa.dashboard.transactionhistory', compact('page_title'));
    }

}
 

  
