<?php

namespace App\Http\Controllers\Resorts\Payroll;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Shopkeeper;
use App\Models\Payment;
use App\Models\PayrollConfig;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use App\Helpers\Common;
use App\Exports\ResortShopkeeperPaymentsExport;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon;
use Auth;
use Config;
use DB;

class ShopkeeperController extends Controller
{
    public $resort;
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    /**
     * Whether the current user (HR HOD, HR Excom, Finance HOD, Finance Excom) can change payment status.
     */
    protected function canUpdatePaymentStatus(): bool
    {
        $employee = $this->resort->getEmployee ?? null;
        if (!$employee) {
            return false;
        }
        $rankPosition = Common::getEmployeeRankPosition($employee);
        $position = $rankPosition['position'] ?? null;
        $rank = $rankPosition['rank'] ?? null;
        $allowedPositions = ['HR', 'Finance'];
        $allowedRanks = ['HOD', 'EXCOM'];
        return in_array($position, $allowedPositions) && in_array($rank, $allowedRanks);
    }

    public function index()
    {
        if(Common::checkRouteWisePermission('shopkeepers.create',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        $page_title ='Shopkeeper';
        $resort_id = $this->resort->resort_id;
        return view('resorts.payroll.shopkeeper.index',compact('page_title'));
    }

    public function create()
    {
        if(Common::checkRouteWisePermission('shopkeepers.create',config('settings.resort_permissions.create')) == false){

            if(Common::checkRouteWisePermission('shopkeepers.create',config('settings.resort_permissions.view'))){
                return redirect()->route('shopkeepers.index');
            }else{

                return abort(403, 'Unauthorized access');
            }
        }

        $page_title ='Create Shopkeeper';
        $resort_id = $this->resort->resort_id;
        $recentShopkeepers = Shopkeeper::where('resort_id', $resort_id)
            ->orderBy('updated_at', 'DESC')
            ->limit(5)
            ->get();
        return view('resorts.payroll.shopkeeper.create',compact('page_title','recentShopkeepers'));
    }

    public function list(Request $request)
    {
        // Was ungated — only index()/create() (the page loaders) checked the
        // 'shopkeepers.create' view tick; this ajax endpoint behind them did
        // not, so any portal user could still browse every shopkeeper by
        // hitting it directly.
        if (Common::checkRouteWisePermission('shopkeepers.create', config('settings.resort_permissions.view')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }

        if ($request->ajax()) {
            $resort_id = $this->resort->resort_id;
            $query = Shopkeeper::where('resort_id', $resort_id)
                ->orderBy('updated_at', 'DESC');

            if ($request->searchTerm && $request->searchTerm != '') {

                $query->where(function($q) use ($request) {
                    $q->where('name', 'like', '%'.$request->searchTerm.'%')
                          ->orWhere('email', 'like', '%'.$request->searchTerm.'%')
                          ->orWhere('contact_no', 'like', '%'.$request->searchTerm.'%');
                });
            }
            $tableData = $query->get();

            $edit_class = '';
            $delete_class = '';
            if(Common::checkRouteWisePermission('shopkeepers.create',config('settings.resort_permissions.edit')) == false){
                $edit_class = 'd-none';
            }
            if(Common::checkRouteWisePermission('shopkeepers.create',config('settings.resort_permissions.delete')) == false){
                $delete_class = 'd-none';
            }

            return datatables()->of($tableData)
            // Shop QA M5: new photos are StorageHelper paths, older ones bare file names.
            ->addColumn('photo_url', fn ($row) => $row->profile_photo ? $row->profilePhotoUrl() : null)
            // One combined Action column (View / Edit / Delete icon buttons)
            // instead of the old separate "view_more" text-button column —
            // presentation only, same $row->id driving every link/attribute.
            ->addColumn('action', function ($row) use ($edit_class, $delete_class) {
                $id = htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8');
                $viewUrl = e(route('resort.shopkeeper.payments', ['id' => $row->id]));
                $viewBtn = '<a href="' . $viewUrl . '" class="sk-ico view" title="View"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg></a>';
                $editBtn = $edit_class === 'd-none' ? '' : '<button type="button" class="sk-ico edit edit-row-btn" title="Edit" data-shopkeeper-id="' . $id . '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg></button>';
                $delBtn = $delete_class === 'd-none' ? '' : '<button type="button" class="sk-ico del delete-row-btn" title="Delete" data-shopkeeper-id="' . $id . '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/></svg></button>';
                $switchBtn = $edit_class === 'd-none' ? '' : '<button type="button" class="sk-ico switch-row-btn" title="' . ($row->is_active ? 'Switch off' : 'Switch on') . '" data-active="' . (int) $row->is_active . '" data-shopkeeper-id="' . $id . '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v9M6.3 6.3a8 8 0 1 0 11.4 0"/></svg></button>';
                return '<div class="sk-acts">' . $viewBtn . $editBtn . $switchBtn . $delBtn . '</div>';
            })
            // escapeColumns(['action']) previously meant "escape (break)
            // the action column's HTML" — yajra's default is '*' (escape
            // everything), and listing a column here adds it to the
            // escape set rather than exempting it. escapeColumns([])
            // is the "allow HTML" pattern already used correctly
            // elsewhere in this codebase (e.g. Admin\AdminController).
            ->escapeColumns([])
            ->make(true);
        }
    }

    public function store(Request $request)
    {
        // Was ungated — any portal user could register a new shopkeeper
        // (with a generated login) regardless of the create() page's own tick.
        if (Common::checkRouteWisePermission('shopkeepers.create', config('settings.resort_permissions.create')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }

        $resort_id = $this->resort->resort_id;
        $validator = Validator::make($request->all(),
        [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
            'contact_no' => 'required|string|regex:/^\+?[0-9]{7,15}$/',
        ],
        [
            'name.required' => 'Please enter name',
            'email.required' => 'Please enter email',
             'contact_no.required' => 'Please enter contact no'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        $generatedPassword = Str::random(10); // Generate a 10-character random string
        // Hash the password before saving it to the database
        $hashedPassword = Hash::make($generatedPassword);
        // Compare against the same normalized form now being stored below —
        // otherwise a differently-cased duplicate ("John@Example.com" vs a
        // stored "john@example.com") would slip past this check.
        // QA L1: shopkeepers.email is unique across every organization (DB key) — check globally,
        // case-insensitively, instead of hitting the unique key with a 500.
        $check = Shopkeeper::whereRaw('LOWER(email) = ?', [strtolower(trim($request->email))])
            ->first();
        if($check) {
            return response()->json(['success' => false, 'msg' => 'Shopkeeper with this email already exists.']);
        }

        $shopkeeper = Shopkeeper::create([
            'resort_id' => $resort_id,
            'name' => $request->name,
            // Normalized the same way inlineUpdate() below now does —
            // previously this saved the raw value while inlineUpdate() ran
            // ucwords() on it, so a shopkeeper's stored email depended on
            // whether it was set at creation or edited afterward.
            'email' => strtolower(trim($request->email)),
            'password'=> $hashedPassword,
            'contact_no' => $request->contact_no,
        ]);

        if($shopkeeper)
        {
            // Security hardening (S4): the registration email sends this
            // generated password in plaintext — force a change at first
            // login. Direct property assignment, not mass assignment.
            $shopkeeper->must_change_password = true;
            $shopkeeper->save();
            $shopkeeper->sendShopkeeperRegistrationEmail($shopkeeper, $generatedPassword);
        }

        return response()->json([
            'success' => true,
            'msg' => 'Shopkeeper Created Successfully and login credentials sent to shopkeeper.',
            'redirect_url' => route('shopkeepers.index')
        ]);
    }

    public function inlineUpdate(Request $request, $id)
    {
        // Was ungated — list()'s edit button is hidden client-side without
        // the edit tick, but this endpoint itself accepted the call from
        // anyone regardless.
        if (Common::checkRouteWisePermission('shopkeepers.create', config('settings.resort_permissions.edit')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.']);
        }

        // Find the division by ID
        $shopkeeper = Shopkeeper::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();

        if (!$shopkeeper) {
            return response()->json(['success' => false, 'message' => 'shopkeeper not found.']);
        }

        // Validate incoming request
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
            'contact_no' => 'required|string|regex:/^\+?[0-9]{7,15}$/',
        ]);

        if (Shopkeeper::whereRaw('LOWER(email) = ?', [strtolower(trim($request->input('email')))])->where('id', '!=', $shopkeeper->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Shopkeeper with this email already exists.']);
        }

        try {
            // Update the division's attributes
            $shopkeeper->name = $request->input('name');
            // Was ucwords() — for a typical no-space email that just
            // capitalizes the first character (john@example.com ->
            // John@example.com). Normalized to lowercase instead, matching
            // store() above.
            $shopkeeper->email = strtolower(trim($request->input('email')));
            $shopkeeper->contact_no = $request->input('contact_no');
            
            // Save the changes
            $shopkeeper->save();

            // Return a JSON response
            return response()->json(['success' => true, 'message' => 'Shopkeeper updated successfully.']);
        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );
      
            return response()->json(['success' => false, 'message' => 'Failed to update shopkeeper.']);
        }
    }

    /** Shop N5: a switched-off shopkeeper can't sign in or sell. Purchases stay and are still deducted. */
    public function switchActive(Request $request, $id)
    {
        if (Common::checkRouteWisePermission('shopkeepers.create', config('settings.resort_permissions.edit')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $request->validate(['active' => 'required|boolean']);
        $shopkeeper = Shopkeeper::where('id', $id)->where('resort_id', $this->resort->resort_id)->firstOrFail();
        $shopkeeper->is_active = $request->boolean('active');
        $shopkeeper->save();

        return response()->json(['success' => true, 'message' => $shopkeeper->is_active ? 'Shopkeeper switched on.' : 'Shopkeeper switched off. They can no longer sign in or sell.']);
    }

    public function destroy($id)
    {
        // Was ungated — same gap as inlineUpdate() above, matched to the
        // delete tick list()'s own delete button already checks client-side.
        if (Common::checkRouteWisePermission('shopkeepers.create', config('settings.resort_permissions.delete')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.']);
        }

        try {
            $shopkeeper = Shopkeeper::where('id', $id)->where('resort_id', $this->resort->resort_id)->firstOrFail();
            // Shop rule 7 / QA H3: never erase a shopkeeper with purchases (they may still be owed and deducted).
            if (Payment::where('shopkeeper_id', $shopkeeper->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'This shopkeeper has purchases, so they cannot be deleted. Switch them off instead.']);
            }
            $shopkeeper->delete();

            return response()->json(['success' => true, 'message' => 'Shopkeeper deleted successfully.']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete shopkeeper.']);
        }
    }

    public function payments($id)
    {
        // Was ungated — any portal user could open any shopkeeper's full
        // payment history by id.
        if (Common::checkRouteWisePermission('shopkeepers.create', config('settings.resort_permissions.view')) == false) {
            abort(403, 'Unauthorized access');
        }

        $resort_id = $this->resort->resort_id;
        $shopkeeper = Shopkeeper::where('id', $id)->where('resort_id', $resort_id)->firstOrFail();
        $page_title = 'Payments - ' . $shopkeeper->name;
        $canUpdatePaymentStatus = $this->canUpdatePaymentStatus();
        return view('resorts.payroll.shopkeeper.payments', compact('page_title', 'shopkeeper', 'canUpdatePaymentStatus'));
    }

    public function paymentsList(Request $request, $id)
    {
        if (!$request->ajax()) {
            return redirect()->route('shopkeepers.index');
        }
        // Was ungated — same gap as payments() above, this is the ajax
        // behind that page.
        if (Common::checkRouteWisePermission('shopkeepers.create', config('settings.resort_permissions.view')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $resort_id = $this->resort->resort_id;
        $shopkeeper = Shopkeeper::where('id', $id)->where('resort_id', $resort_id)->firstOrFail();

        $searchTerm = $request->searchTerm;
        // Month filter (current year only, per the dropdown) replaces the old
        // date-range picker, which defaulted to the current month and
        // silently hid every payment outside it — e.g. a shopkeeper with
        // 14 real Consented/Paid payments across the last several months
        // only ever saw the 1 that happened to land in the current month.
        $startDate = null;
        $endDate = null;
        // QA L3: the year is selectable (was always the current year).
        $year = $request->filled('year') ? (int) $request->year : now()->year;
        if ($request->filled('month')) {
            $monthDate = Carbon::createFromDate($year, (int) $request->month, 1);
            $startDate = $monthDate->copy()->startOfMonth()->format('Y-m-d');
            $endDate = $monthDate->copy()->endOfMonth()->format('Y-m-d');
        } elseif ($request->filled('year')) {
            $startDate = $year . '-01-01';
            $endDate = $year . '-12-31';
        }

        // Only approved consent: Consented, Paid, Partial Paid (exclude Pending Consent, Rejected, Pending)
        $tableData = Payment::join('employees as e', 'e.id', '=', 'payments.emp_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->leftJoin('products as p', 'p.id', '=', 'payments.product_id')
            ->where('payments.shopkeeper_id', $shopkeeper->id)
            ->whereIn('payments.status', ['Consented', 'Paid', 'Partial Paid']);

        if ($searchTerm) {
            $tableData->where(function ($query) use ($searchTerm) {
                $query->where('payments.price', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('payments.product_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('payments.quantity', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('ra.first_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('ra.last_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('payments.status', 'LIKE', "%{$searchTerm}%");
            });
        }
        if (!empty($startDate) && !empty($endDate)) {
            $tableData->whereBetween('payments.purchased_date', [$startDate, $endDate]);
        }

        // payments.price is stored in the product's own currency (MVR or
        // USD) — a blind SUM() mixes the two. Normalize each row to USD
        // before summing so the frontend's formatAmount($total, 'USD') call
        // isn't fed a raw MVR value it then mislabels as USD.
        //
        // "Payable" means still owed — Paid rows are already settled and
        // must not count toward it (the table above still lists them for
        // history; only this total excludes them).
        // QA L3 / C1: the amount still owed (price - cash - payroll - settled), in each purchase's own currency.
        $usdToMvrRate = Common::getUsdToMvrRate();
        $totalAmount = (clone $tableData)
            ->where('payments.status', '!=', 'Paid')
            ->select('payments.price', 'payments.cash_paid', 'payments.payroll_deducted', 'payments.settled_amount', 'payments.currency')
            ->get()
            ->sum(function ($row) use ($usdToMvrRate) {
                $owed = max(0, $row->price - $row->cash_paid - $row->payroll_deducted - $row->settled_amount);
                return Payment::toUsd($owed, $row->currency, $usdToMvrRate);
            });

        $tableData = $tableData->orderBy('payments.updated_at', 'DESC')
            ->select([
                'payments.*',
                'ra.first_name',
                'ra.last_name',
                'e.Emp_id',
                DB::raw('COALESCE(payments.product_name, p.name) as product_name'),
                'payments.currency as product_currency_type',
                'e.Admin_Parent_id',
            ])
            ->get();

        $canUpdatePaymentStatus = $this->canUpdatePaymentStatus();

        return datatables()->of($tableData)
            ->with('total_amount', $totalAmount)
            ->with('can_update_payment_status', $canUpdatePaymentStatus)
            ->addColumn('checkbox', function ($row) use ($canUpdatePaymentStatus) {
                $canCheck = $canUpdatePaymentStatus && in_array($row->status, ['Consented', 'Partial Paid']);
                if (!$canCheck) {
                    return '—';
                }
                return '<input type="checkbox" class="sk-chk payment-row-checkbox" data-payment-id="' . (int) $row->id . '" aria-label="Select row">';
            })
            ->addColumn('currency_type', function ($row) {
                $ct = $row->product_currency_type ?? 'USD';
                return $ct === 'MVR' ? 'MVR' : 'Dollar';
            })
            ->addColumn('name', function ($row) {
                // getResortUserPicture() looks up by resort_admins.id, not a
                // raw profile_picture filename — that lookup always failed,
                // falling back to the default picture for every employee.
                // Always resolves to at least the app's generic silhouette
                // default, so only treat it as a real photo when it differs
                // from that default — otherwise fall back to initials
                // rather than showing the generic placeholder.
                if (!($row->first_name && $row->last_name)) {
                    return '—';
                }
                $fullName = trim($row->first_name . ' ' . $row->last_name);
                $parts = preg_split('/\s+/', $fullName);
                $initials = strtoupper(($parts[0][0] ?? '') . (isset($parts[1]) ? $parts[1][0] : '')) ?: '?';
                $photo = Common::getResortUserPicture($row->Admin_Parent_id);
                if ($photo === url(config('settings.default_picture'))) {
                    $photo = null;
                }
                $img = $photo ? '<img src="' . e($photo) . '" alt="' . e($fullName) . '" onerror="this.remove()">' : '';
                return '<div class="sk-nm"><span class="sk-av"><span class="sk-av-fallback">' . e($initials) . '</span>' . $img . '</span><span class="sk-t">' . e($fullName) . '</span></div>';
            })
            ->addColumn('product', function ($row) {
                return $row->product_name;
            })
            ->editColumn('purchased_date', function ($row) {
                return $row->purchased_date ? \Carbon\Carbon::parse($row->purchased_date)->format('d M Y') : '—';
            })
            ->addColumn('status', function ($row) {
                // Only Consented/Paid/Partial Paid ever reach this table
                // (the query above already filters to those three), but
                // keep a neutral fallback for any unexpected value rather
                // than assuming the list can never widen.
                $pills = [
                    'Paid' => 'paid',
                    'Consented' => 'consented',
                    'Partial Paid' => 'partial',
                ];
                $pillClass = $pills[$row->status] ?? 'neutral';
                return '<span class="sk-pill ' . $pillClass . '"><span class="sk-dot"></span>' . e($row->status) . '</span>';
            })
            ->escapeColumns([])
            ->make(true);
    }

    public function paymentsExport(Request $request, $id)
    {
        // Was ungated — any portal user could download a shopkeeper's full
        // payment-history spreadsheet.
        if (Common::checkRouteWisePermission('shopkeepers.create', config('settings.resort_permissions.view')) == false) {
            abort(403, 'Unauthorized access');
        }

        $resort_id = $this->resort->resort_id;
        $shopkeeper = Shopkeeper::where('id', $id)->where('resort_id', $resort_id)->firstOrFail();

        $startDate = null;
        $endDate = null;
        $year = $request->filled('year') ? (int) $request->query('year') : now()->year;
        if ($request->filled('month')) {
            $monthDate = Carbon::createFromDate($year, (int) $request->query('month'), 1);
            $startDate = $monthDate->copy()->startOfMonth()->format('Y-m-d');
            $endDate = $monthDate->copy()->endOfMonth()->format('Y-m-d');
        } elseif ($request->filled('year')) {
            $startDate = $year . '-01-01';
            $endDate = $year . '-12-31';
        }
        $searchTerm = $request->query('search_term');

        $export = new ResortShopkeeperPaymentsExport($shopkeeper->id, $startDate, $endDate, $searchTerm);
        $filename = 'shopkeeper-payments-' . $shopkeeper->id . '-' . date('Y-m-d-His') . '.xlsx';

        return Excel::download($export, $filename);
    }

    public function bulkUpdatePaymentStatus(Request $request)
    {
        // Shop rule 4 / QA H2: HR "Settle" records the amount (the outstanding balance), how it was
        // settled and a note; Paid follows from cash + payroll + settled covering the price.
        $request->validate([
            'payment_ids' => 'required|array',
            'payment_ids.*' => 'required|integer|exists:payments,id',
            'settle_method' => 'required|in:Cash at office,Bank transfer,Written off,Other',
            'settle_note' => 'required|string|max:500',
        ]);

        if (!$this->canUpdatePaymentStatus()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized. Only HR/Finance HOD or Excom can update.'], 403);
        }

        $resort_id = $this->resort->resort_id;

        // Get payments before update to send notifications
        $payments = Payment::whereIn('id', $request->payment_ids)
            ->whereHas('shopKeeper', fn ($q) => $q->where('resort_id', $resort_id))
            ->whereIn('status', ['Consented', 'Partial Paid'])
            ->with(['shopKeeper', 'employee.resortAdmin'])
            ->get();

        $updated = 0;
        DB::transaction(function () use ($payments, $request, &$updated) {
            foreach ($payments as $p) {
                $row = Payment::whereKey($p->id)->whereIn('status', ['Consented', 'Partial Paid'])->lockForUpdate()->first();
                if (!$row) {
                    continue;
                }
                $owed = max(0, round($row->price - $row->cash_paid - $row->payroll_deducted - $row->settled_amount, 2));
                $row->settled_amount = round((float) $row->settled_amount + $owed, 2);
                $row->settle_method = $request->settle_method;
                $row->settle_note = $request->settle_note;
                $row->settled_by = $this->resort->id;
                $row->settled_at = now();
                $row->status = 'Paid';
                $row->save();
                $p->settled_now = $owed;
                $updated++;
            }
        });
        $payments = $payments->filter(fn ($p) => isset($p->settled_now));

        // Create notifications for shopkeepers
        foreach ($payments->groupBy('shopkeeper_id') as $shopkeeperId => $shopPayments) {
            $empNames = $shopPayments->map(fn($p) => $p->employee->resortAdmin->first_name ?? 'Employee')->unique()->implode(', ');
            $totals = $shopPayments->groupBy(fn ($p) => $p->currency ?: 'USD')
                ->map(fn ($rows, $cur) => $cur . ' ' . number_format($rows->sum('settled_now'), 2))->implode(' + ');
            \DB::table('resort_notifications')->insert([
                'resort_id' => $resort_id,
                'user_id' => $shopkeeperId,
                'module' => 'Staff Shop',
                'type' => 'Payment Approved',
                'message' => $shopPayments->count() . ' payment(s) totalling ' . $totals . ' settled (' . $request->settle_method . ') for ' . $empNames,
                'status' => 'unread',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Shop rule 9 / QA M3: the employee is told their purchase was settled.
        foreach ($payments as $p) {
            try {
                Common::notifyEmployees($resort_id, [(int) $p->emp_id], 'Staff shop purchase settled',
                    'Your purchase ' . ($p->product_name ?: 'from the staff shop') . " (order #{$p->order_id}) was settled by HR: "
                    . ($p->currency ?: 'USD') . ' ' . number_format($p->settled_now, 2) . " ({$request->settle_method}).",
                    'Payment Consent', $p->id);
            } catch (\Throwable $e) {
                \Log::warning('Shop settle notification failed: ' . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'message' => $updated . ' payment(s) settled and marked as Paid.',
            'updated_count' => $updated,
        ]);
    }
}