<?php

namespace App\Http\Controllers\API;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use App\Models\Resort;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\Product;
use Validator;
use Auth;
use DB;
use Common;
use Carbon\Carbon;

class ShopController extends Controller
{
    protected $user;
    protected $resort_id;

    public function __construct()
    {
        if (Auth::guard('api')->check()) {
            $this->user = Auth::guard('api')->user();
            $this->resort_id = $this->user->resort_id;
        }
    }

    public function employeeDashboard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employeeId                                     =   $this->user->GetEmployee->id;
            $startOfMonth                                   =   Carbon::now()->startOfMonth();
            $endOfMonth                                     =   Carbon::now()->endOfMonth();
            // consentRequestHandle() sets status to 'Consented' on approval,
            // never 'Paid' ('Paid' is a separate, later payroll-settlement
            // step HR does) — filtering on 'Paid' only meant an approved
            // consent could never count as spent. Also scoped by
            // purchased_date, so a purchase made one month but only
            // consented to in a later month (a normal flow — consent isn't
            // always same-day) never showed up in "this month's spend"
            // either; updated_at (when the status actually flipped) is the
            // correct anchor for "when did this become spend".
            // Shop QA M4 / rule 9: payments.price already includes the quantity and is in the purchase's
            // own currency (payments.currency). Totals are converted to USD with the organization's rate
            // (decimals kept), per-currency totals are returned too, plus what is still owed.
            $rate                                           =   (float) (DB::table('resort_site_settings')->where('resort_id', $this->resort_id)->value('DollertoMVR') ?: 15.42);
            $usdSum                                         =   fn ($rows, $col = 'price') => round($rows->sum(fn ($p) => Payment::toUsd($p->{$col}, $p->currency, $rate)), 2);

            $spentRows                                      =   Payment::where('emp_id', $employeeId)
                                                                    ->whereIn('status', ['Consented', 'Paid', 'Partial Paid'])
                                                                    ->whereBetween('updated_at', [$startOfMonth, $endOfMonth])
                                                                    ->get(['price', 'currency']);
            $pendingRows                                    =   Payment::where('emp_id', $employeeId)
                                                                    ->where('status','Pending Consent')
                                                                    ->whereBetween('purchased_date', [$startOfMonth, $endOfMonth])
                                                                    ->get(['price', 'currency']);
            $owedRows                                       =   Payment::where('emp_id', $employeeId)
                                                                    ->whereIn('status', ['Consented', 'Partial Paid'])
                                                                    ->get(['price', 'cash_paid', 'payroll_deducted', 'settled_amount', 'currency'])
                                                                    ->each(fn ($p) => $p->owed = max(0, $p->price - $p->cash_paid - $p->payroll_deducted - $p->settled_amount));

            $mostSpentProducts                              = DB::table('payments')
                                                                    ->leftJoin('products', 'payments.product_id', '=', 'products.id')
                                                                    ->select(
                                                                        'payments.emp_id',
                                                                        DB::raw('COALESCE(payments.product_name, products.name) as product_name'),
                                                                        'payments.currency',
                                                                        DB::raw('SUM(payments.price) as total_spent')
                                                                    )
                                                                    ->whereIn('payments.status', ['Consented', 'Paid', 'Partial Paid'])
                                                                    ->where('payments.emp_id', $employeeId)
                                                                    ->groupBy('payments.product_id', DB::raw('COALESCE(payments.product_name, products.name)'), 'payments.currency', 'payments.emp_id')
                                                                    ->orderByRaw("SUM(CASE WHEN payments.currency = 'MVR' THEN payments.price / ? ELSE payments.price END) DESC", [$rate])
                                                                    ->limit(3)
                                                                    ->get();


            // Full pending-consent list for the "Received Consent Requests" section.
            $pendingConsentList                             =   Payment::with(['shopKeeper:id,name','product:id,name,currency_type'])
                                                                    ->where('emp_id', $employeeId)
                                                                    ->where('status','Pending Consent')
                                                                    ->orderBy("created_at", "DESC")
                                                                    ->get();

            $shopArr                                        =   [
                'total_amount_spent'                        =>  $usdSum($spentRows),
                'pending_consent_counts'                    =>  $usdSum($pendingRows),
                'amount_owed'                               =>  $usdSum($owedRows, 'owed'),
                'totals_currency'                           =>  'USD',
                'spent_by_currency'                         =>  $spentRows->groupBy('currency')->map(fn ($r) => round($r->sum('price'), 2)),
                'owed_by_currency'                          =>  $owedRows->groupBy('currency')->map(fn ($r) => round($r->sum('owed'), 2)),
                'most_spent_products'                       =>  $mostSpentProducts,
                'pending_consent_requests'                  =>  $pendingConsentList,
                // Shop N4: cash a shopkeeper recorded that this employee still has to confirm (POST shop/cash-confirm).
                'pending_cash_confirmations'                =>  Payment::with('shopKeeper:id,name')
                                                                    ->where('emp_id', $employeeId)
                                                                    ->whereIn('status', ['Consented', 'Partial Paid'])
                                                                    ->where('cash_pending', '>', 0)
                                                                    ->orderByDesc('id')
                                                                    ->get(['id', 'order_id', 'shopkeeper_id', 'product_name', 'quantity', 'price', 'currency', 'cash_pending', 'purchased_date']),
                'scan_qr'                                   =>  '',
            ];

            $response['status']                             =   true;
            $response['message']                            =   'Employee shop dashboard';
            $response['emp_shop_data']                      =   $shopArr;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * GET shop/product-details/{product_id}
     * Target of a scanned product QR code (see docs/mobile-shop-qr-scan.md
     * for the QR payload format) — the Third-Party Shop module's "scan to
     * view details/pricing/checkout" screen.
     */
    public function productDetails($productId)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            // The scanned QR encodes base64_encode((string) $product->id)
            // (see Shopkeeper\ConfigurationController::generateProductQr) —
            // same convention as the other base64-id "view" endpoints in
            // this app (e.g. consentRequestview).
            $productId                                      =   base64_decode($productId);
            $product                                        =   DB::table('products as p')
                                                                    ->join('shopkeepers as sk', 'sk.id', '=', 'p.shopkeeper_id')
                                                                    ->where('p.id', $productId)
                                                                    ->where('sk.resort_id', $this->resort_id)
                                                                    ->where('p.is_active', 1)->where('sk.is_active', 1)   // Shop N5
                                                                    ->select(
                                                                        'p.id', 'p.name', 'p.price', 'p.currency_type',
                                                                        'sk.id as shopkeeper_id', 'sk.name as shopkeeper_name'
                                                                    )
                                                                    ->first();

            if (!$product) {
                return response()->json(['success' => false, 'message' => 'Product not found.'], 200);
            }

            return response()->json([
                'success'                                   =>  true,
                'message'                                   =>  'Product details fetched successfully.',
                'product_data'                               =>  $product,
            ], 200);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function consentRequestview($consentRequestId)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $consentRequestId                               =   base64_decode($consentRequestId);
            $employeeId                                     =   $this->user->GetEmployee->id;

            // The explicit column select here previously omitted
            // purchased_date entirely, which is why the consent popup showed
            // "N/A" for Date of Purchase even though the dashboard endpoint
            // (a plain unrestricted select) had it all along. Also missing
            // currency — same fix as employeeDashboard's list above.
            $pendingConsentview                             =   Payment::with(['shopKeeper:id,name','product:id,name,currency_type'])
                                                                    ->select('id', 'shopkeeper_id', 'quantity', 'price', 'currency', 'product_name', 'unit_price', 'status', 'product_id', 'purchased_date', 'reject_reason', 'cash_pending')
                                                                    ->where('emp_id', $employeeId)
                                                                    ->where('id',$consentRequestId)
                                                                    ->first();

            $response['status']                             =   true;
            $response['message']                            =   "Pending consents data retrieved successfully.";
            $response['pending_consent_view']               =   $pendingConsentview;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function consentRequestHandle(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'consent_request_id'                            =>  'required',
            'status'                                        =>  'required|in:Approved,Rejected',
            'reason'                                        =>  'nullable|string|max:500',   // Shop N3: why it was rejected
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        $consentRequestId                                     =   $request->consent_request_id;

        try {

            $employeeId                                     =   $this->user->GetEmployee->id;

            $pendingConsentview                             =   Payment::where('emp_id', $employeeId)
                                                                    ->where('id', $consentRequestId)
                                                                    ->first();
            if (!$pendingConsentview) {
                return response()->json([
                    'success'                               =>  false,
                    'message'                               =>  'Consent request not found.'
                ], 200);
            }
            // Only a purchase still waiting for consent can be answered — rejecting a Consented / Partial Paid / Paid
            // one dropped it out of the payroll deduction (same rule as the web PaymentConsentController).
            if ($pendingConsentview->status !== 'Pending Consent') {
                return response()->json([
                    'success'                               =>  false,
                    'message'                               =>  "This purchase is {$pendingConsentview->status}; it can't be changed."
                ], 422);
            }

            if ($request->status == 'Approved') {
                $request->status = 'Consented';
            }

            if ($request->status == 'Rejected') {
                $request->status = 'Rejected';
            }

            $pendingConsentview->status                     =   $request->status;
            if ($request->status === 'Consented') {
                // Shop rule 2: record that the employee consented on the phone.
                $pendingConsentview->consent_channel        =   'employee_app';
                $pendingConsentview->consented_by           =   $employeeId;
            }
            if ($request->status === 'Rejected') {
                $pendingConsentview->reject_reason          =   $request->reason;
            }
            $pendingConsentview->save();

            // Employee accept/reject never notified the shopkeeper at all —
            // same resort_notifications pattern Payroll\ShopkeeperController::
            // bulkUpdatePaymentStatus() already uses for the opposite
            // direction (HR marking a payment Paid).
            $employeeName = optional(optional($pendingConsentview->employee)->resortAdmin)->first_name ?? 'The employee';
            $verb = $pendingConsentview->status === 'Consented' ? 'accepted' : 'rejected';
            DB::table('resort_notifications')->insert([
                'resort_id'  => $this->resort_id,
                'user_id'    => $pendingConsentview->shopkeeper_id,
                'module'     => 'Staff Shop',
                'type'       => $pendingConsentview->status === 'Consented' ? 'Consent Accepted' : 'Consent Rejected',
                'message'    => $employeeName . ' ' . $verb . ' the consent request for order ' . $pendingConsentview->order_id . '.'
                    . ($pendingConsentview->reject_reason ? ' Reason: ' . $pendingConsentview->reject_reason : ''),
                'status'     => 'unread',
                'request_id' => $pendingConsentview->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $response['status']                             =   true;
            $response['message']                            =   "Pending consents Approved successfully.";

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * POST shop/cash-confirm {payment_id, status: Confirmed|Rejected}
     * Shop rule 4: cash recorded by the shopkeeper counts only once the employee confirms it.
     */
    public function cashConfirm(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $validator = Validator::make($request->all(), ['payment_id' => 'required|integer', 'status' => 'required|in:Confirmed,Rejected']);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            return DB::transaction(function () use ($request) {
                $payment = Payment::where('emp_id', $this->user->GetEmployee->id)->where('id', $request->payment_id)->lockForUpdate()->first();
                if (!$payment || $payment->cash_pending <= 0) {
                    return response()->json(['success' => false, 'message' => 'There is no cash waiting for your confirmation on this purchase.'], 422);
                }
                $cash = (float) $payment->cash_pending;
                $amount = ($payment->currency ?: 'USD') . ' ' . number_format($cash, 2);
                $confirmed = $request->status === 'Confirmed';
                // Payroll or HR may have taken the balance while the cash was waiting.
                $tooLate = $confirmed && (!in_array($payment->status, ['Consented', 'Partial Paid'], true) || $cash > $payment->outstanding + 0.004);

                $payment->cash_pending = 0;
                if ($confirmed && !$tooLate) {
                    $payment->cash_paid += $cash;
                    $payment->status = $payment->outstanding < 0.005 ? 'Paid' : 'Partial Paid';
                }
                $payment->save();

                [$type, $text] = match (true) {
                    $tooLate => ['Cash Not Counted', "The {$amount} cash for order {$payment->order_id} was not counted: the purchase was already settled by payroll or HR. Please return the cash to the employee."],
                    $confirmed => ['Cash Confirmed', "The employee confirmed {$amount} in cash for order {$payment->order_id}."],
                    default => ['Cash Rejected', "The employee rejected the {$amount} cash recorded for order {$payment->order_id}. The amount is still owed."],
                };
                Payment::tellShopkeeper($this->resort_id, $payment->shopkeeper_id, $type, $text, $payment->id);

                if ($tooLate) {
                    return response()->json(['success' => false, 'message' => 'This purchase was already settled by payroll or HR, so the cash was not counted. Please ask the shop to return it.'], 422);
                }

                return response()->json(['success' => true, 'message' => $confirmed ? 'Cash payment confirmed.' : 'Cash payment rejected. The amount is still owed.',
                    'payment_status' => $payment->status, 'amount_owed' => round(max(0, $payment->outstanding), 2), 'currency' => $payment->currency]);
            });
        } catch (\Exception $e) {
            \Log::error('Shop cash confirm failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function consentRequestHistory(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $startOfMonth                                   =   Carbon::now()->startOfMonth();
            $endOfMonth                                     =   Carbon::now()->endOfMonth();
            $employeeId                                     =   $this->user->GetEmployee->id;
            // Same fix as employeeDashboard(): consentRequestHandle() flips
            // status on approve/reject, it doesn't touch purchased_date, so
            // "this month" has to be measured by updated_at (when the
            // consent decision happened), not purchased_date (when the item
            // was bought) — a purchase from a prior month that gets
            // consented this month was otherwise invisible here. Also
            // selecting product.currency_type so history rows carry a
            // currency like the dashboard's pending list does.
            // Shop QA M4: ?period=all returns the full history (every decided purchase, Paid included);
            // the default stays this month's decisions. Currency comes from the purchase itself.
            $all                                            =   $request->query('period') === 'all';
            $consentHistoryList                             =   Payment::with(['shopKeeper:id,name','product:id,name,currency_type'])
                                                                    ->where('emp_id', $employeeId)
                                                                    ->whereIn('status', $all ? ['Consented', 'Rejected', 'Expired', 'Partial Paid', 'Paid'] : ['Consented', 'Rejected'])
                                                                    ->when(!$all, fn ($q) => $q->whereBetween('updated_at', [$startOfMonth, $endOfMonth]))
                                                                    ->orderBy('updated_at', 'DESC')
                                                                    ->get();

            $response['status']                             =   true;
            $response['message']                            =   "Pending consents retrieved successfully.";
            $response['pending_consent_list']               =   $consentHistoryList;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
}
