<?php

namespace App\Http\Controllers\Resorts\FileManagment;

use Str;
use DB;
use URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Auth;
use Carbon\Carbon;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\FilemangementSystem;
use App\Models\ChildFileManagement;
use App\Models\FilePermissions;
use App\Models\Employee;
use App\Models\AuditLogs;
use App\Models\FileVersion;
use App\Models\ResortDepartment;
use App\Models\FileShare;
use App\Services\Wisdom\PolicyLibrary;
use App\Services\Files\FileAccess;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Aws\S3\Exception\S3Exception;
use Exception;
class FileManageController extends Controller
{
        protected $resort;
        protected $underEmp_id=[];
        public function __construct()
        {    
            $this->resort = $resortId = auth()->guard('resort-admin')->user();
            if(!$this->resort) return;
            $reporting_to  = isset($this->globalUser->GetEmployee) ? $this->globalUser->GetEmployee->id:3;
            $this->underEmp_id = Common::getSubordinates($reporting_to);
        }
    // ================================= Start of Uncategorized Folder ==========================//

        public function CreateFolder(Request $request)
        {
            $main_folder = $this->resort->resort->resort_id;
            $Folder_Name = $request->Folder_Name;
            $id          = isset($request->id) ?  base64_decode($request->id) : 0; 
            $resortId    = $this->resort->resort_id;

            // FM M3 (rule 8): only the HR head (and master admin) creates or edits admin-area folders.
            if (!Common::isFileManagementPrivileged()) {
                return response()->json(['success' => false, 'message' => 'Only HR can create or change admin folders.'], 403);
            }
            // FM M7 (rule 11): a folder name is unique only within its own parent.
            $parentForUnique = $request->flag == 'Main' ? 0 : (int) base64_decode((string) $request->flag);

            // $id is always assigned above (defaults to 0), so isset($id) was
            // always true and this branch — meant for a genuinely new folder,
            // where Folder_Name shouldn't ignore any existing row — never ran.
            // Harmless in practice (Rule::unique()->ignore(0) below doesn't
            // exclude a real row either), but the intent was $id == 0.
            if($id == 0)
            {
                $validator = Validator::make($request->all(), [
                                        'Folder_Name' => [
                                            'required',
                                            'string',
                                            'max:255',
                                            Rule::unique('filemangement_systems')->where(function ($query) use ($parentForUnique) {
                                                return $query->where('resort_id', $this->resort->resort_id)
                                                            ->where('Folder_Type', 'uncategorized')
                                                            ->where('UnderON', $parentForUnique);
                                            }),
                                        ],
                                    ], [
                                        'Folder_Name.required' => 'The folder name is required.',
                                        'Folder_Name.string' => 'The folder name must be a valid string.',
                                        'Folder_Name.max' => 'The folder name must not exceed 255 characters.',
                                        'Folder_Name.unique' => 'A folder with this name already exists here.',
                                   
                                    ]);
                                }
            else
            {
                $validator = Validator::make($request->all(), [
                                                        'Folder_Name' => [
                                                            'required',
                                                            'string',
                                                            'max:255',
                                                            Rule::unique('filemangement_systems')->ignore($id)->where(function ($query) use ($parentForUnique) {
                                                                return $query->where('resort_id', $this->resort->resort_id)
                                                                            ->where('Folder_Type', 'uncategorized')
                                                                            ->where('UnderON', $parentForUnique);
                                                            }),
                                                        ],
                                                    ], [
                                                        'Folder_Name.required' => 'The folder name is required.',
                                                        'Folder_Name.string' => 'The folder name must be a valid string.',
                                                        'Folder_Name.max' => 'The folder name must not exceed 255 characters.',
                                                        'Folder_Name.unique' => 'A folder with this name already exists here.',
                                                        'Folder_Type.in' => 'The folder type must be "uncategorized".',
                                                    ]);
                
            }
        
        
            

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $flag = $request->flag;
            if ($flag == 'Main') {
                $UnderON = 0;
                $FilemangementSystem = null;
            } else {
                $UnderON = base64_decode($flag);
                // Scope by resort_id — $UnderON is client-supplied
                // (base64-decoded), so an unscoped find() would let a
                // caller point a new folder's parent at another resort's
                // folder id.
                $FilemangementSystem = FilemangementSystem::where('id', $UnderON)
                    ->where('resort_id', $resortId)
                    ->first();
                if (!$FilemangementSystem) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Parent folder not found.'
                    ], 404);
                }
            }

            // $id is client-supplied (base64-decoded). If it's an edit
            // (id != 0), confirm the target folder actually belongs to
            // this resort before updateOrCreate() below — otherwise
            // submitting another resort's row id would update (and
            // re-tenant) that foreign row.
            if ($deny = $this->folderEditGuard($id, $UnderON, $FilemangementSystem, $Folder_Name, 'uncategorized', $existing)) {
                return $deny;
            }

            DB::beginTransaction();
            try{
                    $uniqueString = substr(md5(uniqid($request->Folder_Name, true)), 0, 10);

                    // Was a second, nested DB::beginTransaction() here with only
                    // one DB::commit() below — Laravel's transaction depth counter
                    // started at 2 and that single commit only ever brought it to
                    // 1, so the outer transaction (and the row/file written inside
                    // it) was silently rolled back when the request finished, even
                    // though this method already returned success:true. One
                    // transaction level is all this method ever needed.
                    try
                    {
                        // An edit keeps the folder's type and storage id (W2-1): only name and parent change.
                        $filesystem =    FilemangementSystem::updateOrCreate(["id"=>$id], ['resort_id' => $resortId, 'Folder_Name' => $Folder_Name, 'UnderON' => $UnderON]
                            + ($existing ? [] : ['Folder_unique_id' => $uniqueString, 'Folder_Type' => 'uncategorized']));
                            if($UnderON !=0)
                            {
                                $folderPath = $main_folder . '/public/uncategorized' .$FilemangementSystem->Folder_unique_id . '/' . $uniqueString . '/.gitkeep';
                            }
                            else
                            {
                                $folderPath = $main_folder . '/public/uncategorized/' . $uniqueString . '/.gitkeep';

                            }


                        if (!$existing) {
                            StorageHelper::disk()->put($folderPath, '');
                        }
                        DB::commit();
                    }
                    catch (S3Exception $e) 
                    {
                        Log::error('AWS S3 Exception: ' . $e->getAwsErrorMessage());
                         DB::rollBack();

                        return response()->json([
                            'status' => 'error',
                            'message' => 'AWS S3 error: ' . $e->getAwsErrorMessage(),
                        ], 500);
                    } catch (Exception $e) {
                        Log::error('General S3 Storage Error: ' . $e->getMessage());
                        DB::rollBack();
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Storage error: ' . $e->getMessage(),
                        ], 500);
                    }
                    $FolderList = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                                    // ->where('UnderON', 0)
                                                    ->where("Folder_Type", "uncategorized")
                                                    ->orderByDesc('id')
                                                    ->get();
                    $string = '';
                    foreach ($FolderList as $f) 
                    {
                        $string .= '<div class="selectFolderLocation-block">
                                        <img src="' . URL::asset('resorts_assets/images/folder.svg') . '" alt="image">
                                        <div>
                                            <input type="text" class="form-control d-none" placeholder="New Folder |" />
                                            <h5>' . htmlspecialchars($f->Folder_Name, ENT_QUOTES, 'UTF-8') . '</h5>
                                        </div>
                                    
                                        <a href="javascript:void(0)" class="btn-tableIcon btnIcon-yellow selFolLoc-edit" data-name="'.e($f->Folder_Name).'" data-id="' . base64_encode($f->id) . '">
                                            <i class="fa-solid fa-pen-to-square"></i>
                                        </a>
                                    </div>';
                    }
                    $msg ='';
                    if($id !=0)
                    {
                        $msg = 'Folder updated successfully';
                    }
                    else
                    {
                        $msg = 'folder created successfully';
                    }
                        
                  return response()->json(['success' => true, 'message' => $msg,'data'=>$string], 200);
              } catch (\Exception $e) {
                // The inner catches above return before reaching here, so this
                // only fires for something outside that block (e.g. building
                // $FolderList/$string) — the outer transaction from
                // DB::beginTransaction() above is still open at that point and
                // needs to be resolved too, not just logged past.
                DB::rollBack();
                \Log::emergency("File: ".$e->getFile());
                \Log::emergency("Line: ".$e->getLine());
                \Log::emergency("Message: ".$e->getMessage());

                return response()->json(['success' => false, 'message' => 'Failed to add division.'.$e->getMessage()], 500);
            }

        }
        
        public function UnCategoriesDocuments(Request $request)
        {
            if(Common::checkRouteWisePermission('Categories.Documents',config('settings.resort_permissions.view')) == false){
                return abort(403, 'Unauthorized action.');
            }
            $page_title = 'Uncategories Documents'; 
                
            $AllFolderList = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                            // ->where('UnderON', 0)
                                            ->where("Folder_Type", "uncategorized")
                                            ->orderByDesc('id')
                                            ->get();
            $FolderList = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                            ->where('UnderON', 0)
                                            ->where("Folder_Type", "uncategorized")
                                            ->orderByDesc('id')
                                            ->get();
            $department = ResortDepartment::where('resort_id', $this->resort->resort_id)->get();

            return view('resorts.FileManagment.FolderMangement.UnCategoriesDocuments',compact('department','page_title','FolderList','AllFolderList'));

        }
    
        public function GetFolder(Request $request)
        {
            $Search = $request->Search;

            $flag= $request->flag;
            // Sidebar search/refresh uses the same per-user filter the
            // initial page load uses — otherwise typing in Search would
            // re-surface all the folders a non-privileged user shouldn't
            // see.
            $allowedFolderIds = $this->visibleFolderIdsForCurrentUser();
            $FolderList = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                    ->where('UnderON', 0);
                if($Search != '')
                {
                    // Match either the raw Folder_Name (Emp_id like "DR-31") or the
                    // employee's full name — sidebar shows the latter, so users
                    // searching by name expect it to work.
                    $matchingEmpIds = DB::table('employees as e')
                        ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                        ->where('e.resort_id', $this->resort->resort_id)
                        ->where(function ($q) use ($Search) {
                            $q->where('ra.first_name', 'like', '%' . $Search . '%')
                              ->orWhere('ra.last_name', 'like', '%' . $Search . '%')
                              ->orWhereRaw("CONCAT(COALESCE(ra.first_name,''),' ',COALESCE(ra.last_name,'')) like ?", ['%' . $Search . '%']);
                        })
                        ->pluck('e.Emp_id')
                        ->filter()
                        ->all();
                    $FolderList->where(function ($q) use ($Search, $matchingEmpIds) {
                        $q->where('Folder_Name', 'like', '%' . $Search . '%');
                        if (!empty($matchingEmpIds)) {
                            $q->orWhereIn('Folder_Name', $matchingEmpIds);
                        }
                    });
                }
                if (is_array($allowedFolderIds)) {
                    $FolderList->whereIn('id', $allowedFolderIds ?: [0]);
                }
                $FolderList= $FolderList->where("Folder_Type", $flag)
                    ->orderByDesc('id')
                    ->get();

            // Match the EmployeesFolderMangement initial render: resolve
            // each folder's Folder_Name (= Emp_id) to "Full Name (Emp_id)"
            // so the sidebar text stays the same after search/clear.
            $empIds = $FolderList->pluck('Folder_Name')->unique()->filter()->values();
            $empNameByEmpId = [];
            if ($empIds->isNotEmpty()) {
                $empRows = DB::table('employees as e')
                    ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                    ->where('e.resort_id', $this->resort->resort_id)
                    ->whereIn('e.Emp_id', $empIds)
                    ->get(['e.Emp_id', 'ra.first_name', 'ra.last_name']);
                foreach ($empRows as $row) {
                    $empNameByEmpId[$row->Emp_id] = trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
                }
            }

            $string = '';
            if($FolderList->isNotEmpty())
            {
                foreach ($FolderList as $f)
                {
                    $displayName = isset($empNameByEmpId[$f->Folder_Name]) && $empNameByEmpId[$f->Folder_Name] !== ''
                        ? $empNameByEmpId[$f->Folder_Name] . ' (' . $f->Folder_Name . ')'
                        : $f->Folder_Name;

                    $string .= '<div class="d-flex">
                                <div class="showStructure" data-unique_id="'. htmlspecialchars($f->Folder_unique_id, ENT_QUOTES, 'UTF-8') .'">
                                    <div class="img-circle userImg-block">
                                        <img src="' . URL::asset('resorts_assets/images/folder.svg') . '" alt="image">
                                    </div>
                                    <div>
                                        <h6>' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') . '</h6>
                                    </div>
                                </div>
                                <div class="form-check no-label">
                                    <input class="form-check-input FolderName internacheck checkCheck d-none"
                                        type="checkbox"
                                        name="FolderName[]"
                                        data-id="'. htmlspecialchars($f->Folder_unique_id, ENT_QUOTES, 'UTF-8') .'"
                                        value="'. htmlspecialchars($f->Folder_unique_id, ENT_QUOTES, 'UTF-8') .'">
                                </div>
                            </div>';

                }

            }
            else
            {
                $string = '<div class="d-flex">
                                <div class="showStructure">

                                   <h6>No record found ..<h6>
                                </div>

                            </div>
                           ';
            }

            return response()->json(['success' => true,'data'=>$string], 200);
        }
        
        public function StoreFolderFiles(Request $request)
        {
            ini_set('memory_limit', '-1');
        
                $id = $request->id;
                $FolderFiles = $request->file('FolderFiles');
                // FM L2: no file posted used to 500 on foreach(null).
                if (empty($FolderFiles)) {
                    return response()->json(['success' => false, 'message' => 'Please choose at least one file to upload.'], 422);
                }
                $FolderFiles = is_array($FolderFiles) ? $FolderFiles : [$FolderFiles];
                $FolderName = base64_decode($request->FolderName);
                $File_structure = FilemangementSystem::where('resort_id', $this->resort->resort_id)->where('id', $FolderName)->first();
                if (!$File_structure) {
                    return response()->json(['success' => false, 'message' => 'Folder not found.'], 404);
                }
                if ($deny = $this->policyFolderGuard([$File_structure->id])) {
                    return $deny;
                }

                // Categorized folders are one employee's personal folder
                // (Folder_Name == their Emp_id) — was never checked, so any
                // resort user could upload into any other employee's
                // personal folder (FM-03). Privileged ranks (same set
                // Common::FilePermissions treats as full-access) may still
                // upload on the owner's behalf.
                if ($File_structure->Folder_Type === 'categorized') {
                    $actor = $this->resort->GetEmployee;
                    // FM-04: privileged set is now Common::isFileManagementPrivileged()
                    // (HR dept HOD/EXCOM only) — single source of truth shared
                    // with Common::FilePermissions() and this controller's own
                    // visibleFolderIdsForCurrentUser()/canManageFolder().
                    $isPrivileged = Common::isFileManagementPrivileged($actor);
                    // Verify-3 L3: the owner may upload anywhere under their own root (canManageFolder walks UnderON).
                    $isOwner = $actor && $this->canManageFolder($File_structure);
                    if (!$isOwner && !$isPrivileged) {
                        return response()->json(['success' => false, 'message' => 'You do not have permission to upload into this folder.'], 403);
                    }
                } elseif (!Common::isFileManagementPrivileged()) {
                    // FM M3 (rule 8): only the HR head (and master admin) uploads into the admin area.
                    return response()->json(['success' => false, 'message' => 'Only HR can upload into admin folders.'], 403);
                }

                $main_folder = $this->resort->resort->resort_id;
                // Same allowlist as the mobile drive: no HTML / SVG / scripts / executables.
                foreach ($FolderFiles as $file) {
                    if (!in_array(strtolower($file->getClientOriginalExtension()), Common::UPLOAD_EXTENSIONS, true)) {
                        return response()->json(['success' => false, 'message' => 'File type not allowed: ' . e($file->getClientOriginalName())], 422);
                    }
                    if (preg_match('/[<>]/', $file->getClientOriginalName())) { // R11-M2
                        return response()->json(['success' => false, 'message' => 'File names may not contain < or >.'], 422);
                    }
                    // FM M6 (rule 9): same 20 MB limit as the mobile app, and no empty files.
                    if (!$file->isValid() || $file->getSize() <= 0) {
                        return response()->json(['success' => false, 'message' => 'This file is empty or did not upload: ' . e($file->getClientOriginalName())], 422);
                    }
                    if ($file->getSize() > Common::UPLOAD_MAX_KB * 1024) {
                        return response()->json(['success' => false, 'message' => 'Files may be at most ' . (Common::UPLOAD_MAX_KB / 1024) . ' MB: ' . e($file->getClientOriginalName())], 422);
                    }
                }
                foreach ($FolderFiles as $file) 
                {
                    // Get file details
                    $originalName = $file->getClientOriginalName();
                    $extension = strtolower($file->getClientOriginalExtension());
                    $fileSizeMB = round($file->getSize() / 1024, 2); // Convert to KB

                    // Images used to be force-converted to PDF here via
                    // dompdf (embed as base64 <img>, render to PDF). dompdf's
                    // image backend can't decode CMYK-color-space JPEGs (a
                    // common camera/scan-app output) and silently renders a
                    // blank page instead of erroring — that's the "color
                    // photos becoming blank PDFs" report. Store the original
                    // file as-is, same as every other file type.
                    $fileContent = file_get_contents($file->getRealPath());
        
                    $uniqueString = substr(md5(uniqid($originalName, true)), 0, 10);
                    $newFileName = $uniqueString . '.' . $extension . '.enc'; // Add .enc extension to indicate encrypted
        
                    if ($File_structure->UnderON != 0) {
                        $parentPath = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                            ->where('id', $File_structure->UnderON)
                            ->first();
        
                        $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $parentPath->Folder_unique_id . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
                    } 
                    else
                    {
                        $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
                    }
        
                 
                        // AES-256-CBC Encryption setup
                        $key = \App\Helpers\Common::fileEncryptionKey(); // AES-256 key
                        $iv = random_bytes(16); // Generate IV (16 bytes for AES-256-CBC)
        
                        $dataToEncrypt = $fileContent;
                        // dd($path,$dataToEncrypt);
                        // Encrypt the file content
                        $encrypted = $iv . openssl_encrypt(
                            $dataToEncrypt,
                            'aes-256-cbc',
                            $key,
                            OPENSSL_RAW_DATA,
                            $iv
                        );
        
                        if ($encrypted === false) {
                            throw new \Exception("Encryption failed: " . openssl_error_string());
                        }
        
                        // Upload to S3 with proper metadata
                        StorageHelper::disk()->put($path, $encrypted, [
                            'ContentType' => 'application/octet-stream',
                            'ContentDisposition' => 'attachment; filename="' . str_replace(['"', "\r", "\n", '\\'], '', $originalName) . '"' // FM L3
                        ]);
        
                        // FM H6 (rule 7): the same name in an admin folder is a new version of that file, so its shares,
                        // permissions and links stay; the older content goes to the version history.
                        $existingFile = $File_structure->Folder_Type === 'uncategorized'
                            ? ChildFileManagement::where('resort_id', $this->resort->resort_id)->where('Parent_File_ID', $File_structure->id)
                                ->where('File_Name', $originalName)->orderByDesc('id')->first()
                            : null;
                        $attributes = [
                            'File_Type' => $extension,
                            'File_Size' => $fileSizeMB,
                            'File_Path' => $path,
                            'File_Extension' => $extension,
                            'is_secure' => 1,
                        ];
                        if ($existingFile) {
                            $this->replaceFileContent($existingFile, $attributes);
                            $fileRecord = $existingFile;
                        } else {
                            $fileRecord = ChildFileManagement::create($attributes + [
                                'resort_id' => $this->resort->resort_id,
                                'unique_id' => $uniqueString,
                                'Parent_File_ID' => $File_structure->id,
                                'File_Name' => $originalName,
                            ]);
                        }

                        if ($existingFile) {
                            $sharedWith = $this->sharedEmployeeIdsFor('file', $existingFile->id);
                            if (!empty($sharedWith)) {
                                try {
                                    Common::notifyEmployees(
                                        $this->resort->resort_id,
                                        $sharedWith,
                                        'Shared File Updated',
                                        'A new version of "' . $existingFile->File_Name . '", shared with you, has been uploaded.',
                                        'File Management',
                                        $existingFile->id
                                    );
                                } catch (\Exception $e) {
                                    \Log::warning('File version notification failed: ' . $e->getMessage());
                                }
                            }
                        }
    
                        AuditLogs::create([
                            'resort_id' => $this->resort->resort_id,
                            "file_id"   => $fileRecord->id,
                            "TypeofAction" => "Create",
                            "file_path" => $path
                        ]);
        
                }

                // Notify HR — no code path notified anyone when an employee
                // uploaded a file, from either web or mobile.
                $uploaderEmpId = $this->resort->GetEmployee->id ?? null;
                $hrEmployeeIds = array_values(array_diff(
                    Common::getResortHrEmployeeIds($this->resort->resort_id),
                    [$uploaderEmpId]
                ));
                if (!empty($hrEmployeeIds)) {
                    Common::sendMobileNotification(
                        $this->resort->resort_id,
                        2,
                        null,
                        null,
                        'File Uploaded',
                        ($this->resort->GetEmployee->resortAdmin->full_name ?? $this->resort->full_name ?? 'An employee') . ' uploaded a file.',
                        'File Management',
                        $hrEmployeeIds,
                        $fileRecord->id,
                        false,
                        'file-management-upload',
                    );
                }

                // HR got notified above, but the uploader never got any
                // confirmation their own file actually went through.
                if ($uploaderEmpId) {
                    Common::sendMobileNotification(
                        $this->resort->resort_id,
                        2,
                        null,
                        null,
                        'File Uploaded',
                        'Your document has been uploaded successfully.',
                        'File Management',
                        [$uploaderEmpId],
                        $fileRecord->id,
                        false,
                        'file-management-upload',
                    );
                }

                // Neither block above notifies the employee a document was
                // actually shared TO — HR uploading into Ahmed Hassan's
                // categorized folder only notified HR + the HR uploader.
                // Walk UnderON up to the root categorized folder (its
                // Folder_Name is the owning employee's Emp_id) and notify
                // that employee too, unless they're the one who uploaded it.
                $rootFolder = $File_structure;
                while ($rootFolder && (int) $rootFolder->UnderON !== 0) {
                    $rootFolder = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                        ->where('id', $rootFolder->UnderON)
                        ->first();
                }
                if ($rootFolder && $rootFolder->Folder_Type === 'categorized') {
                    $targetEmployee = Employee::where('resort_id', $this->resort->resort_id)
                        ->where('Emp_id', $rootFolder->Folder_Name)
                        ->first();
                    if ($targetEmployee && $targetEmployee->id != $uploaderEmpId) {
                        Common::sendMobileNotification(
                            $this->resort->resort_id,
                            2,
                            null,
                            null,
                            'New Document Shared',
                            ($this->resort->GetEmployee->resortAdmin->full_name ?? $this->resort->full_name ?? 'HR') . ' shared a new document with you.',
                            'File Management',
                            [$targetEmployee->id],
                            $fileRecord->id,
                            false,
                            'file-management-upload',
                        );
                    }
                }

                return response()->json(['success' => true, 'message' => 'File Uploaded successfully'], 200);

        }
        
        public function FolderList(Request $request)
        {
            // Was querying every row in filemangement_systems with no
            // UnderON/permission filter at all — every deeply-nested
            // sub-folder (including automated-test-probe folders like
            // "Nest2_...", "NestCheck_...", "MobileApiProbe_...") and every
            // folder regardless of who's allowed to see it ended up in this
            // "pick a folder to upload into" dropdown. UnderON = 0 restricts
            // to top-level folders only; visibleFolderIdsForCurrentUser()
            // mirrors the scoping already used by the sidebar folder list
            // (privileged roles see everything, everyone else only their
            // own + shared folders).
            $allowedFolderIds = $this->visibleFolderIdsForCurrentUser();
            $query = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                ->where('UnderON', 0);
            if (is_array($allowedFolderIds)) {
                $query->whereIn('id', $allowedFolderIds ?: [0]);
            }
            $FolderList = $query->orderByDesc('id')->get();

            // Employee-owned root folders store the employee's Emp_id as
            // Folder_Name (see the categorized-folder creation in
            // Common::createFolder / Employee::created), so the dropdown
            // only ever showed codes like "DR-1" — never the employee's
            // actual name. Resolve every categorized folder's code to a
            // name in one batched query.
            $empCodes = $FolderList->where('Folder_Type', 'categorized')->pluck('Folder_Name')->unique()->values()->all();
            $namesByCode = collect();
            if (!empty($empCodes)) {
                $namesByCode = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                    ->where('employees.resort_id', $this->resort->resort_id)
                    ->whereIn('employees.Emp_id', $empCodes)
                    ->get(['employees.Emp_id', DB::raw("TRIM(CONCAT(COALESCE(ra.first_name,''),' ',COALESCE(ra.last_name,''))) as emp_name")])
                    ->keyBy('Emp_id');
            }

            $FolderList = $FolderList->map(function ($FolderList) use ($namesByCode) {
                $FolderList->new_id = base64_encode($FolderList->id);
                $displayName = $FolderList->Folder_Name;
                if ($FolderList->Folder_Type === 'categorized' && $namesByCode->has($FolderList->Folder_Name)) {
                    $empName = trim($namesByCode->get($FolderList->Folder_Name)->emp_name);
                    if ($empName !== '') {
                        $displayName = $empName . ' (' . $FolderList->Folder_Name . ')';
                    }
                }
                $FolderList->Folder_Name = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');

                return $FolderList;
            });
            $string ='<option value=""></option>';
            if($FolderList->isNotEmpty())
            {

                    foreach($FolderList as $f)
                    {
                        $string .="<option value='".$f->new_id."'>".$f->Folder_Name."</option>";
                    }
            }
            return response()->json(['success' => true, 'data' => $string], 200);

        }
        public function GetFolderFiles(Request $request)
        {
            $id =  $request->id;
            $flag=$request->flag;

            // The "Shared With Me" sidebar entry is a virtual folder injected
            // client-side (data-unique_id="__shared_with_me__") and its contents
            // are rendered by JS without a server call. The generic
            // .showStructure click handler still fires this endpoint, though,
            // so short-circuit cleanly instead of crashing on the null lookup.
            if ($id === '__shared_with_me__') {
                return response()->json([
                    'success' => true,
                    'data' => [],
                    'breadcrumb' => '',
                    'virtual' => 'shared_with_me',
                ], 200);
            }

            $File_structure = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                ->where('Folder_unique_id', $id)
                                ->where('Folder_Type',$flag)
                                ->first();

            // FM C1: a folder the user may not see answers exactly like a missing one.
            if (!$File_structure || !$this->canSeeFolder($File_structure)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Folder not found or no longer accessible.',
                ], 404);
            }
            $hideSystem = $this->visibleFolderIdsForCurrentUser() !== null; // FM C1: system folders are the HR head's

            $parent_unique_id = $File_structure->Folder_unique_id;
            $mergedFiles = collect();
            // withSum aggregates child file sizes per folder in ONE query —
            // was firing one SUM per folder on every drill-in.
            $File_structure1 = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                ->where('UnderON', $File_structure->id)
                                ->where('Folder_Type',$flag)
                                ->when($hideSystem, fn ($q) => $q->where('is_system_generated', false))
                                ->withSum(['children as children_size_sum' => function ($q) {
                                    $q->where('resort_id', $this->resort->resort_id);
                                }], 'File_Size')
                                ->orderByDesc('Folder_Name')
                                ->get()
                                ->map(function($ak){
                                    $img='';
                                    $ak->new_id = base64_encode($ak->id);
                                    $ak->File_Name =  htmlspecialchars($ak->Folder_Name, ENT_QUOTES, 'UTF-8');
                                    $ak->ModifiedDate = $ak->updated_at->format('d M Y');
                                    $ak->Permission = URL::asset('resorts_assets/images/user-4.svg');
                                    $ak->File_Size = (float) ($ak->children_size_sum ?? 0);
                                    $ak->File_img =  URL::asset('resorts_assets/images/folder.svg');
                                    $ak->unique_id = $ak->Folder_unique_id;
                                    return $ak;
                                })->each(function ($folder) use ($mergedFiles ,$parent_unique_id ) {
                                $mergedFiles->push([
                                    'id' => $folder->id,
                                    'Parent_File_ID'=>$parent_unique_id,
                                    'unique_id'=>$folder->unique_id,
                                    'new_id' => $folder->new_id,
                                    'File_Name' => $folder->File_Name,
                                    'File_Size' => $folder->File_Size ? $folder->File_Size . ' KB' : '0 KB',
                                    'ModifiedDate' => $folder->ModifiedDate,
                                    'Permission' => '',
                                    'File_img' => $folder->File_img,
                                    'Type' => 'folder', // To distinguish folders from files
                                    'NewURL'=>"FolderFile",
                                ]);
                            });
                                
                // FM H3 (rule 3): a folder reached through the user's own tree or a share of ANY folder above it
                // shows every file in it (canSeeFolder walked the chain); was only the exact shared folder id.
                $folderGrantedByShare = $File_structure->Folder_Type === 'categorized'
                    && $this->visibleFolderIdsForCurrentUser() !== null;

                // FiL Structure FilePermissions
                $ChildFiles = ChildFileManagement::where("Parent_File_ID"   , $File_structure->id)
                                ->where("resort_id"   , $this->resort->resort_id)
                                ->orderByDesc('id')

                                ->get()->map(function($i) {
            
                                    // FoLderStructure
                                
                                    $imgExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp'];
                                    $docExtensions = ['doc', 'docx',  'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'rtf'];
                                    $zipExtensions = ['zip', 'rar', '7z', 'tar', 'gz'];
                                    $audioExtensions = ['mp3', 'wav', 'ogg', 'm4a'];
                                    $videoExtensions = ['mp4', 'avi', 'mkv', 'mov', 'wmv'];
                                    // FiLes Structure
                                    $img='';
                                    $i->new_id = base64_encode($i->id);
                                    $i->File_Name = !empty($i->NewFileName) ?   htmlspecialchars($i->NewFileName, ENT_QUOTES, 'UTF-8') : htmlspecialchars($i->File_Name, ENT_QUOTES, 'UTF-8');
                                    $i->ModifiedDate = $i->updated_at->format('d M Y');
                                    $i->Permission = URL::asset(path: 'resorts_assets/images/user-4.svg');
                                    $i->File_Size = $i->File_Size.' KB';
            
                                
                                    if (in_array($i->File_Extension, $imgExtensions)) {
                                        $img = URL::asset('resorts_assets/images/image.svg'); // Image icon
                                    } elseif (in_array($i->File_Extension, haystack: $docExtensions)) {
                                        $img = URL::asset('resorts_assets/images/word.svg'); // Document icon
                                    } elseif (in_array($i->File_Extension, $zipExtensions)) {
                                        $img = URL::asset('resorts_assets/images/zip.svg'); // Archive icon
                                    } 
                                    elseif (in_array($i->File_Extension, $audioExtensions)) 
                                    {
                                        $img = URL::asset('resorts_assets/images/audio.svg'); // Audio file icon
                                    } elseif (in_array($i->File_Extension, $videoExtensions)) 
                                    {
                                        $img = URL::asset('resorts_assets/images/video.svg'); // Video file icon
                                    } 
                                    elseif ($i->File_Extension ==  "pdf") {
                                        $img = URL::asset('resorts_assets/images/pdf1.svg'); // Video file icon
                                    } 
                                    
                                    else {
                                        $img = URL::asset('resorts_assets/images/default.svg'); // Default icon
                                    }
                                
                                        $i->NewURL = "InternaFile";// URL valid for 10 minutes
                                
                                    $i->unique_id = $i->unique_id;
                                    $i->File_img = $img;
                                    return $i;    
                                })
                                ->each(function ($file) use ($mergedFiles,$parent_unique_id,$flag,$folderGrantedByShare )
                                {
                                        $filePermission = $this->fileListingPermission($file, $flag, $folderGrantedByShare);
                                        if(isset($filePermission['type']) && $filePermission['type'] == true)
                                        {
                                            $emp='<div class="user-ovImg user-ovImgTable">';
                                            if(array_key_exists('emp',$filePermission))
                                            {
                                                foreach($filePermission['emp'] as $f)
                                                {
                                                    $emp.='<div class="img-circle"> <img src="'.$f['profile'].'"></div>';
                                                }
                                            }

                                            $emp.="</div>";
                                                $mergedFiles->push([
                                                    'id' => $file->id,
                                                    'Parent_File_ID'=>$parent_unique_id,
                                                    'unique_id'=>$file->unique_id,
                                                    'new_id' => $file->new_id,
                                                    'File_Name' => $file->File_Name,
                                                    'File_Size' => $file->File_Size,
                                                    'ModifiedDate' => $file->ModifiedDate,
                                                    'Permission' => $emp,
                                                    'File_img' => $file->File_img,
                                            'Badge' => $this->policyBadge($file),
                                                    'Type' => 'file', // To distinguish folders from files
                                                    'NewURL' => $file->NewURL// File URL if available
                                                ]);
                                        }
                                    
                                });
                $tr='';
                $mergedFiles = $mergedFiles->values();
                if($mergedFiles->isNotEmpty())
                {
                    foreach( $mergedFiles as $f)
                    {
                        $tr .= '<tr>
                                    <td>
                                            <div class="form-check no-label">
                                                <input class="form-check-input internacheck checkCheck d-none" type="checkbox" name="FilesName[]" data-id="'.$f['Parent_File_ID'].'" value="'.$f['unique_id'].'" >
                                            </div>
                                    <td> <a href="javascript:void(0)" class="OpenFileorFolder" data-unique_id = "'. $f['unique_id'].'" data-url = "'. $f['NewURL'].'"> <img src="' . $f['File_img'] . '" alt="images"> ' . $f['File_Name'] . '</a>' . ($f['Badge'] ?? '') . '</td>
                                    <td>' . $f['File_Size'] . ' </td>
                                    <td>' . $f['ModifiedDate'] . '</td>
                                    <td>'.$f['Permission'].'</td>
                                    <td>
                                        <div class="context-btn" data-name="'.$f['File_Name'].'" data-id="'.$f['unique_id'].'" > <i class="fa-solid fa-ellipsis"></i></div>
                                    </td>
                                </tr>';

                    }
                }
            
                else
                {
                    $tr = '<tr><td colspan="8" style="text-align: center;">No record found </td></tr>';

        
                }

                $breadcrumb = "<li class='breadcrumb-item active'><a class='OpenFileorFolder active'  data-url='FolderFile' data-unique_id='{$File_structure->Folder_unique_id}' href='javascript:void(0)'>".$File_structure->Folder_Name."</a></li>";

                
                return response()->json(['success' => true, 'data' => $tr,"breadcrumb"=>$breadcrumb], 200);

        }
        /**
         * Employees a file/folder has been shared with (via FileShare), so
         * delete/rename/move can notify them. Mirrors the scope resolution
         * in FileShareController::destroy().
         */
        private function sharedEmployeeIdsFor($shareableType, $shareableId)
        {
            $ids = [];
            $shares = FileShare::where('resort_id', $this->resort->resort_id)
                ->where('shareable_type', $shareableType)
                ->where('shareable_id', $shareableId)
                ->get();
            foreach ($shares as $share) {
                if ($share->scope_type === 'employees') {
                    $ids = array_merge($ids, DB::table('file_share_employees')->where('share_id', $share->id)->pluck('employee_id')->all());
                } elseif ($share->scope_type === 'departments') {
                    $deptIds = DB::table('file_share_departments')->where('share_id', $share->id)->pluck('department_id')->all();
                    if (!empty($deptIds)) {
                        $ids = array_merge($ids, Employee::where('resort_id', $this->resort->resort_id)->whereIn('Dept_id', $deptIds)->where('status', 'Active')->pluck('id')->all());
                    }
                } elseif ($share->scope_type === 'organization') {
                    $ids = array_merge($ids, Employee::where('resort_id', $this->resort->resort_id)->where('status', 'Active')->pluck('id')->all());
                }
            }
            return array_values(array_unique($ids));
        }

        public function RenameFile(Request $request)
        {
        
            $file_id  = $request->file_id;
            $renameFile  = $request->renameFile;
            if (!is_string($renameFile) || trim($renameFile) === '' || preg_match('/[<>]/', $renameFile)) { // R11-M2
                return response()->json(['success' => false, 'message' => 'Please enter a name without < or >.'], 422);
            }

            $File = ChildFileManagement::where('resort_id', $this->resort->resort_id)
                                        ->where('unique_id',  $request->file_id)->first();
            if($File)
            {
                if (!$this->canManageFile($File)) {
                    return response()->json(['success' => false, 'message' => 'You do not have permission to rename this file.'], 403);
                }
                if ($deny = $this->policyFolderGuard([$File->Parent_File_ID])) {
                    return $deny;
                }
                $File->File_Name = $renameFile;
                $File->NewFileName = null; // FM M1: the listing shows NewFileName first, so a rename has to clear it
                $File->save();

                $id = AuditLogs::create([
                    'resort_id' => $this->resort->resort_id,
                    "file_id"   => $File->id,
                    "TypeofAction" => "Rename",
                    "file_path" => $File->File_Path,
                    ]);

                $sharedWith = $this->sharedEmployeeIdsFor('file', $File->id);
                if (!empty($sharedWith)) {
                    try {
                        Common::notifyEmployees(
                            $this->resort->resort_id,
                            $sharedWith,
                            'Shared File Renamed',
                            'A file shared with you was renamed to "' . $renameFile . '".',
                            'File Management',
                            $File->id
                        );
                    } catch (\Exception $e) {
                        \Log::warning('File rename notification failed: ' . $e->getMessage());
                    }
                }

                return response()->json(['success' => true, 'message' => 'File renamed successfully'], 200);
            }
            else
            {

                $File_structure = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                                    ->where('Folder_unique_id',  $request->file_id)
                                                    ->first();
                if($File_structure)
                {
                    // FM-03: folder rename had no ownership/visibility check at
                    // all — any resort user could rename any other employee's
                    // categorized folder just by knowing its unique_id.
                    if (!$this->canManageFolder($File_structure)) {
                        return response()->json(['success' => false, 'message' => 'You do not have permission to rename this folder.'], 403);
                    }
                    if ($this->isEmployeeRootFolder($File_structure)) { // W2-1, same rule as the mobile drive
                        return response()->json(['success' => false, 'message' => "An employee's own folder cannot be renamed."], 403);
                    }
                    if ($this->isReservedFolderName($renameFile)) { // Verify-3 L3: same rule as creating a folder
                        return response()->json(['success' => false, 'message' => 'A folder cannot be named after an employee ID.'], 422);
                    }
                    if ($deny = $this->policyFolderGuard([$File_structure->id], (int) $File_structure->UnderON === 0 ? $renameFile : null)) {
                        return $deny;
                    }
                    $File_structure->Folder_name = $renameFile;
                    $File_structure->save();

                    $sharedWith = $this->sharedEmployeeIdsFor('folder', $File_structure->id);
                    if (!empty($sharedWith)) {
                        try {
                            Common::notifyEmployees(
                                $this->resort->resort_id,
                                $sharedWith,
                                'Shared Folder Renamed',
                                'A folder shared with you was renamed to "' . $renameFile . '".',
                                'File Management',
                                $File_structure->id
                            );
                        } catch (\Exception $e) {
                            \Log::warning('Folder rename notification failed: ' . $e->getMessage());
                        }
                    }

                    return response()->json(['success' => true, 'message' => 'File renamed successfully'], 200);

                }
                else
                {
                    return response()->json(['success' => false, 'message' => 'Failed to rename file.'], 500);
                }
            }
            return response()->json(['success' => false, 'message' => 'Failed to rename file.'], 500);

        }

        /**
         * Delete a file from the user's resort. Removes the encrypted blob
         * from storage AND the ChildFileManagement row, with an audit-log
         * entry pointing at the deleted path.
         */
        public function DeleteFile(Request $request)
        {
            $file_id = $request->file_id;
            $File = ChildFileManagement::where('resort_id', $this->resort->resort_id)
                ->where('unique_id', $file_id)
                ->first();
            if (!$File) {
                return response()->json(['success' => false, 'message' => 'File not found.'], 404);
            }
            if (!$this->canManageFile($File)) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to delete this file.'], 403);
            }
            if ($deny = $this->policyFolderGuard([$File->Parent_File_ID])) {
                return $deny;
            }
            // FM M10: the announcement link would vanish silently (ON DELETE CASCADE).
            if (DB::table('announcement_attachments')->where('child_file_id', $File->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'This file is attached to an announcement. Remove it from the announcement first.'], 422);
            }
            try {
                $sharedWith = $this->sharedEmployeeIdsFor('file', $File->id);
                $fileName = $File->File_Name;

                // The file with its whole version history (the version rows go with the file).
                foreach (FileVersion::where('file_id', $File->id)->pluck('file_path')->push($File->File_Path)->filter()->unique() as $storedPath) {
                    if (StorageHelper::exists($storedPath)) {
                        StorageHelper::delete($storedPath);
                    }
                }
                AuditLogs::create([
                    'resort_id'    => $this->resort->resort_id,
                    'file_id'      => $File->id,
                    'TypeofAction' => 'Delete',
                    'file_path'    => $File->File_Path,
                ]);
                $fileId = $File->id;
                $File->delete();

                if (!empty($sharedWith)) {
                    try {
                        Common::notifyEmployees(
                            $this->resort->resort_id,
                            $sharedWith,
                            'Shared File Deleted',
                            'A file shared with you ("' . $fileName . '") has been deleted.',
                            'File Management',
                            $fileId
                        );
                    } catch (\Exception $e) {
                        \Log::warning('File delete notification failed: ' . $e->getMessage());
                    }
                }

                return response()->json(['success' => true, 'message' => 'File deleted successfully.'], 200);
            } catch (\Throwable $e) {
                \Log::error('DeleteFile failed: ' . $e->getMessage());
                return response()->json(['success' => false, 'message' => 'Could not delete the file: ' . $e->getMessage()], 500);
            }
        }

        /**
         * Build a short-lived shareable link for a file. We decrypt to a
         * temp object on the same disk and hand back a presigned URL (or a
         * regular URL on local disk). Same temp-decrypt pattern as the
         * inline-view path in ShowthefolderWiseData() — but no iframe
         * rendering, just the URL.
         */
        public function ShareFile(Request $request)
        {
            $file_id = $request->file_id;
            $File = ChildFileManagement::where('resort_id', $this->resort->resort_id)
                ->where('unique_id', $file_id)
                ->first();
            if (!$File) {
                return response()->json(['success' => false, 'message' => 'File not found.'], 404);
            }
            if (!$File->File_Path || !StorageHelper::disk()->exists($File->File_Path)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This file is no longer available in storage.'
                ], 404);
            }
            if (!$this->canManageFile($File) && !$this->userHasReceivedShareForFile($File->id)) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to share this file.'], 403);
            }
            // FM-01 item 4: a public share link needs no auth to open once
            // handed out, so minting one is restricted further than normal
            // view/manage access — only the FM-04 privileged group (HR
            // dept HOD/EXCOM) may generate one, even for a file they can
            // otherwise view (own folder, or a share received).
            if (!Common::isFileManagementPrivileged($this->resort->GetEmployee ?? null)) {
                return response()->json(['success' => false, 'message' => 'Only HR may generate a public share link for a file.'], 403);
            }
            try {
                $key = \App\Helpers\Common::fileEncryptionKey();
                $encryptedData = StorageHelper::disk()->get($File->File_Path);
                if (empty($encryptedData) || strlen($encryptedData) < 16) {
                    throw new \Exception('Invalid or corrupted encrypted data');
                }
                $iv = substr($encryptedData, 0, 16);
                $cipherText = substr($encryptedData, 16);
                $decryptedData = openssl_decrypt($cipherText, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
                if ($decryptedData === false) {
                    throw new \Exception('Decryption failed: ' . openssl_error_string());
                }
                $decryptedFileName = str_replace('.enc', '', basename($File->File_Path));
                $tempFilePath = 'temp/share_' . time() . '_' . $decryptedFileName;
                StorageHelper::disk()->put($tempFilePath, $decryptedData);
                $url = StorageHelper::temporaryUrl($tempFilePath, 30);
                // FM H2 (rule 6): a download link handed out by the server is logged by the server.
                AuditLogs::create([
                    'resort_id'    => $this->resort->resort_id,
                    'file_id'      => $File->id,
                    'TypeofAction' => 'Share Link',
                    'file_path'    => $File->File_Path,
                ]);
                return response()->json([
                    'success'    => true,
                    'url'        => $url,
                    'expires_at' => now()->addMinutes(30)->format('d M Y, h:i A'),
                ], 200);
            } catch (\Throwable $e) {
                \Log::error('ShareFile failed: ' . $e->getMessage());
                return response()->json(['success' => false, 'message' => 'Could not generate share link: ' . $e->getMessage()], 500);
            }
        }

        /**
         * Folder ids the current resort-admin can see in the sidebar.
         * Returns NULL for "unrestricted" (the FM-04 privileged set: HR
         * department's HOD/EXCOM, or master admin) and an array of
         * filemangement_systems.id otherwise. Non-privileged users see
         * only their own categorized folder (named after their Emp_id)
         * plus any folders explicitly shared with them.
         */
        private $visibleFolderIdsCache = false;

        protected function visibleFolderIdsForCurrentUser(): ?array
        {
            if ($this->visibleFolderIdsCache !== false) {
                return $this->visibleFolderIdsCache;
            }
            return $this->visibleFolderIdsCache = $this->computeVisibleFolderIds();
        }

        private function computeVisibleFolderIds(): ?array
        {
            $user = $this->resort;
            if (!$user) return [];

            // Super / master always sees everything.
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return null;
            }

            $emp = $user->GetEmployee ?? null;
            if (!$emp) return [];

            // Privileged set (FM-04 decided rule): ONLY the HR department's
            // HOD (rank 2) or EXCOM (rank 1) — Common::isFileManagementPrivileged()
            // is the single source of truth, shared with Common::FilePermissions()
            // so the two can't drift apart again.
            $isPrivileged = \App\Helpers\Common::isFileManagementPrivileged($emp);
            if ($isPrivileged) return null;

            // Non-privileged: own folder (Emp_id) + shared folders.
            $allowed = [];

            if (!empty($emp->Emp_id)) {
                $ownFolderId = (int) FilemangementSystem::where('resort_id', $user->resort_id)
                    ->where('Folder_Type', 'categorized')
                    ->where('UnderON', 0) // Verify-3 L3: the root, never a sub-folder named like this Emp_id
                    ->where('Folder_Name', $emp->Emp_id)
                    ->value('id');
                if ($ownFolderId) $allowed[] = $ownFolderId;
            }

            $sharedIds = \App\Http\Controllers\Resorts\FileManagment\FileShareController::visibleSharedFolderIdsFor($emp);
            $allowed = array_values(array_unique(array_merge($allowed, $sharedIds)));
            return $allowed;
        }

        /**
         * Does the current resort-admin user have an active FileShare
         * granting them access to this specific file id?
         * Resolves the three internal scope types:
         *   - explicit employees (file_share_employees)
         *   - employee's current Dept_id matches a department share
         *   - organization-wide share in the user's resort
         */
        /**
         * Owner/rank-based "can manage this file" gate (FM-02/FM-03) — the
         * same Common::FilePermissions() check ShowthefolderWiseData() already
         * uses to gate viewing, reused here for rename/delete/share/move.
         * Was previously not called at all on these actions, so any resort
         * user could rename, delete or share-link any other employee's file
         * just by knowing its unique_id.
         */
        protected function canManageFile(ChildFileManagement $file): bool
        {
            $parentFolder = FilemangementSystem::where('id', $file->Parent_File_ID)
                ->where('resort_id', $this->resort->resort_id)
                ->first(['Folder_Type']);
            $accessFlag = $parentFolder->Folder_Type ?? 'categorized';
            $accessCheck = Common::FilePermissions($file->unique_id, $this->resort, $accessFlag);
            if (!is_array($accessCheck) || empty($accessCheck['type']) || $accessCheck['type'] !== true) {
                return false;
            }
            if (FileAccess::isPrivileged($this->resort)) {
                return true;
            }
            // FM C2 (rule 4) / M3 (rule 8): everyone else changes only files they uploaded themselves, in their own
            // employee folder, outside system folders; admin-area files are HR's.
            if ($accessFlag !== 'categorized' || (int) $file->File_Upload_By !== (int) $this->resort->id) {
                return false;
            }
            foreach (FileAccess::folderChain((int) $file->resort_id, (int) $file->Parent_File_ID) as $folder) {
                if ($folder->is_system_generated) {
                    return false;
                }
            }
            return true;
        }

        /**
         * FM C1 (rules 1-3): may the current user see this folder and its sub-folder names? The HR head sees all;
         * admin (uncategorized) folders follow the page tick (their files are gated one by one); anyone else only
         * their own employee folder and folders shared with them, at any depth, never inside a system folder.
         */
        protected function canSeeFolder(FilemangementSystem $folder): bool
        {
            if ($folder->Folder_Type !== 'categorized') {
                return true;
            }
            $allowed = $this->visibleFolderIdsForCurrentUser();
            if ($allowed === null) {
                return true;
            }
            $chainIds = [];
            foreach (FileAccess::folderChain((int) $folder->resort_id, (int) $folder->id) as $f) {
                if ($f->is_system_generated) {
                    return false;
                }
                $chainIds[] = (int) $f->id;
            }
            return (bool) array_intersect($chainIds, array_map('intval', $allowed));
        }

        /**
         * One file row in a folder listing: the FilePermissions grant (with its avatars), or — FM H3 — the file is
         * readable because the folder itself was reached through the user's own tree or a share. Null = hide.
         */
        private function fileListingPermission(ChildFileManagement $file, $flag, bool $folderGranted): ?array
        {
            $perm = Common::FilePermissions($file->unique_id, $this->resort, $flag);
            if (is_array($perm) && ($perm['type'] ?? null) === true) {
                return $perm;
            }
            if ($folderGranted || FileAccess::sharedOrOwned($this->resort, $file)) {
                return ['type' => true, 'emp' => []];
            }
            return null;
        }

        /**
         * Folder-level version of canManageFile() (FM-03): a categorized
         * folder is one employee's personal root, so only its owner or the
         * FM-04 privileged group (HR dept HOD/EXCOM) may rename/move it or
         * move items into it. Uncategorized folders are resort-shared admin
         * folders — resort scoping is enough, same rule
         * FileShareController::ownsShareable() already applies to folders.
         * RenameFile()'s folder branch and MoveFolder() previously had no
         * check here at all.
         */
        protected function canManageFolder(FilemangementSystem $folder): bool
        {
            if (FileAccess::isPrivileged($this->resort)) {
                return true;
            }
            // FM M3 (rule 8): the admin (uncategorized) area is the HR head's.
            if ($folder->Folder_Type !== 'categorized') {
                return false;
            }
            $actor = $this->resort->GetEmployee;
            if (!$actor) {
                return false;
            }
            // The owner manages their root and everything beneath it: walk UnderON up to the root
            // (resort-scoped, bounded so a cycle in bad data cannot loop). Renaming the root itself is
            // refused separately (isEmployeeRootFolder).
            for ($depth = 0; $folder && $depth < 20; $depth++) {
                if ($folder->is_system_generated) {
                    return false; // FM C2 (rule 4): system folders are locked for the employee
                }
                if ((int) $folder->UnderON === 0) {
                    return $folder->Folder_Type === 'categorized' && $folder->Folder_Name === $actor->Emp_id;
                }
                $folder = FilemangementSystem::where('resort_id', $this->resort->resort_id)->where('id', $folder->UnderON)->first();
            }
            return false;
        }

        /**
         * W2-1 + W2-5 checks for CreateFolder/CreateEmployeeFolder. Loads the folder being edited into $existing.
         * Editing needs canManageFolder; an employee's categorized root folder (invariant 6) keeps its name and place;
         * a non-Main parent needs canManageFolder; a new categorized root is for the privileged group or the person
         * whose Emp_id it carries; policy folders are HR-only. Returns a refusal or null.
         */
        private function folderEditGuard($id, $UnderON, $parent, $newName, string $type, &$existing)
        {
            $existing = null;
            if ($id != 0) {
                $existing = FilemangementSystem::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
                if (!$existing) {
                    return response()->json(['success' => false, 'message' => 'Folder not found.'], 404);
                }
                if (!$this->canManageFolder($existing)) {
                    return response()->json(['success' => false, 'message' => 'You do not have permission to edit this folder.'], 403);
                }
                if ($this->isEmployeeRootFolder($existing) && ($newName !== $existing->Folder_Name || (int) $UnderON !== 0)) {
                    return response()->json(['success' => false, 'message' => "An employee's own folder cannot be renamed or moved."], 403);
                }
            }
            if ($parent && !$this->canManageFolder($parent)) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to add to this folder.'], 403);
            }
            // W2-A: also when an existing sub-folder is turned into a top-level folder (not only a new one) — else a
            // non-HR owner could share a sub-folder, then convert it into a root named like a future employee code.
            $effectiveType = $existing ? $existing->Folder_Type : $type;
            if ((!$existing || !$this->isEmployeeRootFolder($existing)) && $effectiveType === 'categorized' && (int) $UnderON === 0
                && !Common::isFileManagementPrivileged() && $newName !== optional($this->resort->GetEmployee)->Emp_id) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to create this folder.'], 403);
            }
            return $this->policyFolderGuard([$UnderON, $id], (int) $UnderON === 0 ? $newName : null);
        }

        /**
         * Verify-3 L3: an employee code (current, or soft-deleted, or the one Common::nextEmployeeId() hands out next) is
         * reserved for that employee's own root folder, so no other folder may carry it.
         */
        private function isReservedFolderName($name): bool
        {
            $name = trim((string) $name);
            if ($name === '') {
                return false;
            }
            $resortId = $this->resort->resort_id;
            return Employee::withTrashed()->where('resort_id', $resortId)->where('Emp_id', $name)->exists()
                || strcasecmp($name, Common::nextEmployeeId($resortId)) === 0;
        }

        /** Categorized top-level folder named after an employee code = that employee's personal root (FM M8: other top-level folders are ordinary folders). */
        private function isEmployeeRootFolder(FilemangementSystem $folder): bool
        {
            return $folder->Folder_Type === 'categorized' && (int) $folder->UnderON === 0
                && Employee::withTrashed()->where('resort_id', $folder->resort_id)->where('Emp_id', $folder->Folder_Name)->exists();
        }

        /**
         * W2-5: the policy folders (PolicyLibrary: top-level "Company Policies" etc. and their direct sub-folders) feed
         * Wisdom AI's policy answers, so only the File Management privileged group (HR heads, master admin) may change
         * them. $folderIds = folders written to/from; $topLevelName = the name a top-level folder will carry.
         */
        private function policyFolderGuard(array $folderIds, $topLevelName = null)
        {
            if (Common::isFileManagementPrivileged()) {
                return null;
            }
            $named = $topLevelName !== null && in_array(strtolower(trim((string) $topLevelName)), PolicyLibrary::FOLDER_NAMES, true);
            $ids = array_filter(array_map('intval', $folderIds));
            if ($named || ($ids && array_intersect($ids, PolicyLibrary::folderIds((int) $this->resort->resort_id)))) {
                return response()->json(['success' => false, 'message' => 'Only HR can change the Company Policies folders.'], 403);
            }
            return null;
        }

        protected function userHasReceivedShareForFile(int $fileId): bool
        {
            // Wave B: shares now inherit — a share of any folder above the file counts, as do the
            // person's own employee folder and folders they created (App\Services\Files\FileAccess).
            $file = ChildFileManagement::where('resort_id', $this->resort->resort_id)->find($fileId);
            return $file ? \App\Services\Files\FileAccess::sharedOrOwned($this->resort, $file) : false;
        }

        public function ShowthefolderWiseData(Request $request)
        {

            $unique_id = $request->unique_id;
            $TypeOfFile = $request->Location;
            if( $TypeOfFile == "FolderFile")
            {
                $File_structure = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                                        ->where('Folder_unique_id', $unique_id)
                                                        ->first();
                // FM L1 (unknown id used to 500) + C1 (someone else's folder answers like a missing one).
                if (!$File_structure || !$this->canSeeFolder($File_structure)) {
                    return response()->json(['success' => false, 'message' => 'Folder not found or no longer accessible.'], 404);
                }
                $hideSystem = $this->visibleFolderIdsForCurrentUser() !== null;
                $folderGranted = $File_structure->Folder_Type === 'categorized' && $hideSystem; // FM H3
                $flag = $File_structure->Folder_Type;                          
                $mergedFiles = collect();
                $File_structure1 = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                            ->where('UnderON', $File_structure->id)
                            ->when($hideSystem, fn ($q) => $q->where('is_system_generated', false))
                            ->orderByDesc('Folder_Name')
                            ->get()
                            ->map(function($ak){
                                $img='';
                                $ak->new_id = base64_encode($ak->id);
                                $ak->File_Name = htmlspecialchars($ak->Folder_Name, ENT_QUOTES, 'UTF-8');
                                $ak->ModifiedDate = $ak->updated_at->format('d M Y');
                                $ak->Permission = URL::asset('resorts_assets/images/user-4.svg');
                                $File_Size = ChildFileManagement::where("Parent_File_ID", $ak->id)
                                                                ->where("resort_id", $this->resort->resort_id)
                                                                ->sum('File_Size');
                                $ak->File_Size = $File_Size;
                                $ak->Permission = URL::asset( 'resorts_assets/images/user-4.svg');
                                $ak->File_img =  URL::asset('resorts_assets/images/folder.svg');
                                $ak->unique_id = $ak->Folder_unique_id;
                                return $ak;
                            })->each(function ($folder) use ($mergedFiles) 
                            {
                              
                                    $mergedFiles->push([
                                        'id' => $folder->id,
                                        'unique_id'=>$folder->unique_id,
                                        'new_id' => $folder->new_id,
                                        'File_Name' => $folder->File_Name,
                                        'File_Size' => $folder->File_Size ? $folder->File_Size . ' KB' : '0 KB',
                                        'ModifiedDate' => $folder->ModifiedDate,
                                        'Permission' => '',
                                        'File_img' => $folder->File_img,
                                        'Type' => 'folder', // To distinguish folders from files
                                        'NewURL'=>"FolderFile",
                                    ]);
                        });

                        $ChildFiles = ChildFileManagement::where("Parent_File_ID",$File_structure->id)
                        ->where("resort_id"   , $this->resort->resort_id)
                        ->get()->map(function($i) 
                        {

                            // FoLderStructure
                        
                            $imgExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp'];
                            $docExtensions = ['doc', 'docx',  'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'rtf'];
                            $zipExtensions = ['zip', 'rar', '7z', 'tar', 'gz'];
                            $audioExtensions = ['mp3', 'wav', 'ogg', 'm4a'];
                            $videoExtensions = ['mp4', 'avi', 'mkv', 'mov', 'wmv'];

                                        

                            // FiLes Structure
                            $img='';
                            $i->new_id = base64_encode($i->id);
                            $i->File_Name =  !empty($i->NewFileName) ?   htmlspecialchars($i->NewFileName, ENT_QUOTES, 'UTF-8') : htmlspecialchars($i->File_Name, ENT_QUOTES, 'UTF-8');
                            $i->ModifiedDate = $i->updated_at->format('d M Y');
                            $i->Permission = URL::asset(path: 'resorts_assets/images/user-4.svg');
                            $i->File_Size = $i->File_Size.' KB';

                        
                            if (in_array($i->File_Extension, $imgExtensions)) {
                                $img = URL::asset('resorts_assets/images/image.svg'); // Image icon
                            } elseif (in_array($i->File_Extension, haystack: $docExtensions)) {
                                $img = URL::asset('resorts_assets/images/word.svg'); // Document icon
                            } elseif (in_array($i->File_Extension, $zipExtensions)) {
                                $img = URL::asset('resorts_assets/images/zip.svg'); // Archive icon
                            } elseif (in_array($i->File_Extension, $audioExtensions)) {
                                $img = URL::asset('resorts_assets/images/audio.svg'); // Audio file icon
                            } elseif (in_array($i->File_Extension, $videoExtensions)) {
                                $img = URL::asset('resorts_assets/images/video.svg'); // Video file icon
                            } 
                            elseif ($i->File_Extension ==  "pdf") {
                                $img = URL::asset('resorts_assets/images/pdf1.svg'); // Video file icon
                            } 
                            
                            else {
                                $img = URL::asset('resorts_assets/images/default.svg'); // Default icon
                            }
                        
                                $i->NewURL = "InternaFile";// URL valid for 10 minutes
                        
                            $i->unique_id = $i->unique_id;
                            $i->File_img = $img;
                            return $i;    
                        })
                        ->each(function ($file) use ($mergedFiles, $flag, $folderGranted) {

                            $filePermission = $this->fileListingPermission($file, $flag, $folderGranted);
                            if(isset($filePermission['type']) && $filePermission['type'] == true)
                            {
                                    $emp='<div class="user-ovImg user-ovImgTable">';
                                    if(array_key_exists('emp',$filePermission))
                                    {
                                        foreach($filePermission['emp'] as $f)
                                        {
                                            $emp.='<div class="img-circle"> <img src="'.$f['profile'].'"></div>';
                                        }
                                    }

                                    $emp.="</div>";
                                        $mergedFiles->push([
                                            'id' => $file->id,
                                            'unique_id'=>$file->unique_id,
                                            'new_id' => $file->new_id,
                                            'File_Name' => $file->File_Name,
                                            'File_Size' => $file->File_Size,
                                            'ModifiedDate' => $file->ModifiedDate,
                                            'Permission' => $emp,
                                            'File_img' => $file->File_img,
                                            'Badge' => $this->policyBadge($file),
                                            'Type' => 'file', // To distinguish folders from files
                                            'NewURL' => $file->NewURL// File URL if available
                                        ]);
                                }
                        });

                        $tr='';
                        $mergedFiles = $mergedFiles->values();
                        if($mergedFiles->isNotEmpty())
                        {
                            foreach( $mergedFiles as $f)
                            {
                                $tr .= '<tr>
                                            <td>
                                                    <div class="form-check no-label">
                                                        <input class="form-check-input internacheck checkCheck d-none" type="checkbox" name="FilesName[]" value="'.$f['unique_id'].'" >
                                                    </div>
                                            <td> <a href="javascript:void(0)" class="OpenFileorFolder" data-unique_id = "'. $f['unique_id'].'" data-url = "'. $f['NewURL'].'"> <img src="' . $f['File_img'] . '" alt="images"> ' . $f['File_Name'] . '</a>' . ($f['Badge'] ?? '') . '</td>
                                            <td>' . $f['File_Size'] . ' </td>
                                            <td>' . $f['ModifiedDate'] . '</td>
                                            <td>' . $f['Permission']. '</td>
                                            <td>
                                                <div class="context-btn" data-name="'.$f['File_Name'].'" data-id="'.$f['unique_id'].'" > <i class="fa-solid fa-ellipsis"></i></div>
                                            </td>
                                        </tr>';
                            }
                        }
                        else 
                        {
                            $tr = '<tr><td colspan="8" style="text-align: center;">No record found </td></tr>';

                        }
                        $breadcrumb = "";
                        $breadcrumbs = [];
                        
                        $File_structure = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                                            ->where('Folder_unique_id', $unique_id)
                                                            ->first();
                        if ($File_structure) {
                            $current_folder = $File_structure;
                            
                            // FM C1: the trail stops at the top of what this user may see (no names above a shared folder).
                            while ($current_folder && $this->canSeeFolder($current_folder))
                            {
                                $breadcrumbs[] = "<li class='breadcrumb-item '><a class='OpenFileorFolder' data-url='FolderFile' data-unique_id='{$current_folder->Folder_unique_id}' href='javascript:void(0)'>{$current_folder->Folder_Name}</a></li>";
                                $current_folder = FilemangementSystem::where('id', $current_folder->UnderON)
                                    ->where('resort_id', $this->resort->resort_id)
                                    ->first();
                            }
                        }
                        $breadcrumbs = array_reverse($breadcrumbs);

                        if (!empty($breadcrumbs)) {
                    
                            $lastIndex = count($breadcrumbs) - 1;
                    

                    
                                $breadcrumbs[$lastIndex] = str_replace(
                                    "<li class='breadcrumb-item '>", // Match exact structure
                                    "<li class='breadcrumb-item active'>", // Replace with active class
                                    $breadcrumbs[$lastIndex]
                                );
                        
                            
                        }

                        $breadcrumb = implode("", $breadcrumbs);
                    return response()->json(['success' => true, 'data' => $tr ,"newUrL"=>"No",'breadcrumb'=>$breadcrumb], 200);
            }
            else
            {
                $ChildFiles = ChildFileManagement::where("unique_id"   , $unique_id)
                ->where("resort_id"   , $this->resort->resort_id)->first();
                $tr="";

                // Per-user access gate. Without this, any logged-in user at
                // the resort could open any file (including other employees'
                // personal folders) just by passing the file's unique_id —
                // which is rendered in the file list HTML, so it leaks.
                // FilePermissions() returns ['type' => true|false] depending
                // on the viewer's rank + dept + whether they own the
                // categorized folder. Non-HR HOD/EXCOM/Line-Worker viewing
                // someone else's folder file fails this check.
                if (!isset($ChildFiles)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'File not found.'
                    ], 404);
                }
                // Look up the parent folder to derive the folder type
                // (categorized vs uncategorized) — FilePermissions branches
                // on it.
                // FM H3/C1: the same rule as the download route — FilePermissions, a share of the file or of any
                // folder above it, own tree; system folders for the HR head only.
                if (!FileAccess::canAccessFile($this->resort, $ChildFiles)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You do not have permission to view this file.'
                    ], 403);
                }

                if (StorageHelper::disk()->exists($ChildFiles->File_Path)) {

                        $rawData = StorageHelper::disk()->get($ChildFiles->File_Path);

                        if (empty($rawData)) {
                            return response()->json([
                                'success' => false,
                                'message' => 'This file is empty and cannot be opened.'
                            ], 422);
                        }

                        // Files saved through the AES-256-CBC pipeline carry a
                        // `.enc` suffix and a 16-byte IV prepended to the cipher
                        // text. Earlier uploads (pre-encryption rollout) sit on
                        // disk as plain bytes — serve them as-is rather than
                        // trying to decrypt random binary, which 500s with
                        // "wrong final block length".
                        $isEncrypted = substr($ChildFiles->File_Path, -4) === '.enc';

                        if ($isEncrypted) {
                            if (strlen($rawData) < 16) {
                                return response()->json([
                                    'success' => false,
                                    'message' => 'This file is corrupted and cannot be opened. Please re-upload it.'
                                ], 422);
                            }

                            $key = \App\Helpers\Common::fileEncryptionKey();
                            $iv  = substr($rawData, 0, 16);
                            $cipherText = substr($rawData, 16);

                            $decryptedData = openssl_decrypt(
                                $cipherText,
                                'aes-256-cbc',
                                $key,
                                OPENSSL_RAW_DATA,
                                $iv
                            );

                            if ($decryptedData === false) {
                                // Don't 500 — log + show a clean message. This
                                // usually means the file was encrypted with a
                                // different ENCRYPTION_KEY than the current one.
                                \Log::warning('FileManage: decryption failed', [
                                    'file_id'       => $ChildFiles->id,
                                    'path'          => $ChildFiles->File_Path,
                                    'openssl_error' => openssl_error_string(),
                                ]);
                                return response()->json([
                                    'success' => false,
                                    'message' => 'This file cannot be opened. It may have been uploaded with a different encryption key. Please re-upload it.'
                                ], 422);
                            }
                        } else {
                            // Legacy plain file — no decryption needed.
                            $decryptedData = $rawData;
                        }
                        
                        // Generate decrypted filename
                        $decryptedFileName = str_replace('.enc', '', basename($ChildFiles->File_Path));
        
                        $tempFilePath = "temp/decrypted_" . time() . "_{$decryptedFileName}";
                        
                        $extension = strtolower(pathinfo($decryptedFileName, PATHINFO_EXTENSION));
                        $mimeTypes = [
                            // Documents
                            'pdf' => 'application/pdf',
                            'doc' => 'application/msword',
                            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                            'xls' => 'application/vnd.ms-excel',
                            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'ppt' => 'application/vnd.ms-powerpoint',
                            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                            'txt' => 'text/plain',
                            'csv' => 'text/csv',
                            
                            'jpg' => 'image/jpeg',
                            'jpeg' => 'image/jpeg',
                            'png' => 'image/png',
                            'gif' => 'image/gif',
                            'bmp' => 'image/bmp',
                            'svg' => 'image/svg+xml',
                            'webp' => 'image/webp',
                            
                            'mp3' => 'audio/mpeg',
                            'wav' => 'audio/wav',
                            'ogg' => 'audio/ogg',
                            'flac' => 'audio/flac',
                            'aac' => 'audio/aac',
                            
                            'mp4' => 'video/mp4',
                            'mov' => 'video/quicktime',
                            'avi' => 'video/x-msvideo',
                            'mkv' => 'video/x-matroska',
                            'webm' => 'video/webm',
                            'wmv' => 'video/x-ms-wmv',
                            'flv' => 'video/x-flv',
                            
                            'zip' => 'application/zip',
                            'rar' => 'application/x-rar-compressed',
                            'tar' => 'application/x-tar',
                            'gz' => 'application/gzip',
                            '7z' => 'application/x-7z-compressed',
                            'html' => 'text/html',
                            'css' => 'text/css',
                            'js' => 'application/javascript',
                            'json' => 'application/json',
                            'xml' => 'application/xml'
                        ];
                        
                        // Set MIME type based on extension or detect if not in our map
                        if (isset($mimeTypes[$extension])) {
                            $mimeType = $mimeTypes[$extension];
                
                        } else {
                            // Fallback to file detection - may not be accurate for all file types
                            // but better than nothing for unknown extensions
                            if (function_exists('mime_content_type')) {
                                // Create a temporary file to use mime_content_type
                                $tempFile = tempnam(sys_get_temp_dir(), 'file');
                                file_put_contents($tempFile, $decryptedData);
                                $mimeType = mime_content_type($tempFile);
                                unlink($tempFile); // Clean up
                            } else if (class_exists('finfo')) {
                                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                                $mimeType = $finfo->buffer($decryptedData);
                            } else {
                                // If all detection methods fail, use binary as default
                                $mimeType = 'application/octet-stream';
                            }
                        }
                        
                        // Store the decrypted file with proper content type
                        StorageHelper::disk()->put($tempFilePath, $decryptedData, [
                            'ContentType' => $mimeType
                        ]);
                        
                        // Generate a temporary URL with sufficient time window
                        $fileExtension = pathinfo($ChildFiles->File_Path, PATHINFO_EXTENSION);
                        // Get MIME type dynamically
      
                        $mimeType = match (strtolower($extension)) {
                            'mp4'  => 'video/mp4',
                            'mov'  => 'video/quicktime',
                            'avi'  => 'video/x-msvideo',
                            'pdf'  => 'application/pdf',
                            'txt'  => 'text/plain',
                            'jpg'  => 'image/jpeg',
                            'jpeg' => 'image/jpeg',
                            'png'  => 'image/png',
                            'gif'  => 'image/gif',
                            'doc', 'docx' => 'application/msword',
                            'xls', 'xlsx' => 'application/vnd.ms-excel',
                            'zip'  => 'application/zip',
                            default => 'application/octet-stream' // Fallback for unknown types
                        };
                        $newUrl = StorageHelper::temporaryUrl($tempFilePath, 30);
                    }
                    else
                    {
                        // File row exists in DB but the encrypted file is
                        // missing from storage (s3/wasabi/local). Was setting
                        // $newUrl = "No" — JS would then put "No" into the
                        // iframe src and the browser resolved it as a
                        // relative path → /resort/file-manage/No → 404.
                        // Return an explicit failure so the JS can toast a
                        // proper "File not found" message.
                        return response()->json([
                            'success' => false,
                            'message' => 'This file is no longer available in storage. It may have been deleted or never finished uploading.'
                        ], 404);
                    }
                return response()->json(['success' => true, 'data' => $tr, 'NewURLshow' => $newUrl,    'mimeType' => $mimeType], 200);
            }
        }
        public function EmployeesFolderMangement(Request $request)
        {

        if(Common::checkRouteWisePermission('Employees.Documents',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
            $page_title = 'Employees File Management';


            // Sidebar folder list scoping. Privileged users (HR / GM /
            // MGR / MD / HR-dept HOD-EXCOM / master) see every folder at
            // the resort. Everyone else sees ONLY their own categorized
            // folder (matched by Folder_Name == their Emp_id) PLUS any
            // folders explicitly shared with them (via FileShare).
            // Without this filter, a Chief Engineer (rank 1 / 2 in a
            // non-HR dept) saw every other employee's folder name in the
            // sidebar even though they couldn't open the files inside.
            $allowedFolderIds = $this->visibleFolderIdsForCurrentUser();

            $allBuilder = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                            ->where("Folder_Type", "categorized")
                                            ->orderByDesc('id');
            $rootBuilder = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                            ->where('UnderON', 0)
                                            ->where("Folder_Type", "categorized")
                                            ->orderByDesc('id');
            if (is_array($allowedFolderIds)) {
                // empty array → user has no folders → show nothing
                $allBuilder->whereIn('id', $allowedFolderIds ?: [0]);
                $rootBuilder->whereIn('id', $allowedFolderIds ?: [0]);
            }
            // Per-employee filter — used when the Employee Detail page
            // "File Management" tab forwards ?emp_code=<Emp_id>. Each
            // active employee's categorized folder is named after their
            // Emp_id (e.g. "DR-22"; see Employee::created hook), so a
            // Folder_Name match scopes the listing to just that folder.
            // Authorization filter above still wins — privileged users
            // see the folder, restricted users only if they had access.
            if ($request->filled('emp_code')) {
                $empCode = (string) $request->emp_code;
                $allBuilder->where('Folder_Name', $empCode);
                $rootBuilder->where('Folder_Name', $empCode);
            }
            $AllFolderList = $allBuilder->get();
            $FolderList    = $rootBuilder->get();

            // Folders for employees are auto-created with Folder_Name =
            // Employee Emp_id (e.g. "DR-19") — see EmployeeController:403.
            // The DB key stays the Emp_id (other lookups depend on that),
            // but the UI should show the name too. Build a one-shot
            // Emp_id → "Name (Emp_id)" map and decorate each folder's
            // Display_Name. Folders that don't match an Emp_id keep their
            // raw Folder_Name (manually-created folders / non-employee
            // categories).
            $empIds = $FolderList->pluck('Folder_Name')->merge($AllFolderList->pluck('Folder_Name'))->unique()->filter()->values();
            $empNameByEmpId = [];
            if ($empIds->isNotEmpty()) {
                // Use a real SELECT (not pluck-with-DB::raw — that misreads
                // the SQL alias as a property name and throws "Undefined
                // property" on rows where the join nullified the value).
                $empRows = DB::table('employees as e')
                    ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                    ->where('e.resort_id', $this->resort->resort_id)
                    ->whereIn('e.Emp_id', $empIds)
                    ->get(['e.Emp_id', 'ra.first_name', 'ra.last_name']);
                foreach ($empRows as $row) {
                    $empNameByEmpId[$row->Emp_id] = trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
                }
            }
            // Identify which of the visible folders the current user got
            // through a share (vs. their own) so the view can mark them
            // with a SHARED badge. Privileged users get an empty set
            // (everything they see is "theirs to govern", not shared TO
            // them).
            $sharedFolderIdSet = [];
            $currentEmp = optional($this->resort)->GetEmployee;
            if ($currentEmp && is_array($allowedFolderIds)) {
                $sharedFolderIdSet = array_flip(\App\Http\Controllers\Resorts\FileManagment\FileShareController::visibleSharedFolderIdsFor($currentEmp));
            }

            $decorate = function ($folder) use ($empNameByEmpId, $sharedFolderIdSet) {
                $folder->Is_Shared = isset($sharedFolderIdSet[$folder->id]);
                $name = $empNameByEmpId[$folder->Folder_Name] ?? null;
                $folder->Display_Name = $name
                    ? trim($name) . ' (' . $folder->Folder_Name . ')'
                    : $folder->Folder_Name;
                return $folder;
            };
            $FolderList    = $FolderList->map($decorate);
            $AllFolderList = $AllFolderList->map($decorate);

            $department = ResortDepartment::where('resort_id', $this->resort->resort_id)->get();

            return view('resorts.FileManagment.FolderMangement.EmployeeDocuments',compact('department','page_title','FolderList','AllFolderList'));
        }

        public function CreateEmployeeFolder(Request $request)
        {

            $main_folder = $this->resort->resort->resort_id;
            $Folder_Name = $request->Folder_Name;
            $id          = isset($request->id) ?  base64_decode($request->id) : 0; 
            $resortId = $this->resort->resort_id;
            // FM M7 (rule 11): a folder name is unique only within its own parent.
            $parentForUnique = $request->flag == 'Main' ? 0 : (int) base64_decode((string) $request->flag);
            // Same always-true isset($id) condition fixed in CreateFolder() above.
            if($id == 0)
            {
                $validator = Validator::make($request->all(), [
                                        'Folder_Name' => [
                                            'required',
                                            'string',
                                            'max:255',
                                            Rule::unique('filemangement_systems')->where(function ($query) use ($parentForUnique) {
                                                return $query->where('resort_id', $this->resort->resort_id)
                                                            ->where('Folder_Type', 'categorized')
                                                            ->where('UnderON', $parentForUnique);
                                            }),
                                        ],
                                    ], [
                                        'Folder_Name.required' => 'The folder name is required.',
                                        'Folder_Name.string' => 'The folder name must be a valid string.',
                                        'Folder_Name.max' => 'The folder name must not exceed 255 characters.',
                                        'Folder_Name.unique' => 'A folder with this name already exists here.',
                                   
                                    ]);
                                }
            else
            {
                $validator = Validator::make($request->all(), [
                                                        'Folder_Name' => [
                                                            'required',
                                                            'string',
                                                            'max:255',
                                                            Rule::unique('filemangement_systems')->ignore($id)->where(function ($query) use ($parentForUnique) {
                                                                return $query->where('resort_id', $this->resort->resort_id)
                                                                            ->where('Folder_Type', 'categorized')
                                                                            ->where('UnderON', $parentForUnique);
                                                            }),
                                                        ],
                                                    ], [
                                                        'Folder_Name.required' => 'The folder name is required.',
                                                        'Folder_Name.string' => 'The folder name must be a valid string.',
                                                        'Folder_Name.max' => 'The folder name must not exceed 255 characters.',
                                                        'Folder_Name.unique' => 'A folder with this name already exists here.',
                                                        'Folder_Type.in' => 'The folder type must be "categorized".',
                                                    ]);
                
            }
        
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

                $uniqueString = substr(md5(uniqid($request->Folder_Name, true)), 0, 10);
                $flag  = $request->flag;
                if($flag == 'Main')
                {
                    $UnderON = 0;
                    $FilemangementSystem = null;
                }
                else
                {
                    $UnderON = base64_decode($flag);
                    // Scope by resort_id — $UnderON is client-supplied
                    // (base64-decoded), so an unscoped find() would let a
                    // caller point a new folder's parent at another
                    // resort's folder id.
                    $FilemangementSystem = FilemangementSystem::where('id', $UnderON)
                        ->where('resort_id', $resortId)
                        ->first();
                    if (!$FilemangementSystem) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Parent folder not found.'
                        ], 404);
                    }
                }

                // $id is client-supplied (base64-decoded). If it's an edit
                // (id != 0), confirm the target folder actually belongs to
                // this resort before updateOrCreate() below — otherwise
                // submitting another resort's row id would update (and
                // re-tenant) that foreign row.
                if ($deny = $this->folderEditGuard($id, $UnderON, $FilemangementSystem, $Folder_Name, 'categorized', $existing)) {
                    return $deny;
                }
                // L3: a sub-folder may not carry an employee code — that name is reserved for the person's own root folder.
                // Verify-3 L3: nor may any new folder take the code the next new employee will get.
                // W2-A: the next-code rule applies to edits too.
                if (((int) $UnderON !== 0 && $this->isReservedFolderName($Folder_Name))
                    || strcasecmp(trim((string) $Folder_Name), Common::nextEmployeeId($resortId)) === 0) {
                    return response()->json(['success' => false, 'errors' => ['Folder_Name' => ['This name is an employee code and is reserved for that employee\'s own folder.']]], 422);
                }

                    DB::beginTransaction();
                    try
                    {
                        // An edit keeps the folder's type and storage id (W2-1): only name and parent change.
                        FilemangementSystem::updateOrCreate(["id"=>$id], ['resort_id' => $resortId, 'Folder_Name' => $Folder_Name, 'UnderON' => $UnderON]
                            + ($existing ? [] : ['Folder_unique_id' => $uniqueString, 'Folder_Type' => 'categorized']));
                        // W2-A: a share made under the old parent must not follow the folder to its new place.
                        if ($existing && (int) $existing->UnderON !== (int) $UnderON) {
                            FileShare::where('resort_id', $resortId)->where('shareable_type', 'folder')->where('shareable_id', $existing->id)->delete();
                        }
                    
                        
                        if($UnderON !=0)
                        { 
                            $folderPath = $main_folder . '/public/categorized/' .$FilemangementSystem->Folder_unique_id . '/' . $uniqueString . '/.gitkeep';
                        }
                        else
                        {
                            $folderPath = $main_folder . '/public/categorized/' . $uniqueString . '/.gitkeep';
                        }

                        if (!$existing) {
                            StorageHelper::disk()->put($folderPath, '');
                        }
                        DB::commit();
                    } 
                    catch (S3Exception $e) 
                    {
                        Log::error('AWS S3 Exception: ' . $e->getAwsErrorMessage());
                         DB::rollBack();

                        return response()->json([
                            'status' => 'error',
                            'message' => 'AWS S3 error: ' . $e->getAwsErrorMessage(),
                        ], 500);
                    } catch (Exception $e) {
                        Log::error('General S3 Storage Error: ' . $e->getMessage());
                        DB::rollBack();
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Storage error: ' . $e->getMessage(),
                        ], 500);
                    }
                    $FolderList = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                                // ->where('UnderON', 0)
                                                ->where("Folder_Type", "uncategorized")
                                                ->orderByDesc('id')
                                                ->get();
                    $string = '';

                    foreach ($FolderList as $f) 
                    {
                        $string .= '<div class="selectFolderLocation-block">
                                        <img src="' . URL::asset('resorts_assets/images/folder.svg') . '" alt="image">
                                        <div>
                                            <input type="text" class="form-control d-none" placeholder="New Folder |" />
                                            <h5>' . htmlspecialchars($f->Folder_Name, ENT_QUOTES, 'UTF-8') . '</h5>
                                        </div>
                                        <a href="javascript:void(0)" class="btn-tableIcon btnIcon-yellow selFolLoc-edit" data-name="'.e($f->Folder_Name).'" data-id="' . base64_encode($f->id) . '">
                                            <i class="fa-solid fa-pen-to-square"></i>
                                        </a>
                                    </div>';
                    }
                    $msg ='';
                    if($id !=0)
                    {
                        $msg = 'Folder updated successfully';
                    }
                    else
                    {
                        $msg = 'Folder created successfully';
                    }
                return response()->json(['success' => true, 'message' => $msg,'data'=>$string], 200);
        }
        // ================================= End of Employee File  =====================================//
        // public function MoveFolder(Request $request)
        // {
        //     $FolderName = $request->FolderName[0] ?? null;
        //     $FilesName = $request->FilesName ?? null;
        //     if (!$FolderName || !$FilesName) {
        //         return response()->json(['success' => false, 'message' => 'Invalid folder or file selection.'], 400);
        //     }
        //     $parent = FilemangementSystem::where("resort_id", $this->resort->resort_id)
        //         ->where("Folder_unique_id", $FolderName)
        //         ->first();
        //         $main_folder = $this->resort->resort->resort_id;
        //     if (!$parent) {
        //         return response()->json(['success' => false, 'message' => 'Parent folder not found.'], 404);
        //     }
        //     $main_folder = $this->resort->resort->resort_id;
        //     $newFolderPath = "{$main_folder}/public/{$parent->Folder_unique_id}/";
        //     if (is_array($FilesName)) {
        //         if (is_array($FilesName)) {
        //             foreach ($FilesName as $fileUniqueId) {
        //                 $child = ChildFileManagement::where("resort_id", $this->resort->resort_id)
        //                     ->where('unique_id', $fileUniqueId)
        //                     ->first();
        //                 if ($child) {
        //                     $oldFilePath = $child->File_Path;
        //                     $newFilePath = $newFolderPath . basename($oldFilePath);
        //                     try {
        //                         StorageHelper::disk()->move($oldFilePath, $newFilePath);
        //                         $child->update([
        //                             "Parent_File_ID" => $parent->id,
        //                             "File_Path" => $newFilePath
        //                         ]);
        //                     } catch (\Exception $e) {
        //                         return response()->json(['success' => false, 'message' => 'Error moving file: ' . $e->getMessage()], 500);
        //                     }
        //                 }
        //                 else
        //                 {
        //                     $parent1 = FilemangementSystem::where("resort_id", $this->resort->resort_id)
        //                     ->where("Folder_unique_id", $FilesName)
        //                     ->first();
        //                     if(isset( $parent1->UnderON))
        //                     {
        //                         $oldfolderPath = FilemangementSystem::where("resort_id", $this->resort->resort_id)->where('id', $parent1->UnderON)->first();
        //                         $oldFolderPath = $newFolderPath = "{$main_folder}/public/{$oldfolderPath->Folder_unique_id}/";
        //                         $newFolderPath = $newFolderPath = "{$main_folder}/public/{$parent->Folder_unique_id}/";
        //                         dd($newFolderPath, $oldFolderPath);
        //                         StorageHelper::disk()->move($oldFolderPath, $newFilePath);
        //                     }
        //                 }
        //             }
        //         }    
        //     } 
        //     else 
        //     {
        //         $child = ChildFileManagement::where("resort_id", $this->resort->resort_id)
        //             ->where('unique_id', $FilesName)
        //             ->first();
                
        //         if ($child) {
        //             $child->Parent_File_ID = $parent->id;
        //             $child->save();
        //         }
        //     }
        //     $parent1 = FilemangementSystem::where("resort_id", $this->resort->resort_id)
        //         ->where("Folder_unique_id", $FilesName)
        //         ->first();
        //     if ($parent1) {
        //         FilemangementSystem::where("resort_id", $this->resort->resort_id)
        //             ->where("UnderON", $parent1->id)
        //             ->update(["UnderON" => $parent->id]);
        //         $parent1->UnderON = $parent->id;
        //         $parent1->save();
        //     }
        //     return response()->json(['success' => true,'message' => 'Successfully moved folder and selected files.'], 200);
        // }


        public function MoveFolder(Request $request)
        {
            $FolderName = $request->FolderName[0] ?? null;
            $FilesName = $request->FilesName ?? null;
        
            if (!$FolderName || !$FilesName) {
                return response()->json(['success' => false, 'message' => 'Invalid folder or file selection.'], 400);
            }
        
            // Get the parent folder where the files/folders should be moved
            $parent = FilemangementSystem::where("resort_id", $this->resort->resort_id)
                ->where("Folder_unique_id", $FolderName)
                ->first();
        
            if (!$parent) {
                return response()->json(['success' => false, 'message' => 'Parent folder not found.'], 404);
            }

            // FM-03: destination folder had no ownership/visibility check —
            // any resort user could move files/folders into any other
            // employee's categorized folder, same gap as the upload endpoint.
            if (!$this->canManageFolder($parent)) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to move items into this folder.'], 403);
            }
            if ($deny = $this->policyFolderGuard([$parent->id])) {
                return $deny;
            }

            $main_folder = $this->resort->resort->resort_id;
            $newFolderPath = "{$main_folder}/public/{$parent->Folder_unique_id}/";
        
            if (is_array($FilesName)) {
                $done = 0;
                foreach ($FilesName as $fileUniqueId)
                {
                    $error = $this->moveFileOrFolder($fileUniqueId, $parent, $main_folder);
                    if ($error) {
                        // Earlier items stay moved; tell the user exactly where the batch stopped.
                        $data = $error->getData(true);
                        $data['message'] .= " Batch stopped: {$done} of " . count($FilesName) . " item(s) were moved before this failure; the remaining item(s) were not attempted.";
                        return response()->json($data, $error->status());
                    }
                    $done++;
                }
            } else {
                $error = $this->moveFileOrFolder($FilesName, $parent, $main_folder);
                if ($error) {
                    return $error;
                }
            }

            // Tell anyone the moved items are shared with — location changed under them.
            foreach ((array) $FilesName as $movedUniqueId) {
                $file = ChildFileManagement::where('resort_id', $this->resort->resort_id)->where('unique_id', $movedUniqueId)->first();
                $folder = $file ? null : FilemangementSystem::where('resort_id', $this->resort->resort_id)->where('Folder_unique_id', $movedUniqueId)->first();
                $item = $file ?? $folder;
                if (!$item) continue;
                $sharedWith = $this->sharedEmployeeIdsFor($file ? 'file' : 'folder', $item->id);
                if (empty($sharedWith)) continue;
                try {
                    Common::notifyEmployees(
                        $this->resort->resort_id,
                        $sharedWith,
                        $file ? 'Shared File Moved' : 'Shared Folder Moved',
                        'A ' . ($file ? 'file' : 'folder') . ' shared with you ("' . ($file ? $file->File_Name : $folder->Folder_name) . '") was moved to "' . $parent->Folder_name . '".',
                        'File Management',
                        $item->id
                    );
                } catch (\Exception $e) {
                    \Log::warning('File move notification failed: ' . $e->getMessage());
                }
            }

            return response()->json(['success' => true, 'message' => 'Successfully moved folder and selected files.'], 200);
        }

        /**
         * Handles moving either a file or a folder to a new location.
         * Returns null on success, or a JSON error response on failure.
         */
        private function moveFileOrFolder($fileUniqueId, $parent, $main_folder)
        {
            // Check if it's a file
            $child = ChildFileManagement::where("resort_id", $this->resort->resort_id)
                ->where('unique_id', $fileUniqueId)
                ->first();

            if ($child) {
                if (!$this->canManageFile($child)) {
                    return response()->json(['success' => false, 'message' => 'You do not have permission to move this file.'], 403);
                }
                if ($deny = $this->policyFolderGuard([$child->Parent_File_ID])) {
                    return $deny;
                }
                // Move the file to the new folder
                $oldFilePath = $child->File_Path;
                $newFilePath = "{$main_folder}/public/{$parent->Folder_Type}/{$parent->Folder_unique_id}/" . basename($oldFilePath);

                try {
                    if (!StorageHelper::disk()->move($oldFilePath, $newFilePath)) {
                        throw new \RuntimeException('file not found or could not be moved in storage');
                    }
                } catch (\Exception $e) {
                    Log::error("File move failed, nothing changed. {$oldFilePath} -> {$newFilePath}: " . $e->getMessage());
                    return response()->json(['success' => false, 'message' => 'Error moving file: ' . $e->getMessage()], 500);
                }

                DB::beginTransaction();
                try {
                    $child->update([
                        "Parent_File_ID" => $parent->id,
                        "File_Path" => $newFilePath
                    ]);
                    // A restored version and the current file can be the same stored object.
                    FileVersion::where('file_id', $child->id)->where('file_path', $oldFilePath)->update(['file_path' => $newFilePath]);
                    DB::commit();
                } catch (\Exception $e) {
                    DB::rollBack();

                    // Compensate: move the file back so storage and DB agree again.
                    try {
                        if (!StorageHelper::disk()->move($newFilePath, $oldFilePath)) {
                            throw new \RuntimeException('move back returned false');
                        }
                        Log::error("File move for unique_id {$fileUniqueId} failed and was rolled back cleanly. Error: " . $e->getMessage());
                        return response()->json(['success' => false, 'message' => 'Error moving file, no changes were made: ' . $e->getMessage()], 500);
                    } catch (\Exception $rollbackException) {
                        Log::emergency("File move rollback failed for unique_id {$fileUniqueId}: file is now at '{$newFilePath}' but DB still points to '{$oldFilePath}'. Rollback error: " . $rollbackException->getMessage() . ". Original error: " . $e->getMessage());
                        return response()->json(['success' => false, 'message' => 'File moved but its record could not be updated, and automatic recovery failed — contact support immediately: ' . $e->getMessage()], 500);
                    }
                }

                return null;
            }

            // It's a folder, move the entire folder
            return $this->moveFolderWithContents($fileUniqueId, $parent, $main_folder);
        }

        /**
         * Moves a folder and all its contents to a new parent folder.
         * Returns null on success, or a JSON error response on failure.
         */
        private function moveFolderWithContents($folderUniqueId, $parent, $main_folder)
        {
            $folder = FilemangementSystem::where("resort_id", $this->resort->resort_id)
                ->where("Folder_unique_id", $folderUniqueId)
                ->first();

            if (!$folder) {
                return response()->json(['success' => false, 'message' => 'File or folder not found. It may have been deleted.'], 404);
            }

            // FM-03: moving a whole folder had no ownership/visibility check
            // — any resort user could relocate any other employee's
            // categorized folder just by knowing its unique_id.
            if (!$this->canManageFolder($folder)) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to move this folder.'], 403);
            }
            if ($deny = $this->policyFolderGuard([$folder->id])) {
                return $deny;
            }

            // Verify-3 L3: never into itself or one of its own sub-folders (the tree would become unreachable).
            for ($cursor = $parent, $depth = 0; $cursor && $depth < 50; $depth++) {
                if ((int) $cursor->id === (int) $folder->id) {
                    return response()->json(['success' => false, 'message' => 'A folder cannot be moved into itself or one of its own sub-folders.'], 422);
                }
                $cursor = (int) $cursor->UnderON === 0 ? null
                    : FilemangementSystem::where('resort_id', $this->resort->resort_id)->where('id', $cursor->UnderON)->first();
            }

            // FM H4 (rule 11): moving a folder takes everything inside along. Only the folder's own parent changes —
            // its sub-folders keep pointing at it (they used to be re-parented out of it) and every file keeps its
            // stored File_Path (blobs are found by path, not by folder), so storage is not touched. A top-level
            // folder may move too; an employee's own root folder never does.
            if ($this->isEmployeeRootFolder($folder)) {
                return response()->json(['success' => false, 'message' => "An employee's own folder cannot be moved."], 403);
            }
            if ($folder->Folder_Type !== $parent->Folder_Type) {
                return response()->json(['success' => false, 'message' => 'A folder cannot be moved between employee documents and admin documents.'], 422);
            }

            DB::beginTransaction();
            try {
                $folder->UnderON = $parent->id;
                $folder->save();
                // FM L7: like editing a folder's parent (W2-A), a share made in the old place does not follow it.
                FileShare::where('resort_id', $this->resort->resort_id)->where('shareable_type', 'folder')->where('shareable_id', $folder->id)->delete();
                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                Log::error("Folder move for '{$folderUniqueId}' failed, nothing changed: " . $e->getMessage());
                return response()->json(['success' => false, 'message' => 'Error moving folder, no changes were made.'], 500);
            }

            return null;
        }

        public function AdvanceSearch(Request $request)
        {
            $Folder_id = $request->Folder_id;
            $file_name = $request->file_name;
            $MainFolderType = $request->MainFolderType;
            $file_type = $request->file_type;
            $date_modified = $request->date_modified;
            $folder_type = $request->folder_id;
            $department   = $request->department;
            $flag        = $request->flag;
                $parent = FilemangementSystem::where("resort_id", $this->resort->resort_id)
                            ->where("Folder_unique_id", $Folder_id)
                            ->first();
            
                if (!$parent || !$this->canSeeFolder($parent)) { // FM C1
                    return response()->json(['success' => false, 'message' => 'Folder not found.'], 404);
                }
                $hideSystem = $this->visibleFolderIdsForCurrentUser() !== null;
                $folderGranted = $parent->Folder_Type === 'categorized' && $hideSystem; // FM H3

              $parent_unique_id = $parent->Folder_unique_id;
              $mergedFiles = collect();

                $File_structure1 = FilemangementSystem::where('resort_id', $this->resort->resort_id)
                                ->where('UnderON', $parent->id)
                                ->where('Folder_Type',$flag)
                                ->when($hideSystem, fn ($q) => $q->where('is_system_generated', false))
                                ->orderByDesc('Folder_Name')

                                ->get()
                                ->map(function($ak)
                                {
                                    $img='';
                                    $ak->new_id = base64_encode($ak->id);
                                    $ak->File_Name = htmlspecialchars($ak->Folder_Name, ENT_QUOTES, 'UTF-8');
                                    $ak->ModifiedDate = $ak->updated_at->format('d M Y');
                                    $ak->Permission = URL::asset('resorts_assets/images/user-4.svg');
                                    $File_Size = ChildFileManagement::where("Parent_File_ID", $ak->id)
                                                                    ->where("resort_id", $this->resort->resort_id)
                                                                    ->sum('File_Size');
                                    $ak->File_Size = $File_Size;
                                    $ak->Permission = URL::asset( 'resorts_assets/images/user-4.svg');
                                    $ak->File_img =  URL::asset('resorts_assets/images/folder.svg');
                                    $ak->unique_id = $ak->Folder_unique_id;
                                    return $ak;
                                })->each(function ($folder) use ($mergedFiles ,$parent_unique_id ) 
                                {
                                        $mergedFiles->push([
                                            'id' => $folder->id,
                                            'Parent_File_ID'=>$parent_unique_id,
                                            'unique_id'=>$folder->unique_id,
                                            'new_id' => $folder->new_id,
                                            'File_Name' => $folder->File_Name,
                                            'File_Size' => $folder->File_Size ? $folder->File_Size . 'KB' : '0 KB',
                                            'ModifiedDate' => $folder->ModifiedDate,
                                            'Permission' => '',
                                            'File_img' => $folder->File_img,
                                            'Type' => 'folder', // To distinguish folders from files
                                            'NewURL'=>"FolderFile",
                                        ]);
                                });
                  
                $childQuery = ChildFileManagement::where("resort_id", $this->resort->resort_id)
                    ->where("Parent_File_ID", $parent->id);
                    if (!empty($file_name)) {
                        // Grouped: a bare orWhere escaped the resort/folder filter (R11-M1).
                        $childQuery->where(function ($q) use ($file_name) {
                            $q->where("file_name", "LIKE", "%{$file_name}%")
                              ->orWhere("NewFileName", "LIKE", "%{$file_name}%");
                        });
                    }
                    
                    if (!empty($file_type)) 
                    {
       
                        $childQuery->where("file_type", "LIKE", "%{$file_type}%");
                    }
                    
                    if (!empty($date_modified)) 
                    {
                        $previousDate = Carbon::now()->subDays((int) $date_modified)->toDateString();
                        $childQuery->whereDate("updated_at", ">=", $previousDate); // FM L4: within the last N days
                    }
                    $childQuery = $childQuery->get()
                    ->map(function($i) {
                        $imgExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp'];
                        $docExtensions = ['doc', 'docx',  'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'rtf'];
                        $zipExtensions = ['zip', 'rar', '7z', 'tar', 'gz'];
                        $audioExtensions = ['mp3', 'wav', 'ogg', 'm4a'];
                        $videoExtensions = ['mp4', 'avi', 'mkv', 'mov', 'wmv'];

                        $img='';
                        $i->new_id = base64_encode($i->id);
                        $i->File_Name =  !empty($i->NewFileName) ?   htmlspecialchars($i->NewFileName, ENT_QUOTES, 'UTF-8') : htmlspecialchars($i->File_Name, ENT_QUOTES, 'UTF-8');
                        $i->ModifiedDate = $i->updated_at->format('d M Y');
                        $i->Permission = URL::asset(path: 'resorts_assets/images/user-4.svg');
                        $i->File_Size = $i->File_Size.' KB';
                        if (in_array($i->File_Extension, $imgExtensions)) {
                            $img = URL::asset('resorts_assets/images/image.svg'); // Image icon
                        } elseif (in_array($i->File_Extension, haystack: $docExtensions)) {
                            $img = URL::asset('resorts_assets/images/word.svg'); // Document icon
                        } elseif (in_array($i->File_Extension, $zipExtensions)) {
                            $img = URL::asset('resorts_assets/images/zip.svg'); // Archive icon
                        } elseif (in_array($i->File_Extension, $audioExtensions)) {
                            $img = URL::asset('resorts_assets/images/audio.svg'); // Audio file icon
                        } elseif (in_array($i->File_Extension, $videoExtensions)) {
                            $img = URL::asset('resorts_assets/images/video.svg'); // Video file icon
                        } 
                        elseif ($i->File_Extension ==  "pdf") {
                            $img = URL::asset('resorts_assets/images/pdf1.svg'); // Video file icon
                        } 
                        else
                        {
                            $img = URL::asset('resorts_assets/images/default.svg'); // Default icon
                        }
                    
                            $i->NewURL = "InternaFile";// URL valid for 10 minutes
                    
                        $i->unique_id = $i->unique_id;
                        $i->File_img = $img;
                        return $i;    
                    })
                    ->each(function ($file) use ($mergedFiles,$parent_unique_id ,$flag, $folderGranted)
                    {
                        $filePermission = $this->fileListingPermission($file, $flag, $folderGranted);
                        
                        if(isset($filePermission['type']) && $filePermission['type'] == true)
                        {
                            $emp='<div class="user-ovImg user-ovImgTable">';
                            if(array_key_exists('emp',$filePermission))
                            {
                                foreach($filePermission['emp'] as $f)
                                {
                                    $emp.='<div class="img-circle"> <img src="'.$f['profile'].'"></div>';
                                }
                            }
                            $emp.="</div>";
                                $mergedFiles->push([
                                    'id' => $file->id,
                                    'Parent_File_ID'=>$parent_unique_id,
                                    'unique_id'=>$file->unique_id,
                                    'new_id' => $file->new_id,
                                    'File_Name' => $file->File_Name,
                                    'File_Size' => $file->File_Size,
                                    'ModifiedDate' => $file->ModifiedDate,
                                    'Permission' => $emp,
                                    'File_img' => $file->File_img,
                                            'Badge' => $this->policyBadge($file),
                                    'Type' => 'file', // To distinguish folders from files
                                    'NewURL' => $file->NewURL// File URL if available
                                ]);
                        }

                        
                    });
                $mergedFiles = $mergedFiles->values();

                $tr ='';
                
             
                if($mergedFiles->isNotEmpty())
                {
                    foreach( $mergedFiles as $f)
                    {              
                        $tr .= '<tr>
                                    <td>
                                            <div class="form-check no-label">
                                                <input class="form-check-input internacheck checkCheck d-none" type="checkbox" name="FilesName[]" data-id="'.$f['Parent_File_ID'].'" value="'.$f['unique_id'].'" >
                                            </div>
                                    <td> <a href="javascript:void(0)" class="OpenFileorFolder " data-unique_id = "'. $f['unique_id'].'" data-url = "'. $f['NewURL'].'"> <img src="' . $f['File_img'] . '" alt="images"> ' . $f['File_Name'] . '</a>' . ($f['Badge'] ?? '') . '</td>
                                    <td>' . $f['File_Size'] . ' </td>
                                    <td>' . $f['ModifiedDate'] . '</td>
                                    <td>'.$f['Permission'].'</td>
                                    <td>
                                        <div class="context-btn" data-name="'.$f['File_Name'].'" data-id="'.$f['unique_id'].'" > <i class="fa-solid fa-ellipsis"></i></div>
                                    </td>
                                </tr>';
                    }
                }
                else
                {
                    $tr = '<tr><td colspan="8" style="text-align: center;">No record found </td></tr>';
                }
                return response()->json(['success' => true, 'data' => $tr], 200);
        }


        public function AuditLogsList(Request $request)
        {
            abort_unless(Common::isFileManagementPrivileged(), 403); // R11-D3: HR (and master admin) only
            // Was setting ModifiedBy to the avatar URL only, with no join to
            // resort_admins, so the column rendered just an avatar img and
            // the name never showed up. Join resort_admins to pull the name
            // and render avatar + name together.
            // FM H1 (rule 5): left join + the name stored on the row, so a deleted file keeps its history.
            $ChildFiles = AuditLogs::leftJoin('child_file_management as t1', 't1.id', '=', 'audit_logs.file_id')
            ->leftJoin('resort_admins as ra', 'ra.id', '=', 'audit_logs.created_by')
            ->where('audit_logs.resort_id', $this->resort->resort_id)
            ->orderByDesc('audit_logs.id')
            ->groupBy('audit_logs.id')
            ->get([
                DB::raw("COALESCE(t1.File_Name, audit_logs.file_name) as FileName"),
                'ra.first_name as ModifierFirstName',
                'ra.last_name  as ModifierLastName',
                'audit_logs.*'
            ])
            ->map(function($i) {
                $i->ModifierName  = trim(($i->ModifierFirstName ?? '') . ' ' . ($i->ModifierLastName ?? '')) ?: 'Unknown user';
                $i->ModifierPic   = Common::getResortUserPicture($i->created_by);
                $i->Time          = $i->created_at->format('H:i:s');
                $i->LastModified  = $i->created_at->format('d M Y');
                $i->ActionType    = $i->TypeofAction;
                return $i;
            });

                                    if ($request->ajax())
                                    {
                                        return datatables()->of($ChildFiles)
                                            ->editColumn('ActionType', function ($row) {
                                                return e($row->TypeofAction);
                                            })
                                            ->editColumn('FileName', function ($row) {
                                                return e($row->FileName); // R11-M2: user-chosen file name
                                            })
                                            ->editColumn('ModifiedBy', function ($row)
                                            {
                                                $imgUrl = $row->ModifierPic ?: asset('resorts_assets/images/user-2.svg');
                                                $name   = e($row->ModifierName);

                                                return '<div class="d-flex align-items-center gap-2">
                                                            <div class="user-ovImg user-ovImgTable"><div class="img-circle">
                                                                <img src="'.$imgUrl.'" alt="'.$name.'">
                                                            </div></div>
                                                            <span>'.$name.'</span>
                                                        </div>';
                                            })
                                            ->editColumn('LastModified', function ($row) {
                                                return $row->LastModified;
                                            })
                                            ->editColumn('Time', function ($row) {
                                                return $row->Time;
                                            })
                                            ->rawColumns(['ActionType', 'FileName', 'ModifiedBy', 'LastModified', 'Time'])
                                            ->make(true);
                                    }
                                    $page_title = "Audit Logs";
            return view('resorts.FileManagment.AuditLog.index',compact('page_title'));
        }


        public function FileVersionList(Request $request)
        {
            abort_unless(Common::isFileManagementPrivileged(), 403); // R11-D3: HR (and master admin) only
            $existingVersion = FileVersion::join('child_file_management as t1', 't1.id', '=', 'file_versions.file_id')
                                            ->join('resort_admins as t2', 't2.id', '=', 'file_versions.created_by')
                                            ->where('file_versions.resort_id', $this->resort->resort_id)
                                            ->when($request->file, fn ($q, $uid) => $q->where('t1.unique_id', $uid))
                                            // FM M2: was today only; the DataTable pages the full history.
                                            ->orderByDesc('file_versions.id')
                                            ->get(['t2.first_name','t2.last_name',
                                            't1.Parent_File_ID',
                                            't1.File_Name',
                                            't1.File_Type',
                                            't1.File_Size',
                                            't1.File_Path',
                                            't1.File_Extension',
                                            't1.File_Name as FileName',
                                            't1.NewFileName'                                           
                                            ,'file_versions.*'])
                                            ->map(function($i)
                                            {
                                                $i->FileName =  !empty($i->NewFileName) ?  $i->NewFileName : $i->FileName;
                                                $i->ModifiedBy = $i->first_name.' '.$i->last_name; 
                                                $i->Time = $i->created_at->format('H:i:s');
                                                $i->Timestamp = $i->created_at->format('d M Y h:i A');
                                                $i->Size = ($i->file_size ?? $i->File_Size) .' KB';


                                                $imgExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp'];
                                                $docExtensions = ['doc', 'docx',  'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'rtf'];
                                                $zipExtensions = ['zip', 'rar', '7z', 'tar', 'gz'];
                                                $audioExtensions = ['mp3', 'wav', 'ogg', 'm4a'];
                                                $videoExtensions = ['mp4', 'avi', 'mkv', 'mov', 'wmv'];
                                                // FiLes Structure
                                                $img='';
                                            
                                                if (in_array($i->File_Extension, $imgExtensions)) {
                                                    $img = URL::asset('resorts_assets/images/image.svg'); // Image icon
                                                } elseif (in_array($i->File_Extension, haystack: $docExtensions)) {
                                                    $img = URL::asset('resorts_assets/images/word.svg'); // Document icon
                                                } elseif (in_array($i->File_Extension, $zipExtensions)) {
                                                    $img = URL::asset('resorts_assets/images/zip.svg'); // Archive icon
                                                } 
                                                elseif (in_array($i->File_Extension, $audioExtensions)) 
                                                {
                                                    $img = URL::asset('resorts_assets/images/audio.svg'); // Audio file icon
                                                } elseif (in_array($i->File_Extension, $videoExtensions)) 
                                                {
                                                    $img = URL::asset('resorts_assets/images/video.svg'); // Video file icon
                                                } 
                                                elseif ($i->File_Extension ==  "pdf") {
                                                    $img = URL::asset('resorts_assets/images/pdf1.svg'); // Video file icon
                                                } 
                                                
                                                else {
                                                    $img = URL::asset('resorts_assets/images/default.svg'); // Default icon
                                                }
                                            
                                                    $i->NewURL = "InternaFile";// URL valid for 10 minutes
                                            
                                                $i->unique_id = $i->unique_id;
                                                $i->File_img = $img;
                                                return $i;
                                            });

                                    if ($request->ajax()) {
                                        return datatables()->of($existingVersion)
                                    
                                            ->editColumn('FileName', function ($row) {
                                                return '<img src="'.$row->File_img.'" alt="images" class="me-2"> '. e($row->FileName); // R11-M2
                                            })
                                            ->editColumn('ModifiedBy', function ($row) 
                                            {
                                            return e($row->ModifiedBy);
                                            })
                                            ->editColumn('Timestamp', function ($row) {
                                                return $row->Timestamp;
                                            })
                                            ->editColumn('Size', function ($row) {
                                                return $row->Size;
                                            })
                                            ->addColumn('Action', fn ($row) => '<a class="btn btn-sm eb-btn-neutral" href="' . route('FileManage.FileVersionOpen', $row->id) . '">Open</a> '
                                                . '<button type="button" class="btn btn-sm eb-btn-primary RestoreVersion" data-url="' . route('FileManage.FileVersionRestore', $row->id) . '" data-name="' . e('version ' . $row->version_number . ' of ' . $row->FileName) . '">Restore</button>')
                                            ->rawColumns(['FileName', 'ModifiedBy', 'Timestamp', 'Size', 'Action'])
                                            ->make(true);
                                    }
                                    $page_title = "File Version History";
            return view('resorts.FileManagment.Version.FileVersionHistory',compact('page_title'));
        }
        
        /** FM N3: the file's current content becomes a version (who uploaded it, its size), then the row takes the new content. */
        private function replaceFileContent(ChildFileManagement $file, array $attributes): void
        {
            DB::transaction(function () use ($file, $attributes) {
                ChildFileManagement::whereKey($file->id)->lockForUpdate()->first();
                FileVersion::create([
                    'resort_id'      => $file->resort_id,
                    'file_id'        => $file->id,
                    'version_number' => 1 + (int) FileVersion::where('file_id', $file->id)->max('version_number'),
                    'file_path'      => $file->File_Path,
                    'file_size'      => $file->File_Size,
                    'uploaded_by'    => (string) $file->File_Upload_By,
                ]);
                $file->fill($attributes + ['NewFileName' => null, 'File_Upload_By' => $this->resort->id])->save();
            });
        }

        /** An older version, for the HR head only. */
        private function versionOrFail($id): array
        {
            abort_unless(Common::isFileManagementPrivileged(), 403);
            $version = FileVersion::where('resort_id', $this->resort->resort_id)->findOrFail($id);
            return [$version, ChildFileManagement::where('resort_id', $this->resort->resort_id)->findOrFail($version->file_id)];
        }

        public function OpenFileVersion($id)
        {
            [$version, $file] = $this->versionOrFail($id);
            $bytes = StorageHelper::bytes($version->file_path);
            abort_if($bytes === null, 404, 'This version is no longer available in storage.');
            AuditLogs::create(['resort_id' => $file->resort_id, 'file_id' => $file->id, 'TypeofAction' => 'Download', 'file_path' => $version->file_path]);
            $name = pathinfo($file->File_Name, PATHINFO_FILENAME) . ' (version ' . $version->version_number . ').' . $file->File_Extension;
            return response()->streamDownload(fn () => print($bytes), str_replace(['/', '\\'], '-', $name), ['Content-Type' => 'application/octet-stream']);
        }

        /** Restore: the older content becomes the newest version; nothing in the history is lost. */
        public function RestoreFileVersion($id)
        {
            [$version, $file] = $this->versionOrFail($id);
            if ($deny = $this->policyFolderGuard([$file->Parent_File_ID])) {
                return $deny;
            }
            if (!StorageHelper::exists($version->file_path)) {
                return response()->json(['success' => false, 'message' => 'This version is no longer available in storage.'], 404);
            }
            $this->replaceFileContent($file, [
                'File_Path' => $version->file_path,
                'File_Size' => $version->file_size ?? $file->File_Size,
                'is_secure' => str_ends_with($version->file_path, '.enc') ? 1 : 0,
            ]);
            AuditLogs::create(['resort_id' => $file->resort_id, 'file_id' => $file->id, 'TypeofAction' => 'Restore Version', 'file_path' => $version->file_path]);
            return response()->json(['success' => true, 'message' => 'Version ' . $version->version_number . ' of "' . $file->File_Name . '" is now the current file.']);
        }

        /** WAI M6: under a policy file's name, whether Wisdom AI can use it (HR head only). */
        private function policyBadge($file): string
        {
            if (!Common::isFileManagementPrivileged() || !in_array((int) $file->Parent_File_ID, $this->policyFolderIds ??= array_map('intval', PolicyLibrary::folderIds((int) $file->resort_id)), true)) {
                return '';
            }
            [$class, $text] = match ($file->policy_status) {
                'indexed'  => ['text-success', 'Wisdom AI can answer from this file'],
                'no_text'  => ['text-danger', 'Wisdom AI cannot read this file: it has no text (a scan). Upload a text version.'],
                'not_hr'   => ['text-danger', 'Not used by Wisdom AI: uploaded by someone who is not HR. Upload it again as HR.'],
                'replaced' => ['text-muted', 'Not used by Wisdom AI: a newer file with this name replaced it.'],
                'failed'   => ['text-danger', 'Wisdom AI could not load this file. It tries again every hour.'],
                default    => ['text-muted', 'Waiting for Wisdom AI to read this file'],
            };
            return '<small class="d-block ' . $class . '">' . $text . '</small>';
        }

        private ?array $policyFolderIds = null;
}
