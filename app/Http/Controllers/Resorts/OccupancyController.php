<?php
namespace App\Http\Controllers\Resorts;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Validator;
use  App\Models\Occuplany;
use Auth;
use Carbon;
use DateTime;
use DatePeriod;
use DateInterval;
use DB;
use App\Models\Resort;
use App\Jobs\ImportOccupancyJob;
use App\Imports\OccupnacyImport;
use Maatwebsite\Excel\Facades\Excel;
use App\Helpers\Common;
class OccupancyController extends Controller
{
    protected $Authdata ='';
    public function __construct()
    {
        $this->Authdata = Auth::guard('resort-admin')->user();
        if(!$this->Authdata) return;

        // W-03: the occupancy forecast that drives staffing numbers — HR/Finance only.
        if (Common::budgetAccessLevel() !== 'full') {
            abort(403, 'Unauthorized access');
        }
    }
    public function storeOccupancy(Request $request)
    {
        // Validate incoming request
        //   dd($request->all());
        // WFP audit M3 (rule 6): a real date, 0-100%, room counts 0 or more and occupied never above total.
        $validator = Validator::make($request->all(),[
            'occupancydate' => 'required|date',
            'occupancyinPer' => 'required|numeric|between:0,100',
            'occupancytotalRooms' => 'nullable|integer|min:0|required_with:occupancyOccupiedRooms',
            'occupancyOccupiedRooms' => 'nullable|integer|min:0|lte:occupancytotalRooms',
        ], [
            'occupancyOccupiedRooms.lte' => 'Occupied rooms cannot be more than the total rooms.',
            'occupancydate.required' => 'The occupancy date is required.',
            'occupancyinPer.required' => 'The occupancy percentage is required.',
            // 'occupancytotalRooms.required' => 'The total number of rooms is required.',
            // 'occupancyOccupiedRooms.required' => 'Please specify whether the Occupied.',
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors(), 400);
        }
        try
        {
            $Occuplany =  Occuplany::updateOrCreate(
            [
                'resort_id' =>$this->Authdata->resort_id, // Unique attribute to identify the record
                'occupancydate' => date("Y-m-d", strtotime($request->occupancydate)) // Unique attribute to identify the record
            ],
            [
                'occupancydate' => date("Y-m-d", strtotime($request->occupancydate)), // L2: was "y-m-d" (two-digit year)
                // M3: with room counts the percentage comes from them, not from the typed value.
                'occupancyinPer' => ($request->filled('occupancytotalRooms') && (int) $request->occupancytotalRooms > 0 && $request->filled('occupancyOccupiedRooms'))
                    ? round($request->occupancyOccupiedRooms / $request->occupancytotalRooms * 100, 2)
                    : $request->occupancyinPer,
                'resort_id' => $this->Authdata->resort_id,
                'occupancytotalRooms' => $request->occupancytotalRooms,
                'occupancyOccupiedRooms' => $request->occupancyOccupiedRooms
            ]);
            $occupancies = Occuplany::where('resort_id', $this->Authdata->resort_id)->where('id', $Occuplany->id)->first(['id','occupancyinPer','occupancydate','occupancytotalRooms','occupancyOccupiedRooms']); // audit run-4: find()->first() returned the table's first row (any resort)
            $RoomsAvailable = $occupancies->occupancytotalRooms - $occupancies->occupancyOccupiedRooms;
            $OccuplanyPercentage = $occupancies->occupancyinPer;
            
            $response['success'] = true;
            $response['data'] = [$RoomsAvailable,$OccuplanyPercentage];
            $response['updated_id'] =$Occuplany->id;
            $response['msg'] ="occupancy saved successfully";
            return response()->json($response);
        }
        catch(\Exception $e)
        {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            $response['success'] = false;
            $response['msg'] = $e->getMessage();
            return response()->json($response);
        }
    }
    public function getOccupancyData(Request $request)
    {
        // Retrieve the direction (next or previous) and the current date
        // WFP audit L1: an unknown direction or date was an "Undefined variable $date" 500.
        $v = Validator::make($request->all(), ['direction' => 'required|in:next,previous', 'currentDate' => 'required|date']);
        if ($v->fails()) {
            return response()->json(['success' => false, 'message' => $v->errors()->first()], 422);
        }
        $direction = $request->input('direction');
        $currentDate = $request->input('currentDate');

        // Fetch occupancy data based on direction (next/previous day)
        if ($direction === 'next') {
            $date = \Carbon\Carbon::parse($currentDate)->addDay();
        } else if ($direction === 'previous') {
            $date = \Carbon\Carbon::parse($currentDate)->subDay();
        }

        // Fetch your occupancy data for the new date (Example: Query the DB)
        // Assuming you have an `occupancies` table or a similar structure
        $resort_id =$this->Authdata->resort_id;
        $occupancyData = Occuplany::whereDate('occupancydate', $date->toDateString())->where('resort_id',$resort_id )->first();

        $array=array();
        if(isset($occupancyData->id))
        {
            $array['date']=date('d M Y',strtotime($occupancyData->occupancydate));
            $array['occupancyPercentage']=$occupancyData->occupancyinPer;
            // L1: available = total - occupied, as storeOccupancy() returns (was the occupied count).
            $array['roomsAvailable']=(int) $occupancyData->occupancytotalRooms - (int) $occupancyData->occupancyOccupiedRooms;
        }
        if ($occupancyData) {
            return response()->json([
                'success' => true,
                'data' =>$array,
            ]);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'No data found for the selected date.'
            ]);
        }
    }
    // public function ImportDatas(Request $request)
    // {
    //     try{
    //       $validator = Validator::make($request->all(), [
    //         'importFile' => 'required|file|mimes:xls,xlsx,csv|max:2048' // Accept only Excel files up to 5MB
    //     ],[
    //         'importFile.required' => 'Please upload an Excel file.',
    //         'importFile.file' => 'The uploaded file must be a valid file.',
    //         'importFile.mimes' => 'The file must be an Excel sheet (xls or xlsx).',
    //     ]);
       
    //     if ($validator->fails()) {
    //         return response()->json(['success' => false, 'msg' => $validator->errors()->first()], 422);
    //     }

    //     session()->forget('import_errors');

    //     if (!$request->hasFile('importFile')) {
    //         return response()->json(['success' => false, 'msg' => 'No file uploaded'], 422);
    //     }

    //     // Store file locally (storage/app/imports) with explicit disk specification
    //     $relativePath = $request->file('importFile')->store('imports', 'local');

    //     //       full path
    //     $fullPath = storage_path('app/' . $relativePath);
        
    //     // Check if file was actually stored
    //     if (!file_exists($fullPath)) 
    //     {
    //         return response()->json(['success' => false, 'msg' => 'Failed to store uploaded file'], 500);
    //     }

    //     $import = new OccupnacyImport($this->Authdata->resort);
    //         Excel::import($import, $fullPath);
    //         $importErrors = session('import_errors');
    //          $affectedIds = $import->getAffectedIds();

    //         $response['affected_ids'] = $affectedIds;
    //         $response['success'] = true;
    //         $response['msg'] ="Occupancy Datas Imported  successfully";
    //     }
    //     catch(\Exception $e)
    //     {
    //         \Log::emergency( "File: ".$e->getFile() );
    //         \Log::emergency( "Line: ".$e->getLine() );
    //         \Log::emergency( "Message: ".$e->getMessage() );

    //         $response['success'] = false;
    //         $response['msg'] = $e->getMessage();
    //     }
    //     return response()->json($response);
    // }

    public function ImportDatas(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'importFile' => 'required|file|mimes:xls,xlsx,csv|max:2048' // 2MB max
            ], [
                'importFile.required' => 'Please upload an Excel file.',
                'importFile.file' => 'The uploaded file must be a valid file.',
                'importFile.mimes' => 'The file must be an Excel sheet (xls or xlsx or csv).',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'msg' => $validator->errors()->first()], 422);
            }

            session()->forget('import_errors');

            if (!$request->hasFile('importFile')) {
                return response()->json(['success' => false, 'msg' => 'No file uploaded'], 422);
            }

            // Save the file to /storage/app/imports
            $relativePath = $request->file('importFile')->store('imports', 'local');
            $fullPath = storage_path('app/' . $relativePath);

            if (!file_exists($fullPath)) {
                return response()->json(['success' => false, 'msg' => 'Failed to store uploaded file'], 500);
            }

            // Import using the custom import class
            $import = new OccupnacyImport();
            Excel::import($import, $fullPath);

            // W-06: the uploaded spreadsheet was never cleaned up after import.
            \Storage::delete($relativePath);

            // Collect errors and affected IDs
            $importErrors = session('import_errors', []);
            $affectedIds = $import->getAffectedIds();

            $response = [
                'success' => empty($importErrors),
                'msg' => empty($importErrors)
                    ? 'Occupancy data imported successfully.'
                    : 'Some rows had issues. Please review errors.',
                'affected_ids' => $affectedIds,
                'import_errors' => $importErrors,
            ];
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());

            // W-06: don't leave the upload behind on a failed import either.
            if (isset($relativePath)) {
                \Storage::delete($relativePath);
            }

            $response = [
                'success' => false,
                'msg' => 'Something went wrong: ' . $e->getMessage(),
            ];
        }

        return response()->json($response);
    }
    public function storeBulkOccupancy(Request $request)
    {
        // WFP audit M3 (rule 6): real dates and 0-100% (was: no checks; 'not-a-date' saved as 0000-00-00, -50%).
        $v = Validator::make($request->all(), [
            'dates' => 'required|array|min:1',
            'dates.*' => 'required|date',
            'occupancy_percentage' => 'required|numeric|between:0,100',
        ]);
        if ($v->fails()) {
            return response()->json(['success' => false, 'msg' => $v->errors()->first()], 422);
        }
        try {            
            // Insert or update occupancy data in bulk
            foreach ($request['dates'] as $date) {
                $date = date('Y-m-d', strtotime($date));
                DB::table('occuplanies')->updateOrInsert(
                    ['resort_id' => $this->Authdata->resort_id, 'occupancydate' => $date],
                    [
                        'occupancyinPer' => $request['occupancy_percentage'],
                    ]
                );
            }
            // Return success response
            return response()->json([
                'success' => true,
                'msg' => 'Occupancy data saved successfully.',
            ]);
        } catch (\Exception $e) {
            // Log the error
            \Log::error('Error saving occupancy data: ' . $e->getMessage());

            // Return error response
            return response()->json([
                'success' => false,
                'msg' => 'An error occurred while saving occupancy data. Please try again later.',
            ], 500);
        }
    }

}
