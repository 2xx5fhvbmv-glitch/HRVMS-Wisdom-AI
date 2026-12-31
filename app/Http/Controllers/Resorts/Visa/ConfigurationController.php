<?php

namespace App\Http\Controllers\Resorts\Visa;
use DB;
use Auth;
use Excel;
use Carbon\Carbon;
use App\Helpers\Common;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use  App\Models\VisaNationality;
use  App\Models\VisaFeeAmount;
use  App\Models\ResortBudgetCost;
use  App\Models\DepositRefound;
use App\Exports\VisaNationalityExport;
use App\Imports\VisaNationalityImport;
use App\Models\VisaConfigReminder;
use App\Models\VisaDocumentType;
use App\Models\VisaDocumentSegmentation;
use App\Models\VisaWallets;
use App\Models\VisaXpactAmounts;
use App\Models\VisaTransectionHistory;
use Illuminate\Support\Facades\Validator;

class ConfigurationController extends Controller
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
    public function index()
    {
        $page_title="Configuration";
        $nationality = config('settings.nationalities');
        // Removed: $ResortSiteSettings read of MVRtoDoller / DollertoMVR.
        // The value was fetched and immediately discarded (never passed to
        // the view) — dead code. Per the May 2026 FX-rate policy, MVRtoDoller
        // is deprecated anyway; consumers must derive via 1 / DollertoMVR.
        // Match the actual DB strings (hyphen variant, plus the existing typo
        // 'Recrutment Fee' which seed/admin entries use). Comparison happens
        // on LOWER(TRIM(...)), so each row hides regardless of casing/spacing.
        $hiddenFeeParticulars = [
            'recruitment fee',
            'recrutment fee',
            'relocation / luggage allowance',
            'ticket annual leave',
            'ticket - annual leave',
        ];
        $placeholders = implode(',', array_fill(0, count($hiddenFeeParticulars), '?'));
        $ResortBudgetCost = ResortBudgetCost::whereIn("details",["Xpat Only"])->where('status','active')->where('resort_id',$this->resort->resort_id)
            ->whereRaw("LOWER(TRIM(particulars)) NOT IN ({$placeholders})", $hiddenFeeParticulars)
            ->orderBy('updated_at', 'DESC')->get()
        ->map(function($i)
        {
            // Visa fees are shown/edited in MVR (kept permanently in MVR). A
            // legacy USD row is converted to MVR for display; MVR rows show as-is.
            $rate = (float) (\DB::table('resort_site_settings')->where('resort_id', $this->resort->resort_id)->value('DollertoMVR') ?: 15.42);
            if ($rate <= 0) { $rate = 15.42; }
            $i->New_Amount = in_array($i->amount_unit, ['$', 'USD'], true)
                ? round(((float) $i->amount) * $rate, 2)
                : (float) $i->amount;
            // Display-only label cleanup: strip the trailing "Test" from "Work
            // Visa Medical Test" so the UI shows "Work Visa Medical". The DB
            // row's particulars stays intact so downstream lookups
            // (Common::VisaRenewalCost etc.) continue to match.
            $i->DisplayParticulars = preg_replace('/\s+Test\b/i', '', $i->particulars);
            return  $i;
        });
    
        $DepositRefound = DepositRefound::where('resort_id',$this->resort->resort_id)->first();
        $visaReminder = VisaConfigReminder::where('resort_id',$this->resort->resort_id)->first();
        
        $VisaDocumentType = VisaDocumentType::where('resort_id',$this->resort->resort_id)->get();
        return view('resorts.Visa.config.index',compact('page_title','nationality','ResortBudgetCost','DepositRefound','visaReminder','VisaDocumentType'));
    }
    public function NationalityStore(Request $request)
    {
        $resortId = $this->resort->resort_id;
        $rules = [
            'nationality'   => ['required', 'array', 'min:1'],
            'nationality.*' => [
                'required',
                Rule::unique('visa_nationalities', 'nationality')
                    ->where(function ($query) use ($resortId) {
                        return $query->where('resort_id', $resortId);
                    }),
            ],
            'amt'           => ['required', 'array', 'min:1'],
            'amt.*'         => ['required', 'numeric', 'min:0'],
        ];
        
        $messages = [
            'nationality.*.unique' => 'The selected nationality already exists for this organization.',
            'nationality.*.required' => 'Please select a nationality.',
            'amt.*.required' => 'Please enter an amount.',
            'amt.*.numeric' => 'Amount must be a number.',
        ];
        
        // Validate the request
        $validator = Validator::make($request->all(), $rules, $messages);
        
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        
        DB::beginTransaction();
        try {
            // Process and save the data
            $nationalities = $request->nationality;
            $amounts = $request->amt;
            
            foreach ($nationalities as $key => $nationality) {
                    VisaNationality::create([
                    'resort_id' => $resortId,
                    'nationality' => $nationality,
                    'amt' => $amounts[$key],
                ]);
            }
            
            DB::commit();
            return response()->json([
                'success' => true,
                'msg' => 'Nationality added successfully',
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'msg' => 'Failed to add nationality',
            ], 500);
        }
    }
    public function NationalityIndex(Request $request)
    {
        $nationalitydata = VisaNationality::where('resort_id', $this->resort->resort_id)
            ->when($request->filled('search_text'), function ($query) use ($request) {
                $search = $request->input('search_text');
                $query->where(function ($q) use ($search) {
                    $q->where('nationality', 'like', "%{$search}%")
                      ->orWhere('amt', 'like', "%{$search}%");
                });
            })
            ->orderBy('id','desc')->get();

        if ($request->ajax())
        {
            return datatables()->of($nationalitydata)
                ->editColumn('nationality', function ($row) 
                {
                    return $row->nationality;
                })
                ->editColumn('Amount', function ($row) {
                    // Nationality deposit rates are held in MVR — label them so.
                    return Common::formatMvr($row->amt);
                })
                ->editColumn('Action', function ($row) 
                {
                    $id = base64_encode($row->id);
                    return '
                    <div  class="d-flex align-items-center">
                        <a href="javascript:void(0)" class="btn-tableIcon btnIcon-yellow me-1 edit-row-btn" data-del_cat_id="'.$row->nationality.'" data-amt="'.(float)$row->amt.'" data-cat-id="' . e($id) . '">
                            <i class="fa-solid fa-pen-to-square"></i>
                        </a>
                        <a href="javascript:void(0)" class="btn-tableIcon eb-icon-critical delete-row-btn" data-cat-id="' . e($id) . '">
                            <i class="fa-regular fa-trash-can"></i>
                        </a>
                    </div>';
                })      
                ->rawColumns(['nationality','Amount','Action'])
                ->make(true);
        }      
        $page_title="Configuration";
        $nationality = config('settings.nationalities');

        return view('resorts.Visa.config.natioanlityindex', compact('page_title','nationality'));
    }
    public function NationalityUpdate(request $request,$id)
    {
        $Main_id  =  base64_decode($request->Main_id);
        $Nationality  =  $request->Nationality;
        $Amount  =  $request->Amount;
        
        
        $resortId = $this->resort->resort_id;
        
        $rules = [
            'nationality' => [
                'required',
                Rule::unique('visa_nationalities', 'nationality')
                    ->where(function ($query) use ($resortId) {
                        return $query->where('resort_id', $resortId);
                    })
                    ->ignore($Main_id), // exclude current record from unique check
            ],
            'amt' => ['required', 'numeric', 'min:0'],
        ];
        $messages = [
            'nationality.unique' => 'The selected nationality already exists for this organization.',
            'nationality.required' => 'Please select a nationality.',
            'amt.required' => 'Please enter an amount.',
            'amt.numeric' => 'Amount must be a number.',
            'amt.min' => 'Amount cannot be negative.',
        ];
    
        $validator = Validator::make($request->all(), $rules, $messages);
    
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        $visa = VisaNationality::where('resort_id', $this->resort->resort_id)->findOrFail($Main_id);
        $visa->update([
            'nationality' => $request->nationality,
            'amt' => $request->amt,
        ]);
    
        return response()->json([
            'success' => true,
            'msg' => 'Visa nationality updated successfully.',
        ]);

    }
    public function Destroy($id)
    {
        $id = base64_decode($id);
        DB::beginTransaction();
        try
        {
            VisaNationality::where("id",$id)->where('resort_id', $this->resort->resort_id)->delete();
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Nationality Delete Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Delete  Nationality'], 500);
        }
    }
    public function Nationalityexport(Request $request) // Get method call
    {
        return Excel::download(new \App\Exports\VisaNationalityExport(), 'visa_nationalities.xlsx');

    }
    public function NationalityImport(Request $request) // Get method call
    {
      
        $validator = Validator::make($request->all(), [
            'nationality' => 'required|file|mimes:xls,xlsx',
        ], [
            'nationality.mimes' => 'The Benifit Grid file must be a type of: xls, xlsx.',
        ]);
        
        if ($validator->fails()) {
            return response()->json($validator->errors(), 400);
        }
        
        session()->forget('import_errors');
        $filePath = $request->file('nationality')->store('imports');

        // Step 4: Process the import synchronously
        // try {

            Excel::import(new VisaNationalityImport(), $filePath);
            // V-06: the uploaded spreadsheet was never cleaned up after import.
            \Storage::delete($filePath);
            $importErrors = session('import_errors');
            if (!empty($importErrors)) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Some rows could not be imported',
                    'errors' => $importErrors
                ], 422);
            }

            return response()->json([
                'success' => true,
                'msg' => "Visa Nationality Import Stored successfully"
            ]);
    }
    public function VisaAmtForm(Request $request)
    {

        $resortId = $this->resort->resort_id;

        $rules = [
            'amount'           => ['required', 'array', 'min:1'],
            'amount.*'         => ['required', 'numeric', 'min:0'],
        ];
        
        $messages = [
            'amount.*.required' => 'Please enter an amount.',
            'amount.*.numeric' => 'Amount must be a number.',
        ];
        
        // Validate the request
        $validator = Validator::make($request->all(), $rules, $messages);
                       

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $ids = $request->id;
        $amount = $request->amount;
        $nationality = $request->nationality;
        $AmountbeforExp = $request->AmountbeforExp;
        $AmountafterExp = $request->AmountafterExp;

        $displayCurrency = Common::getDisplayCurrency();

        foreach($ids as $k=>$id)
        {

            $amount1 = array_key_exists($k,$amount) ?  $amount[$k]:null;

            if(isset($amount1))
            {
                // Visa fees are stored in MVR (entered in MVR on the config
                // screen) — no MVR->USD conversion; stays MVR permanently.
                ResortBudgetCost::where('id',$id)->where('resort_id', $this->resort->resort_id)->update(['amount'=>$amount1,'amount_unit'=>'MVR']);
            }
        }
        DB::beginTransaction();
        try
        {
            if (!empty($request->nationality)) {
                $data = ["resort_id"=>$this->resort->resort_id,'nationality'=>$request->nationality,'AmountbeforExp'=>$request->AmountbeforExp,'AmountafterExp'=>$request->AmountafterExp];
                VisaFeeAmount::updateOrCreate(["resort_id"=>$this->resort->resort_id,'nationality'=>$request->nationality],$data);
            }
            DB::commit();
            return response()->json([
                'success' => true,
                'msg' => 'Visa Fees  Create or updated  successfully.',
            ]);


        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Update or Create Visa Fees'], 500);
        }

    }
    public function DepositRefundStore(Request $request)
    {

        $resortId = $this->resort->resort_id;
        $rules = [
                'initial_reminder'   => ['required', 'numeric'],
                'followup_reminder'   => ['required', 'numeric'],
            ];
        
        $messages = [
            'initial_reminder.required' => 'Please enter the initial reminder days.',
            'followup_reminder.required' => 'Please enter the follow-up reminder days.',
        ];
        
        $validator = Validator::make($request->all(), $rules, $messages);
        
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        DB::beginTransaction();
        try 
        {

                DepositRefound::updateorCreate(['resort_id' =>$this->resort->resort_id],
                                    [
                                        'resort_id'         =>$this->resort->resort_id,
                                        "initial_reminder"  =>$request->initial_reminder,
                                        "followup_reminder" =>$request->followup_reminder
                                    ]);
                DB::commit();
                return response()->json([
                    'success' => true,
                    'msg' => 'Deposit Refound Updated Successfully.',
                ]);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Update Deposit Refound'], 500);
        }
    }
    public function Reminderalert(Request $request)
    {
        DB::beginTransaction();
        try 
        {
                $visaReminder = VisaConfigReminder::where('resort_id',$this->resort->resort_id)->first();
                if(!isset( $visaReminder))
                {
                    $visaReminder = new VisaConfigReminder();
                }
                $visaReminder->resort_id =  $this->resort->resort_id;
                if($request->Work_Permit_Fee_reminder =="on")
                {
                    $visaReminder->Work_Permit_Fee =  $request->Work_Permit_Fee;
                    $visaReminder->Work_Permit_Fee_reminder =   "Active";
                }
                else
                {
                    $visaReminder->Work_Permit_Fee_reminder =  "InActive";
                }
                if($request->Slot_Fee_reminder =="on")
                {
                    $visaReminder->Slot_Fee =  $request->Slot_Fee;
                    $visaReminder->Slot_Fee_reminder = "Active";
                }
                else
                {
                    $visaReminder->Slot_Fee_reminder =  "InActive";
                }
                if($request->Insurance_reminder =="on")
                {
                    $visaReminder->Insurance =  $request->Insurance;
                    $visaReminder->Insurance_reminder =    "Active";
                }
                else
                {
                    $visaReminder->Insurance_reminder =  "InActive";
                }
                if($request->Medical_reminder =="on")
                {
                    $visaReminder->Medical =  $request->Medical;
                    $visaReminder->Medical_reminder =   "Active";
                }
                else
                {
                    $visaReminder->Medical_reminder =  "InActive";
                }
                if($request->Visa_reminder =="on")
                {
                    $visaReminder->Visa =  $request->Visa;
                    $visaReminder->Visa_reminder =   "Active";
                }
                else
                {
                    $visaReminder->Visa_reminder =  "InActive";
                }
                if($request->Passport_reminder =="on")
                {
                    $visaReminder->Passport =  $request->Passport;
                    $visaReminder->Passport_reminder =  "Active";
                }
                else
                {
                    $visaReminder->Passport_reminder =  "InActive";
                }
                $visaReminder->save();
                DB::commit();

                // Reminder thresholds affect every employee's visa/passport/fee
                // reminder schedule resort-wide — HR (the role that configures
                // and relies on these reminders) previously got no notice a
                // change was made.
                $hrIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
                if (!empty($hrIds)) {
                    try {
                        Common::notifyEmployees(
                            $this->resort->resort_id,
                            $hrIds,
                            'Visa Reminder Settings Updated',
                            'Visa/passport/fee reminder threshold settings were updated.',
                            'Visa',
                            $visaReminder->id
                        );
                    } catch (\Exception $e) {
                        \Log::warning('Visa reminder-config notification failed: ' . $e->getMessage());
                    }
                }

                return response()->json([
                    'success' => true,
                    'msg' => 'Expiry Date Updated Successfully.',
                ]);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Update Expiry Date'], 500);
        }
    }
    public function DocumentTypeIndex(Request $request)
    {
        $visaDocument = VisaDocumentType::where('resort_id', $this->resort->resort_id);
        if ($request->ajax()) 
        {
            return datatables()->of($visaDocument)
                    ->orderColumn('id', 'id $1') 
                    ->editColumn('DocumentName', function ($row) 
                    {
                        return $row->documentname;
                    })
                    ->editColumn('Action', function ($row) {
                        $id = base64_encode($row->id);
                        return '
                            <div class="d-flex align-items-center">
                                <a href="javascript:void(0)" class="btn-tableIcon btnIcon-yellow me-1 edit-row-btn" data-del_cat_id="' . $row->documentname . '" data-cat-id="' . e($id) . '">
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </a>
                                <a href="javascript:void(0)" class="btn-tableIcon eb-icon-critical delete-row-btn" data-cat-id="' . e($id) . '">
                                    <i class="fa-regular fa-trash-can"></i>
                                </a>
                            </div>';
                    })
                    ->rawColumns(['Action'])
                    ->make(true);
        }      
    }
    public function DocumentType(Request $request)
    {
        $rules = [
            'documentname' => [
                'required',
                Rule::unique('visa_document_types')->where(function ($query) {
                    return $query->where('resort_id', $this->resort->resort_id);
                })
            ]
        ];
        
        $messages = [
            'documentname.required' => 'Plase enter document name.',
            'documentname.unique' => 'document name already exists for this organization.',
        ];
        $validator = Validator::make($request->all(), $rules, $messages);
        $documentname =  $request->documentname;
        if ($validator->fails()) 
        {
            return response()->json(['success' => false,'msg' => 'Validation failed','errors' => $validator->errors()], 422);
        }
        DB::beginTransaction();
        try 
        {
            VisaDocumentType::create([
                                        'resort_id'         =>$this->resort->resort_id,
                                        "documentname" =>$request->documentname
                                    ]);
                                            DB::commit();
                return response()->json([
                                            'success' => true,
                                            'msg' => 'Docuemt Type Created Successfully.',
                                        ]);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Create Docuemt Type'], 500);
        }
    }
    public function DocumentTypeUpdate(Request $request,$id)
    {
        $Main_id  =  base64_decode($request->Main_id);
        $documentname  =  $request->documentname;
        
        
        $resortId = $this->resort->resort_id;
        
        $rules = [
            'documentname' => [
                'required',
                Rule::unique('visa_document_types', 'documentname')
                    ->where(function ($query) use ($resortId) {
                        return $query->where('resort_id', $resortId);
                    })
                    ->ignore($Main_id), // exclude current record from unique check
            ],
        ];
        $messages = [
            'documentname.unique' => 'The selected Document Name already exists for this organization.',
            'documentname.required' => 'Please Enter Document name',
           
        ];
    
        $validator = Validator::make($request->all(), $rules, $messages);
    
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        $visa = VisaDocumentType::where('resort_id', $this->resort->resort_id)->findOrFail($Main_id);
        $visa->update([
            'documentname' => $request->documentname,
        ]);
    
        return response()->json([
            'success' => true,
            'msg' => 'Document Type  updated successfully.',
        ]);

    }
    public function DocumentTypeDelete($id)
    {
        $id = base64_decode($id);
        DB::beginTransaction();
        try
        {
            VisaDocumentType::where("id",$id)->where('resort_id', $this->resort->resort_id)->delete();
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Document Type Type Delete Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Delete Wallet Type'], 500);
        }
    }
    // Document Segmentation feature retired — UI and route disabled.
    // Kept for reference in case the segmentation flow is wired up later.
    /*
    public function DocumentSegmentationStore(Request $request)
    {
        $resortId = $this->resort->resort_id;
        $rules = [
            'document_id'   => ['required', 'array', 'min:1'],
            'DocumentName.*' => [
                'required',
                Rule::unique('visa_document_segmentations', 'DocumentName')
                    ->where(function ($query) use ($resortId) {
                        return $query->where('resort_id', $resortId);
                    }),
            ],
            'document_id'           => ['required', 'array', 'min:1'],
            'document_id.*'         => ['required', 'numeric', 'min:0'],
        ];
        $messages = [
            'document_id.*.unique' => 'The selected nationality already exists for this organization.',
            'document_id.*.required' => 'Please select a nationality.',
            'DocumentName.*.required' => 'Please enter an amount.',
        ];

        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();
        try {
            $VisaDocumentType = $request->document_id;
            $DocumentName = $request->DocumentName;

            foreach ($VisaDocumentType as $key => $type) {
                VisaDocumentSegmentation::create([
                    'resort_id' => $resortId,
                    'DocumentName' => $DocumentName[$key],
                    'document_id' => $type,
                ]);
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'msg' => 'Document Segmentiation added successfully',
            ], 200);
        } catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'msg' => 'Failed to add Document Segmentiation',
            ], 500);
        }
    }
    */
    public function VisaWalletsStore(Request $request) 
    {

        

          $rules = [
            'WalletName' => [
                'required',
                Rule::unique('visa_wallets')->where(function ($query) {
                    return $query->where('resort_id', $this->resort->resort_id);
                })
            ],
            'Amt' => 'required|numeric|min:0', // H9: was not validated
        ];
        
        $messages = [
            'WalletName.required' => 'Plase enter Wallet name.',
            'Amt.required' => 'Plase enter Wallet Amount.',
            'WalletName.unique' => 'Wallet name already exists for this organization.',
        ];
        $validator = Validator::make($request->all(), $rules, $messages);

        $WalletName =  $request->WalletName;

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        DB::beginTransaction();
        try 
        {
                $wallet = VisaWallets::create(['resort_id' =>$this->resort->resort_id,"WalletName" =>ucfirst($request->WalletName),"Amt"=>round((float) $request->Amt, 2)]);
                if ((float) $wallet->Amt != 0.0) {
                    // Opening balance typed by hand: logged like any manual change (rule 2).
                    VisaTransectionHistory::logAdjustment($wallet, 0.0, (float) $wallet->Amt, 'Opening balance', $this->resort);
                }
                VisaXpactAmounts::updateOrCreate(['resort_id' => $this->resort->resort_id, 'Xpact_WalletName' => ucfirst($request->WalletName)]);
                DB::commit();
                return response()->json(['success' => true,'msg' => 'Wallet Type Created Successfully.', ]);
         }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Create Wallet Type'], 500);
        }
    }
    public function WalletIndex(Request $request)
    {
        $visaWallets = VisaWallets::where('resort_id', $this->resort->resort_id);

        if ($request->ajax()) {
            return datatables()->of($visaWallets)
                ->editColumn('WalletName', function ($row) {
                    return $row->WalletName;
                })
                ->editColumn('Amount', function ($row) {
                    // Return as-is for numeric sorting; or format if sorting is disabled
                    return $row->Amt;
                })
                ->editColumn('Action', function ($row) {
                    $id = base64_encode($row->id);
                    return '
                    <div class="d-flex align-items-center">
                        <a href="javascript:void(0)" class="btn-tableIcon btnIcon-yellow me-1 edit-row-btn" data-del_cat_id="'.$row->WalletName.'" data-cat-id="' . e($id) . '">
                            <i class="fa-solid fa-pen-to-square"></i>
                        </a>
                        <a href="javascript:void(0)" class="btn-tableIcon eb-icon-critical delete-row-btn" data-cat-id="' . e($id) . '">
                            <i class="fa-regular fa-trash-can"></i>
                        </a>
                    </div>';
                })
                ->rawColumns(['WalletName', 'Amount', 'Action'])
                ->make(true);
        }
    }
    public function UpdateWallet(Request $request,$id)
    {
       
        $Main_id  =  base64_decode($request->Main_id);
        $WalletName  =  $request->WalletName;
        $resortId = $this->resort->resort_id;
        $rules = [
            'WalletName' => [
                'required',
                Rule::unique('visa_wallets', 'WalletName')
                    ->where(function ($query) use ($resortId) {
                        return $query->where('resort_id', $resortId);
                    })
                    ->ignore($Main_id), // exclude current record from unique check
            ],
        ];
        $messages = [
            'WalletName.unique' => ' Wallet Name already exists for this organization.',
            'WalletName.required' => 'Please Enter Wallet name',
            'Amt.required' => 'Please Enter Wallet Amount',
           
        ];
        $rules['Amt'] = 'required|numeric|min:0'; // H9: was saved unchecked (negative too)
    
        $validator = Validator::make($request->all(), $rules, $messages);
    
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'msg' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        // Rule 2 (H9): the balance may be typed by hand to match the Xpat portal, but
        // every change is logged with the old and new figure, who and why.
        $newAmt = round((float) $request->Amt, 2);
        $reason = trim((string) $request->reason);
        DB::beginTransaction();
        try {
            $visa = VisaWallets::where('resort_id', $this->resort->resort_id)->lockForUpdate()->findOrFail($Main_id);
            $oldAmt = round((float) $visa->Amt, 2);
            if ($oldAmt !== $newAmt && $reason === '') {
                DB::rollBack();
                return response()->json(['success' => false, 'msg' => 'Validation failed',
                    'errors' => ['reason' => ['Please give a reason for changing the balance.']]], 422);
            }
            $visa->update([
                'WalletName' => ucfirst($request->WalletName),
                'Amt' => $newAmt,
            ]);
            if ($oldAmt !== $newAmt) {
                VisaTransectionHistory::logAdjustment($visa, $oldAmt, $newAmt, $reason, $this->resort);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                return response()->json(['success' => false, 'msg' => 'Wallet not found.'], 404);
            }
            \Log::warning('Visa wallet update failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Failed to update the wallet.'], 500);
        }
    
        return response()->json([
            'success' => true,
            'msg' => 'Wallet Type  updated successfully.',
        ]);

    }
    public function WalletDestroy($id)
    {
        $id = base64_decode($id);
        DB::beginTransaction();
        try
        {
            // H9: a wallet with history is kept, so its transfers and refunds still
            // name it.
            $inUse = VisaTransectionHistory::where('resort_id', $this->resort->resort_id)
                ->where(fn ($q) => $q->where('to_wallet', $id)->orWhere('from_wallet', $id))->exists();
            if ($inUse) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This wallet has transactions in its history, so it cannot be deleted.'], 422);
            }
            VisaWallets::where("id",$id)->where('resort_id', $this->resort->resort_id)->delete();
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Wallet Type Delete Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Delete Wallet Type'], 500);
        }
    }
}
