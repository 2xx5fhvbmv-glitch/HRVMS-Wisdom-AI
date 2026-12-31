<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Resorts\FileManagment\FileShareController;
use App\Models\AuditLogs;
use App\Models\ChildFileManagement;
use App\Models\Employee;
use App\Models\FilemangementSystem;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Mobile parity for the web "File Management" module (FileManageController).
 * Scoped to the employee's own categorized folder tree (root + one level of
 * subfolders — the same depth the storage-path building in
 * Common::AWSEmployeeFileUpload()/FileManageController::StoreFolderFiles()
 * already assumes) plus anything explicitly shared with them via FileShare.
 * Reads/writes the same filemangement_systems/child_file_management tables
 * the web portal uses, so uploads from either side show up on both.
 */
class FileManagementController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api');
    }

    private function currentEmployee()
    {
        $user = Auth::guard('api')->user();
        if (!$user || !$user->GetEmployee) {
            return null;
        }
        return $user->GetEmployee;
    }

    /**
     * Own root folder — same firstOrCreate the web/other mobile upload
     * flows rely on, so an employee who somehow predates the backfill
     * migration still gets a working folder here.
     */
    private function ownRootFolder($resortId, Employee $emp)
    {
        // Verify-2 L3: the ROOT folder only (UnderON = 0) — never a sub-folder someone named like this Emp_id.
        $folder = FilemangementSystem::firstOrCreate(
            [
                'resort_id'   => $resortId,
                'Folder_Name' => $emp->Emp_id,
                'Folder_Type' => 'categorized',
                'UnderON'     => 0,
            ],
            [
                'Folder_unique_id' => substr(md5(uniqid($emp->Emp_id, true)), 0, 10),
            ]
        );
        if ($folder->wasRecentlyCreated) {
            $mainFolder = $emp->resort->resort_id ?? $resortId;
            StorageHelper::disk()->put($mainFolder . '/public/categorized/' . $folder->Folder_unique_id . '/.gitkeep', '');
        }
        return $folder;
    }

    /** Verify-3 L3: an employee code (incl. soft-deleted, and the next one to be issued) is reserved for that person's root. */
    private function isReservedFolderName($resortId, $name): bool
    {
        $name = trim((string) $name);
        return $name !== '' && (Employee::withTrashed()->where('resort_id', $resortId)->where('Emp_id', $name)->exists()
            || strcasecmp($name, Common::nextEmployeeId($resortId)) === 0);
    }

    private function sharedFolderIds(Employee $emp): array
    {
        return FileShareController::visibleSharedFolderIdsFor($emp);
    }

    /** Same three scopes as visibleSharedFolderIdsFor(), for shareable_type='file'. */
    private function sharedFileIds(Employee $emp): array
    {
        $direct = DB::table('file_shares as fs')
            ->join('file_share_employees as fse', 'fse.share_id', '=', 'fs.id')
            ->where('fs.shareable_type', 'file')
            ->where('fse.employee_id', $emp->id)
            ->pluck('fs.shareable_id')->all();

        $dept = [];
        if ($emp->Dept_id) {
            $dept = DB::table('file_shares as fs')
                ->join('file_share_departments as fsd', 'fsd.share_id', '=', 'fs.id')
                ->where('fs.shareable_type', 'file')
                ->where('fsd.department_id', $emp->Dept_id)
                ->pluck('fs.shareable_id')->all();
        }

        $org = DB::table('file_shares')
            ->where('shareable_type', 'file')
            ->where('share_mode', 'internal')
            ->where('scope_type', 'organization')
            ->where('resort_id', $emp->resort_id)
            ->pluck('shareable_id')->all();

        return array_values(array_unique(array_merge($direct, $dept, $org)));
    }

    /**
     * shareable_id => {name, user_id (resort_admins.id)} of who shared it, from the newest share of that item
     * that actually reaches this employee (direct, their department, or organization-wide) in their resort.
     */
    private function sharers(Employee $emp, string $type, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }
        $rows = DB::table('file_shares as fs')
            ->where('fs.resort_id', $emp->resort_id)
            ->where('fs.shareable_type', $type)
            ->whereIn('fs.shareable_id', $ids)
            ->where(function ($q) use ($emp) {
                $q->whereExists(fn ($s) => $s->from('file_share_employees')->whereColumn('share_id', 'fs.id')->where('employee_id', $emp->id))
                  ->orWhere(fn ($o) => $o->where('fs.share_mode', 'internal')->where('fs.scope_type', 'organization'));
                if ($emp->Dept_id) {
                    $q->orWhereExists(fn ($s) => $s->from('file_share_departments')->whereColumn('share_id', 'fs.id')->where('department_id', $emp->Dept_id));
                }
            })
            ->orderByDesc('fs.id')
            ->get(['fs.shareable_id', 'fs.shared_by'])
            ->unique('shareable_id');

        $admins = \App\Models\ResortAdmin::where('resort_id', $emp->resort_id)
            ->whereIn('id', $rows->pluck('shared_by')->filter()->unique()->all())
            ->get(['id', 'first_name', 'last_name'])->keyBy('id');

        $out = [];
        foreach ($rows as $r) {
            $a = $admins[$r->shared_by] ?? null;
            $out[$r->shareable_id] = $a ? ['name' => trim($a->first_name . ' ' . $a->last_name), 'user_id' => $a->id] : null;
        }
        return $out;
    }

    /** Root itself, a direct subfolder of root, a shared folder, or a subfolder of a shared folder. */
    /**
     * Only checked the folder itself and its immediate parent against
     * sharedFolderIds — so anything more than one level under a shared
     * folder (a shared root that itself has subfolders) 403'd, which is
     * exactly what broke "open a shared folder" navigation once it had
     * any real depth. Walk the full UnderON ancestor chain instead so any
     * depth under either the employee's own root or a shared folder works.
     */
    private function folderAccessible(FilemangementSystem $folder, int $ownRootId, array $sharedFolderIds): bool
    {
        $current = $folder;
        $depth = 0;
        while ($current && $depth < 50) {
            if ($current->is_system_generated) {
                return false; // FM C1 (rule 2): system attachment folders are the HR head's
            }
            if ($current->id === $ownRootId || in_array($current->id, $sharedFolderIds, true)) {
                return true;
            }
            $current = $current->UnderON ? FilemangementSystem::find($current->UnderON) : null;
            $depth++;
        }
        return false;
    }

    /**
     * Write actions (create/upload/rename/delete) are restricted to the employee's own tree — shares here are
     * read-only. FM L5: any depth under the own root (was root + one level), never inside a system folder (C2).
     */
    private function isOwnSubtree(FilemangementSystem $folder, int $ownRootId): bool
    {
        for ($current = $folder, $depth = 0; $current && $depth < 50; $depth++) {
            if ($current->is_system_generated) {
                return false;
            }
            if ((int) $current->id === $ownRootId) {
                return true;
            }
            $current = $current->UnderON
                ? FilemangementSystem::where('resort_id', $folder->resort_id)->where('id', $current->UnderON)->first()
                : null;
        }
        return false;
    }

    /** FM C2 (rule 4): an employee changes only files they uploaded themselves. */
    private function uploadedByMe(ChildFileManagement $file): bool
    {
        return (int) $file->File_Upload_By === (int) Auth::guard('api')->user()->id;
    }

    private function fileMeta(ChildFileManagement $file): array
    {
        return [
            'id'            => $file->id,
            'unique_id'     => $file->unique_id,
            'file_name'     => $file->NewFileName ?: $file->File_Name,
            'file_extension'=> $file->File_Extension,
            'file_size_kb'  => (float) $file->File_Size,
            'uploaded_date' => $file->File_Upload_Date,
            'uploaded_time' => $file->File_Upload_Time,
            'updated_at'    => optional($file->updated_at)->format('d M Y, h:i A'),
        ];
    }

    /**
     * parent_unique_id lets the mobile client implement real "back"
     * navigation instead of assuming a flat, always-own hierarchy — null
     * means this is a top-level entry (own root, or a shared folder whose
     * real parent isn't itself accessible), so "back" should return to
     * My Drive / the Shared with Me list rather than fetch a folder that
     * would 403.
     */
    private function folderMeta(FilemangementSystem $folder, int $ownRootId, array $sharedFolderIds = []): array
    {
        $parentUniqueId = null;
        $parentId = (int) $folder->UnderON;
        if ($parentId) {
            $parent = FilemangementSystem::find($parentId);
            if ($parent && $this->folderAccessible($parent, $ownRootId, $sharedFolderIds)) {
                $parentUniqueId = $parent->Folder_unique_id;
            }
        }

        return [
            'id'               => $folder->id,
            'unique_id'        => $folder->Folder_unique_id,
            'name'             => $folder->Folder_Name,
            'is_own'           => $folder->id === $ownRootId || $parentId === $ownRootId,
            'parent_unique_id' => $parentUniqueId,
        ];
    }

    /** Subfolders directly under this folder + files stored directly in it. Uniform for root and one-level-deep subfolders. */
    private function buildFolderContents(FilemangementSystem $folder, int $ownRootId, array $sharedFolderIds = []): array
    {
        $subfolders = FilemangementSystem::where('resort_id', $folder->resort_id)
            ->where('UnderON', $folder->id)
            ->where('Folder_Type', 'categorized')
            // Module-generated attachment folders (Maintenance Request,
            // Grievance, Request, Housekeeping, etc.) are parented under the
            // employee's own root with the same shape as a real folder —
            // hide them from My Drive, which should only show what the
            // employee actually created or was explicitly shared.
            ->where('is_system_generated', false)
            ->withSum('children as file_count_sum', 'File_Size')
            ->withCount('children as file_count')
            ->orderBy('Folder_Name')
            ->get()
            ->map(function ($f) use ($ownRootId, $sharedFolderIds) {
                $meta = $this->folderMeta($f, $ownRootId, $sharedFolderIds);
                $meta['file_count'] = $f->file_count;
                $meta['total_size_kb'] = (float) ($f->file_count_sum ?? 0);
                return $meta;
            });

        $files = ChildFileManagement::where('resort_id', $folder->resort_id)
            ->where('Parent_File_ID', $folder->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn ($f) => $this->fileMeta($f));

        return [
            'folder'     => $this->folderMeta($folder, $ownRootId, $sharedFolderIds),
            'subfolders' => $subfolders,
            'files'      => $files,
        ];
    }

    /**
     * GET resort/filemanagement/my-folder
     * Employee's own root folder — its subfolders and any files stored directly at the root.
     */
    public function myFolder(Request $request)
    {
        $emp = $this->currentEmployee();
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $resortId = Auth::guard('api')->user()->resort_id;
        $root = $this->ownRootFolder($resortId, $emp);

        return response()->json([
            'success' => true,
            'data'    => $this->buildFolderContents($root, $root->id),
        ], 200);
    }

    /**
     * GET resort/filemanagement/shared-with-me
     * Folders and files explicitly shared with this employee (directly, via department, or organization-wide).
     */
    public function sharedWithMe(Request $request)
    {
        $emp = $this->currentEmployee();
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $resortId = Auth::guard('api')->user()->resort_id;
        $root = $this->ownRootFolder($resortId, $emp);

        $sharedFolderIds = $this->sharedFolderIds($emp);
        $folderSharers = $this->sharers($emp, 'folder', $sharedFolderIds);
        $folders = FilemangementSystem::where('resort_id', $resortId)
            ->whereIn('id', $sharedFolderIds ?: [0])
            ->withCount('children as file_count')
            ->get()
            ->map(function ($f) use ($root, $sharedFolderIds, $folderSharers) {
                $meta = $this->folderMeta($f, $root->id, $sharedFolderIds);
                $meta['is_own'] = false;
                $meta['shared_by'] = $folderSharers[$f->id] ?? null;
                // These are the shared roots themselves — parent_unique_id
                // would point outside what this employee can browse, so
                // force null: "back" from here means the Shared with Me list.
                $meta['parent_unique_id'] = null;
                $meta['file_count'] = $f->file_count;
                return $meta;
            });

        $sharedFileIds = $this->sharedFileIds($emp);
        $fileSharers = $this->sharers($emp, 'file', $sharedFileIds);
        $files = ChildFileManagement::where('resort_id', $resortId)
            ->whereIn('id', $sharedFileIds ?: [0])
            ->orderByDesc('id')
            ->get()
            ->map(fn ($f) => $this->fileMeta($f) + ['shared_by' => $fileSharers[$f->id] ?? null]);

        return response()->json([
            'success' => true,
            'data'    => ['folders' => $folders, 'files' => $files],
        ], 200);
    }

    /**
     * GET resort/filemanagement/folder/{unique_id}
     * Contents of a subfolder — own tree or shared.
     */
    public function folderContents(Request $request, $unique_id)
    {
        $emp = $this->currentEmployee();
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $resortId = Auth::guard('api')->user()->resort_id;
        $root = $this->ownRootFolder($resortId, $emp);

        $folder = FilemangementSystem::where('resort_id', $resortId)
            ->where('Folder_unique_id', $unique_id)
            ->where('Folder_Type', 'categorized')
            ->first();
        if (!$folder) {
            return response()->json(['success' => false, 'message' => 'Folder not found.'], 404);
        }
        $sharedFolderIds = $this->sharedFolderIds($emp);
        if (!$this->folderAccessible($folder, $root->id, $sharedFolderIds)) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this folder.'], 403);
        }
        // A folder reached directly (not one hop from a shared root) is
        // itself the top of what this employee was granted — same reasoning
        // as sharedWithMe() above, so "back" doesn't try to climb into the
        // sharer's wider tree.
        $isDirectlySharedRoot = in_array($folder->id, $sharedFolderIds, true) && (int) $folder->UnderON !== $root->id;

        $data = $this->buildFolderContents($folder, $root->id, $sharedFolderIds);
        if ($isDirectlySharedRoot) {
            $data['folder']['parent_unique_id'] = null;
        }

        return response()->json([
            'success' => true,
            'data'    => $data,
        ], 200);
    }

    /**
     * POST resort/filemanagement/create-folder
     * Creates a subfolder directly under the employee's own root (write actions never touch shared folders).
     */
    public function createFolder(Request $request)
    {
        $emp = $this->currentEmployee();
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'Folder_Name' => 'required|string|max:255',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $resortId = Auth::guard('api')->user()->resort_id;
        $name = $request->Folder_Name;
        // Verify-2 L3: a folder named like an employee code could be mistaken for that employee's personal root.
        if ($this->isReservedFolderName($resortId, $name)) {
            return response()->json(['success' => false, 'message' => 'A folder cannot be named after an employee ID.'], 422);
        }
        $root = $this->ownRootFolder($resortId, $emp);

        $existing = FilemangementSystem::where('resort_id', $resortId)
            ->where('UnderON', $root->id)
            ->where('Folder_Type', 'categorized')
            ->where('Folder_Name', $name)
            ->first();
        if ($existing) {
            return response()->json([
                'success' => true,
                'message' => 'Folder already exists.',
                'data'    => $this->folderMeta($existing, $root->id),
            ], 200);
        }

        $folder = FilemangementSystem::create([
            'resort_id'        => $resortId,
            'Folder_Name'      => $name,
            'Folder_unique_id' => substr(md5(uniqid($name, true)), 0, 10),
            'UnderON'          => $root->id,
            'Folder_Type'      => 'categorized',
        ]);
        $mainFolder = $emp->resort->resort_id ?? $resortId;
        StorageHelper::disk()->put($mainFolder . '/public/categorized/' . $root->Folder_unique_id . '/' . $folder->Folder_unique_id . '/.gitkeep', '');

        return response()->json([
            'success' => true,
            'message' => 'Folder created successfully.',
            'data'    => $this->folderMeta($folder, $root->id),
        ], 200);
    }

    /**
     * POST resort/filemanagement/upload
     * file (required, multipart), folder_unique_id (optional — defaults to own root).
     * Reuses Common::AWSEmployeeFileUpload() so storage path/encryption stays
     * identical to every other mobile upload flow that already writes into
     * this same categorized-folder system (Leave, Clinic, Accommodation, etc).
     */
    public function upload(Request $request)
    {
        $emp = $this->currentEmployee();
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'file' => 'required|file|max:' . Common::UPLOAD_MAX_KB . '|mimes:' . implode(',', Common::UPLOAD_EXTENSIONS),
        ]);
        $validator->after(function ($v) use ($request) { // R11-M2
            if ($request->hasFile('file') && preg_match('/[<>]/', $request->file('file')->getClientOriginalName())) {
                $v->errors()->add('file', 'File names may not contain < or >.');
            }
            if ($request->hasFile('file') && $request->file('file')->getSize() <= 0) { // FM M6 (rule 9): no empty files
                $v->errors()->add('file', 'This file is empty.');
            }
        });
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $resortId = Auth::guard('api')->user()->resort_id;
        $root = $this->ownRootFolder($resortId, $emp);

        $subFolderName = null;
        if ($request->filled('folder_unique_id')) {
            $target = FilemangementSystem::where('resort_id', $resortId)
                ->where('Folder_unique_id', $request->folder_unique_id)
                ->where('Folder_Type', 'categorized')
                ->first();
            if (!$target) {
                return response()->json(['success' => false, 'message' => 'Folder not found.'], 404);
            }
            // Uploads land in the root or a folder directly under it (AWSEmployeeFileUpload finds the sub-folder by name).
            if (!$this->isOwnSubtree($target, $root->id) || ($target->id !== $root->id && (int) $target->UnderON !== $root->id)) {
                return response()->json(['success' => false, 'message' => 'You can only upload to your own folder.'], 403);
            }
            if ($target->id !== $root->id) {
                $subFolderName = $target->Folder_Name;
            }
        }

        $status = Common::AWSEmployeeFileUpload($resortId, $request->file('file'), $emp->Emp_id, $subFolderName, true);
        if (empty($status['status'])) {
            return response()->json(['success' => false, 'message' => 'Upload failed: ' . ($status['msg'] ?? 'Unknown error')], 400);
        }

        $fileRecord = ChildFileManagement::find($status['Chil_file_id']);

        // Notify HR — no code path notified anyone when an employee
        // uploaded a file, from either mobile or web.
        $hrEmployeeIds = array_values(array_diff(Common::getResortHrEmployeeIds($resortId), [$emp->id]));
        if (!empty($hrEmployeeIds)) {
            Common::sendMobileNotification(
                $resortId,
                2,
                null,
                null,
                'File Uploaded',
                ($emp->resortAdmin->full_name ?? $emp->Emp_id) . ' uploaded a file: ' . $request->file('file')->getClientOriginalName(),
                'File Management',
                $hrEmployeeIds,
                $fileRecord->id,
                false,
                'file-management-upload',
            );
        }

        // HR got notified above, but the uploader never got any
        // confirmation their own file actually went through.
        Common::sendMobileNotification(
            $resortId,
            2,
            null,
            null,
            'File Uploaded',
            'Your document has been uploaded successfully.',
            'File Management',
            [$emp->id],
            $fileRecord->id,
            false,
            'file-management-upload',
        );

        return response()->json([
            'success' => true,
            'message' => 'File uploaded successfully.',
            'data'    => $fileRecord ? $this->fileMeta($fileRecord) : null,
        ], 200);
    }

    /**
     * POST resort/filemanagement/rename
     * type: 'file'|'folder', unique_id, new_name. Own tree only; the root folder itself
     * (Folder_Name == Emp_id) can't be renamed — other lookups key off that invariant.
     */
    public function rename(Request $request)
    {
        $emp = $this->currentEmployee();
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'type'      => 'required|in:file,folder',
            'unique_id' => 'required|string',
            'new_name'  => ['required', 'string', 'max:255', 'not_regex:/[<>]/'], // R11-M2
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $resortId = Auth::guard('api')->user()->resort_id;
        $root = $this->ownRootFolder($resortId, $emp);

        if ($request->type === 'folder') {
            $folder = FilemangementSystem::where('resort_id', $resortId)
                ->where('Folder_unique_id', $request->unique_id)
                ->where('Folder_Type', 'categorized')
                ->first();
            if (!$folder) {
                return response()->json(['success' => false, 'message' => 'Folder not found.'], 404);
            }
            if ($folder->id === $root->id) {
                return response()->json(['success' => false, 'message' => 'Your root folder cannot be renamed.'], 403);
            }
            if (!$this->isOwnSubtree($folder, $root->id)) {
                return response()->json(['success' => false, 'message' => 'You can only rename your own folders.'], 403);
            }
            if ($this->isReservedFolderName($resortId, $request->new_name)) { // Verify-3 L3: same rule as createFolder
                return response()->json(['success' => false, 'message' => 'A folder cannot be named after an employee ID.'], 422);
            }
            // FM L5 (rule 11): unique within the parent, like the web.
            if (FilemangementSystem::where('resort_id', $resortId)->where('UnderON', $folder->UnderON)
                    ->where('Folder_Name', $request->new_name)->where('id', '!=', $folder->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'A folder with this name already exists here.'], 422);
            }
            $folder->Folder_Name = $request->new_name;
            $folder->save();
            $this->notifyHrOfRename($resortId, $emp, 'folder', $folder->id, $request->new_name);
            return response()->json(['success' => true, 'message' => 'Folder renamed successfully.'], 200);
        }

        $file = ChildFileManagement::where('resort_id', $resortId)
            ->where('unique_id', $request->unique_id)
            ->first();
        if (!$file) {
            return response()->json(['success' => false, 'message' => 'File not found.'], 404);
        }
        $parent = FilemangementSystem::where('resort_id', $resortId)->find($file->Parent_File_ID);
        if (!$parent || !$this->isOwnSubtree($parent, $root->id) || !$this->uploadedByMe($file)) { // FM C2
            return response()->json(['success' => false, 'message' => 'You can only rename files you uploaded yourself.'], 403);
        }
        $file->File_Name = $request->new_name;
        $file->NewFileName = null; // FM M1: the listing shows NewFileName first
        $file->save();

        AuditLogs::create([
            'resort_id'    => $resortId,
            'file_id'      => $file->id,
            'TypeofAction' => 'Rename',
            'file_path'    => $file->File_Path,
        ]);

        $this->notifyHrOfRename($resortId, $emp, 'file', $file->id, $request->new_name);
        return response()->json(['success' => true, 'message' => 'File renamed successfully.'], 200);
    }

    // Mirrors the HR notice deleteFile() sends; never breaks the rename.
    private function notifyHrOfRename($resortId, $emp, string $kind, $id, string $newName): void
    {
        try {
            $hrEmployeeIds = array_values(array_diff(Common::getResortHrEmployeeIds($resortId), [$emp->id]));
            if (empty($hrEmployeeIds)) return;
            Common::notifyEmployees(
                $resortId,
                $hrEmployeeIds,
                ucfirst($kind) . ' Renamed',
                ($emp->resortAdmin->full_name ?? $emp->Emp_id) . ' renamed a ' . $kind . ' to "' . $newName . '".',
                'File Management',
                $id,
                'file-management-rename'
            );
        } catch (\Throwable $e) {
            \Log::warning('Mobile file rename notification failed: ' . $e->getMessage());
        }
    }

    /**
     * POST resort/filemanagement/delete-file
     * unique_id (file). Own tree only.
     */
    public function deleteFile(Request $request)
    {
        $emp = $this->currentEmployee();
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'unique_id' => 'required|string',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $resortId = Auth::guard('api')->user()->resort_id;
        $root = $this->ownRootFolder($resortId, $emp);

        $file = ChildFileManagement::where('resort_id', $resortId)
            ->where('unique_id', $request->unique_id)
            ->first();
        if (!$file) {
            return response()->json(['success' => false, 'message' => 'File not found.'], 404);
        }
        $parent = FilemangementSystem::where('resort_id', $resortId)->find($file->Parent_File_ID);
        if (!$parent || !$this->isOwnSubtree($parent, $root->id) || !$this->uploadedByMe($file)) { // FM C2
            return response()->json(['success' => false, 'message' => 'You can only delete files you uploaded yourself.'], 403);
        }
        // FM M10: the announcement link would vanish silently (ON DELETE CASCADE).
        if (DB::table('announcement_attachments')->where('child_file_id', $file->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'This file is attached to an announcement and cannot be deleted here.'], 422);
        }

        try {
            if ($file->File_Path && StorageHelper::disk()->exists($file->File_Path)) {
                StorageHelper::disk()->delete($file->File_Path);
            }
            AuditLogs::create([
                'resort_id'    => $resortId,
                'file_id'      => $file->id,
                'TypeofAction' => 'Delete',
                'file_path'    => $file->File_Path,
            ]);

            // Delete on an HR-visible document was silent — upload notifies
            // HR (above, in store()), delete never did.
            $hrEmployeeIds = array_values(array_diff(Common::getResortHrEmployeeIds($resortId), [$emp->id]));
            if (!empty($hrEmployeeIds)) {
                Common::notifyEmployees(
                    $resortId,
                    $hrEmployeeIds,
                    'File Deleted',
                    ($emp->resortAdmin->full_name ?? $emp->Emp_id) . ' deleted a file: ' . $file->File_Name,
                    'File Management',
                    $file->id,
                    'file-management-delete'
                );
            }

            $file->delete();
            return response()->json(['success' => true, 'message' => 'File deleted successfully.'], 200);
        } catch (\Throwable $e) {
            \Log::error('Mobile FileManagement deleteFile failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not delete the file.'], 500);
        }
    }

    /**
     * GET resort/filemanagement/file/{unique_id}/download
     * Own tree, shared folder cascade, or a direct file-level share.
     */
    public function downloadFile(Request $request, $unique_id)
    {
        $emp = $this->currentEmployee();
        if (!$emp) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $resortId = Auth::guard('api')->user()->resort_id;
        $root = $this->ownRootFolder($resortId, $emp);

        $file = ChildFileManagement::where('resort_id', $resortId)
            ->where('unique_id', $unique_id)
            ->first();
        if (!$file) {
            return response()->json(['success' => false, 'message' => 'File not found.'], 404);
        }

        $parent = FilemangementSystem::find($file->Parent_File_ID);
        $accessible = $parent && $this->folderAccessible($parent, $root->id, $this->sharedFolderIds($emp));
        if (!$accessible && !in_array($file->id, $this->sharedFileIds($emp), true)) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this file.'], 403);
        }

        try {
            $result = Common::GetAWSFile($file->id, $resortId);
            if (empty($result['success'])) {
                return response()->json(['success' => false, 'message' => 'This file is no longer available in storage.'], 404);
            }
            return response()->json([
                'success'   => true,
                'url'       => $result['NewURLshow'],
                'mime_type' => $result['mimeType'],
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('Mobile FileManagement downloadFile failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not generate a download link.'], 500);
        }
    }
}
