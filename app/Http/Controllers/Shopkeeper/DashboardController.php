<?php
namespace App\Http\Controllers\Shopkeeper;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use DB;
use BrowserDetect;
use Route;
use File;
use Illuminate\Support\Facades\Session;
use App\Helpers\Common;
use App\Models\Shopkeeper;
use App\Models\Payment;
use App\Models\PayrollConfig;

class DashboardController extends Controller
{
    public $shopkeeper;
    public function __construct()
    {
        $this->shopkeeper = Auth::guard('shopkeeper')->user();
    }

    public function index()
    {
        // dd( $this->shopkeeper->resort_id);
        $page_title ='Shopkeeper Dashboard';
        $shopkeeper = $this->shopkeeper;
        $total_payments = 0;
        $cutoff_day = PayrollConfig::where('resort_id', $this->shopkeeper->resort_id)->value('cutoff_day');
        return view('shopkeeper.dashboard.index',compact('page_title','shopkeeper','total_payments','cutoff_day'));
    }

    public function list(Request $request)
    {
        if ($request->ajax()) {
            $shopkeeper_id = $this->shopkeeper->id;
            $tableData = Payment::join('employees as e', 'e.id', '=', 'payments.emp_id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                // leftJoin: a purchase keeps its own product name (shop rule 7 / QA C1, H3).
                // QA L2: the old "status != Paid OR status != Pending" was always true; every status is listed.
                ->leftJoin('products as p', 'p.id', '=', 'payments.product_id')
                ->where('payments.shopkeeper_id', $shopkeeper_id);
        
            if ($request->filled('month') || $request->filled('year')) {
                if ($request->filled('month')) {
                    $tableData->whereMonth('purchased_date', $request->month);
                }
                if ($request->filled('year')) {
                    $tableData->whereYear('purchased_date', $request->year);
                }
            } else {
                // No explicit filter yet — default to the resort's current
                // cutoff-based payroll period, not the last already-run
                // Payroll batch (that row only exists after HR runs payroll,
                // so an in-progress period with no batch yet fell through to
                // showing every purchase ever made).
                $cutoffDay = PayrollConfig::where('resort_id', $this->shopkeeper->resort_id)->value('cutoff_day') ?? 1;
                $cutoffPeriod = Common::getCurrentCutoffPeriod($cutoffDay);
                $tableData->whereBetween('purchased_date', [$cutoffPeriod['start'], $cutoffPeriod['end']]);
            }
            
            // updated_at bumps on every status change (Consented, Rejected,
            // deduction, ...), so an old payment whose status just changed
            // jumped above genuinely newer payments that hadn't been
            // touched since creation — created_at is the actual "recent"
            // the user means.
            $tableData = $tableData->orderBy('payments.created_at', 'DESC')
                ->select([
                    'payments.*',
                    'ra.id as admin_id',
                    'ra.first_name',
                    'ra.last_name',
                    'e.Emp_id',
                    DB::raw('COALESCE(payments.product_name, p.name) as product_name'),
                    'payments.currency as product_currency_type',
                    'ra.profile_picture',
                    DB::raw('EXISTS (SELECT 1 FROM payments r WHERE r.resent_from = payments.id) as was_resent'),
                ])
                ->get();

            // Still owed on every purchase of the period (not only the page shown), each in its own currency -> USD.
            // (Common::getUsdToMvrRate() only knows resort-admin logins.)
            $rate = DB::table('resort_site_settings')->where('resort_id', $this->shopkeeper->resort_id)->value('DollertoMVR');
            $receivable = $tableData->whereIn('status', ['Consented', 'Partial Paid'])
                ->sum(fn ($p) => Payment::toUsd(max(0, $p->outstanding), $p->currency, $rate));

            return datatables()->of($tableData)
                ->with('total_receivable', round($receivable, 2))
                ->addColumn('currency_type', function ($row) {
                    $ct = $row->product_currency_type ?? 'USD';
                    return $ct === 'MVR' ? 'MVR' : 'Dollar';
                })
                ->addColumn('qr_code', function ($row) {
                    $showQr = in_array($row->status, ['Pending Consent', 'Rejected']) && !empty($row->qr_code);
                    if ($showQr) {
                        return '<button type="button" class="btn btn-sm btn-outline-secondary p-1 payment-qr-icon" data-payment-id="' . (int) $row->id . '" title="View QR Code"><i class="fa-solid fa-qrcode fa-lg"></i></button>';
                    }
                    return '—';
                })
                ->addColumn('name', function ($row) {
                    // getResortUserPicture() expects the ResortAdmin id, not
                    // the raw stored picture path — it was never resolving
                    // a real photo, only ever the default placeholder.
                    $profile_pic = Common::getResortUserPicture($row->admin_id);
                    if ($row->first_name && $row->last_name) {
                        return '<div class="tableUser-block">
                                    <div class="img-circle">
                                        <img src="' . $profile_pic . '" alt="user">
                                    </div>
                                    <span>' . $row->first_name . ' ' . $row->last_name . '</span>
                                </div>';
                    }
                })
                ->editColumn('purchased_date', function ($row) {
                    return $row->purchased_date ? \Carbon\Carbon::parse($row->purchased_date)->format('d M Y') : '—';
                })
                ->addColumn('product', function ($row) {
                    return $row->product_name;
                })
                ->addColumn('status', function ($row) {
                    $statusClasses = [
                        'Paid' => 'badge-success',
                        'Partial Paid' => 'badge-info',
                        'Pending Consent' => 'badge-warning',
                        'Consented' => 'badge-theme',
                        'Rejected' => 'badge-danger',
                        'Expired' => 'badge-theme',
                    ];
                    $class = $statusClasses[$row->status] ?? 'badge-secondary';
                    $label = $row->status ?: '—';
                    $note = $row->status === 'Rejected' && $row->reject_reason ? e($row->reject_reason)
                        : ($row->cash_pending > 0 && in_array($row->status, ['Consented', 'Partial Paid']) ? 'Cash ' . number_format($row->cash_pending, 2) . ' waiting for the employee' : '');
                    return '<span class="badge ' . $class . '">' . e($label) . '</span>' . ($note !== '' ? '<br><small>' . $note . '</small>' : '');
                })
                ->addColumn('action', function ($row) {
                    // Shop N4: only with the employee's confirmation (settings.shop_cash_confirmation).
                    if (config('settings.shop_cash_confirmation') && in_array($row->status, ['Consented', 'Partial Paid']) && $row->cash_pending <= 0) {
                        return '<button class="btn btn-info btn-sm deduct-now" data-id="' . (int) $row->id . '" data-amount="' . number_format($row->outstanding, 2, '.', '') . '">Record cash</button>';
                    }
                    switch ($row->status) {
                        case 'Pending Consent':
                            return '<button class="btn btn-warning btn-sm resend-consent" data-id="'.$row->id.'">Send Consent</button>';
                        case 'Consented':
                            // Approved by employee on app — no Deduct Now; deduction handled in payroll
                            return '<span class="text-muted">Consented</span>';
                        case 'Partial Paid':
                            return '<span class="text-muted">Partly paid</span>';
                        case 'Expired':
                            // Shop rule 3: one re-send, as a new request.
                            return $row->resent_from || $row->was_resent ? '<span class="text-muted">Expired</span>'
                                : '<button class="btn btn-warning btn-sm resend-consent" data-id="'.$row->id.'">Send again</button>';
                        case 'Paid':
                            return '<button class="btn btn-success btn-sm" disabled>Paid</button>';
                        case 'Rejected':
                            // Rejected is final (shop rule 3 / QA M1): make a new sale if needed.
                            return '<span class="text-muted">Rejected</span>';
                        default:
                            return '<button class="btn btn-secondary btn-sm" disabled>Unknown</button>';
                    }
                })
                ->escapeColumns([])
                ->make(true);
        }
    }

    public function profile()
    {
        $page_title ='Profile';
        $profile = Shopkeeper::where('id',$this->shopkeeper->id)->first();
        return view('shopkeeper.dashboard.profile',compact('page_title','profile'));
    }

    public function UpdateProfile(Request $request)
    {
        // Same password policy as the other portals (audit run-4).
        if ($request->filled('password')) {
            $check = \Illuminate\Support\Facades\Validator::make($request->only('password'), [
                'password' => ['string', \Illuminate\Validation\Rules\Password::min(12)->mixedCase()->numbers()->uncompromised()],
            ]);
            if ($check->fails()) {
                return response()->json(['success' => false, 'msg' => $check->errors()->first('password'), 'errors' => $check->errors()], 422);
            }
            // Audit run-5 P10: a hijacked session must not be able to take the account over. Common's lockout
            // helpers don't take the Shopkeeper model, so a cache counter: 5 wrong tries, then 15 minutes' wait.
            $failKey = 'shopkeeper_pw_change_fail:' . $this->shopkeeper->id;
            if ((int) \Cache::get($failKey, 0) >= 5) {
                return response()->json(['success' => false, 'msg' => 'Too many wrong passwords. Try again in 15 minutes.', 'errors' => ['current_password' => ['Too many wrong passwords. Try again in 15 minutes.']]], 429);
            }
            if (!Hash::check((string) $request->input('current_password'), (string) Shopkeeper::whereKey($this->shopkeeper->id)->value('password'))) {
                \Cache::add($failKey, 0, now()->addMinutes(15));
                \Cache::increment($failKey);
                return response()->json(['success' => false, 'msg' => 'Your current password is incorrect.', 'errors' => ['current_password' => ['Your current password is incorrect.']]], 422);
            }
            \Cache::forget($failKey);
        }
        // QA M5: validate the fields and the photo (same phone rule as HR's shopkeeper form).
        $fields = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'contact_no' => ['required', 'string', 'regex:/^\+?[0-9]{7,15}$/'],
            'profile_photo' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
        ]);
        if ($fields->fails()) {
            return response()->json(['success' => false, 'msg' => $fields->errors()->first(), 'errors' => $fields->errors()], 422);
        }
        $path_profile_image = config('settings.ShopkeeperProfile_folder');
        DB::beginTransaction();
        try
        {
            // IDOR fix: this used to trust $request->id, letting any
            // logged-in shopkeeper edit/change the password of any other
            // shopkeeper account. Always use the authenticated session's own id.
            $shopkeeper = Shopkeeper::find($this->shopkeeper->id);
            $shopkeeper->name = $request->name;
            // Email is intentionally not updatable from this form (also
            // the shopkeeper login identifier) — the field is disabled
            // client-side, but a disabled input isn't submitted at all, so
            // this line used to null the email out on every save regardless.
            $shopkeeper->contact_no = $request->contact_no;

            if($request->filled('password'))
            {
                $shopkeeper->password = Hash::make($request->password);
                $shopkeeper->must_change_password = false;
            }

            if ($request->file('profile_photo'))
            {
                // QA M5: through StorageHelper (Wasabi in production); profile_photo keeps the full path.
                $file = $request->file('profile_photo');
                $newPath = $path_profile_image . '/' . $shopkeeper->resort_id . '/' . uniqid('shopkeeper_') . '.' . strtolower($file->getClientOriginalExtension());
                if (!\App\Helpers\StorageHelper::put($newPath, file_get_contents($file->getRealPath()))) {
                    throw new \RuntimeException('Profile photo upload failed');
                }
                if ($shopkeeper->profile_photo && str_contains($shopkeeper->profile_photo, '/')) {
                    \App\Helpers\StorageHelper::delete($shopkeeper->profile_photo);
                }
                $shopkeeper->profile_photo = $newPath;
            }

            $shopkeeper = $shopkeeper->save();
            DB::commit();
            $response['success'] = true;
            $response['html']= '' ;
            $response['msg'] = __('Profile Updated successfully');
            return response()->json($response);

        }
        catch (\Exception $e)
        {
        DB::rollBack();
            $response['success'] = false;
            $response['msg'] = __('Somthing Wrong ', ['name' => 'Wrong']);
            return response()->json($response);
        }

    }

    public function deductAmount(Request $request)
    {
        // dd($request->all());
        $request->validate([
            'paymentID' => 'required|exists:payments,id',
            'deduction_amt'  => 'required|numeric|min:0|decimal:0,2',
        ]);

        $cutoff_day = PayrollConfig::where('resort_id', $this->shopkeeper->resort_id)->value('cutoff_day');
        $current_day = now()->day; // Get current day (1-31)

        if ($current_day >= $cutoff_day) {
            return response()->json(['error' => 'Manual deduction is not allowed after the cutoff date.'], 403);
        }

        // Cash only on an employee-approved purchase, added to what was already paid and never above the outstanding
        // balance: payroll deducts any Consented/Partial Paid balance, so the status must not be set without consent.
        return DB::transaction(function () use ($request) {
            $payment = Payment::where('id', $request->paymentID)
                ->where('shopkeeper_id', $this->shopkeeper->id)
                ->lockForUpdate()
                ->firstOrFail();
            $outstanding = $payment->price - $payment->cash_paid - $payment->payroll_deducted - (float) $payment->settled_amount;
            if (!in_array($payment->status, ['Consented', 'Partial Paid'], true) || $request->deduction_amt <= 0 || $request->deduction_amt > $outstanding) {
                return response()->json(['error' => 'Cash can only be recorded on a consented purchase, up to its outstanding amount.'], 422);
            }

            $confirm = config('settings.shop_cash_confirmation');
            if ($confirm) {
                // Shop rule 4: the balance stays owed until the employee confirms the cash in the app.
                if ($payment->cash_pending > 0) {
                    return response()->json(['error' => 'Cash for this purchase is already waiting for the employee to confirm.'], 422);
                }
                $payment->cash_pending = $request->deduction_amt;
            } else {
                $payment->cash_paid += $request->deduction_amt;
                $payment->status = $payment->outstanding < 0.005 ? 'Paid' : 'Partial Paid';
            }
            $payment->save();

            $amount = ($payment->currency ?: 'USD') . ' ' . number_format((float) $request->deduction_amt, 2);
            DB::afterCommit(function () use ($payment, $amount, $confirm) {
                try {
                    Common::notifyEmployees($this->shopkeeper->resort_id, [(int) $payment->emp_id], $confirm ? 'Confirm your cash payment' : 'Cash payment recorded',
                        "{$this->shopkeeper->name} recorded {$amount} in cash from you for order #{$payment->order_id}. "
                        . ($confirm ? 'Please confirm or reject it in the app.' : 'If you did not pay this, please tell HR.'),
                        'Payment Consent', $payment->id);
                } catch (\Throwable $e) {
                    \Log::warning('Shop cash notification failed: ' . $e->getMessage(), ['payment_id' => $payment->id]);
                }
            });

            return response()->json(['success' => $confirm ? 'Cash recorded. It counts once the employee confirms it.' : 'Cash payment recorded.']);
        });
    }

    /**
     * Get shopkeeper notifications (sidebar AJAX)
     */
    public function getNotifications()
    {
        $shopkeeperId = $this->shopkeeper->id;
        $resortId = $this->shopkeeper->resort_id;

        $notifications = DB::table('resort_notifications')
            ->where('resort_id', $resortId)
            ->where('user_id', $shopkeeperId)
            ->where('module', 'Staff Shop')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get(['id', 'type', 'message', 'status', 'request_id', 'created_at']);

        $html = '';
        if ($notifications->isNotEmpty()) {
            foreach ($notifications as $notif) {
                $timeAgo = \Carbon\Carbon::parse($notif->created_at)->diffForHumans();
                $activeClass = $notif->status === 'unread' ? 'active' : '';
                $html .= '<div class="notification-box ' . $activeClass . ' class_remove_me_' . $notif->id . '">
                    <a href="javascript:void(0);" class="d-flex profile-dropdown">
                        <div class="flex-shrink-0 img-box">
                            <i class="fa-solid fa-shop fa-2x text-primary"></i>
                        </div>
                        <div class="flex-grow-1 ms-3">
                            <h5>' . e($notif->type) . '</h5>
                            <p>' . e($notif->message) . '</p>
                            <br><span>' . $timeAgo . '</span>
                        </div>
                    </a>
                    <a href="javascript:void(0);" class="btn-lg-icon btn-light-grey MarkShopNotification" data-id="' . $notif->id . '">
                        <i class="fas fa-envelope-open" aria-hidden="true"></i>
                    </a>
                </div>';
            }
        } else {
            $html = '<div class="notification-box"><p>No Notifications</p></div>';
        }

        return response()->json(['success' => true, 'html' => $html]);
    }

    /**
     * Mark shopkeeper notification as read
     */
    public function markNotification(Request $request)
    {
        DB::table('resort_notifications')
            ->where('id', $request->id)
            ->where('resort_id', $this->shopkeeper->resort_id)
            ->where('user_id', $this->shopkeeper->id)
            ->where('module', 'Staff Shop')
            ->update(['status' => 'read']);

        return response()->json(['success' => true]);
    }

    /**
     * Notification list page
     */
    public function notificationList()
    {
        $page_title = 'Notifications';
        $shopkeeperId = $this->shopkeeper->id;
        $resortId = $this->shopkeeper->resort_id;

        $notifications = DB::table('resort_notifications')
            ->where('resort_id', $resortId)
            ->where('user_id', $shopkeeperId)
            ->where('module', 'Staff Shop')
            ->orderByDesc('created_at')
            ->paginate(20);

        return view('shopkeeper.notifications.index', compact('page_title', 'notifications'));
    }

}