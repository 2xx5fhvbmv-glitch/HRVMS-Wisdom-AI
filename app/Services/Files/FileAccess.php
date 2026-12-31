<?php

namespace App\Services\Files;

use App\Helpers\Common;
use App\Models\ChildFileManagement;
use App\Models\FilemangementSystem;
use Illuminate\Support\Facades\DB;

/**
 * Who may open / download a File Management file. In order:
 *  1. Common::FilePermissions (HR privilege, department+position grants on the file) — today's rule;
 *  2. a share of the file itself to the person (file_shares: employees, departments, whole organisation);
 *  3. inheritance: a share of ANY folder above the file, the person's own categorized employee folder, or a folder
 *     they created themselves (owner; system attachment folders and employee roots have no owner).
 */
class FileAccess
{
    private static ?bool $hasExpiry = null;

    public static function canAccessFile($admin, ChildFileManagement $file): bool
    {
        if (!$admin || (int) $file->resort_id !== (int) $admin->resort_id) {
            return false;
        }
        $folderType = FilemangementSystem::where('resort_id', $file->resort_id)->whereKey($file->Parent_File_ID)->value('Folder_Type');
        $check = Common::FilePermissions($file->unique_id, $admin, $folderType ?? 'categorized');
        if (is_array($check) && ($check['type'] ?? null) === true) {
            return true;
        }
        return self::sharedOrOwned($admin, $file);
    }

    /** The File Management "sees everything" group: master admin, or the HR department's HOD/EXCOM (Common rule). */
    public static function isPrivileged($admin): bool
    {
        if (!$admin) {
            return false;
        }
        if (($admin->type ?? null) === 'super' || ($admin->is_master_admin ?? 0)) {
            return true;
        }
        $employee = $admin->GetEmployee ?? null;
        return $employee !== null && Common::isFileManagementPrivileged($employee);
    }

    /** Rules 2 and 3 only (the share / owner / inheritance part). */
    public static function sharedOrOwned($admin, ChildFileManagement $file): bool
    {
        $employee = $admin->GetEmployee ?? null;
        if ($employee && self::sharedWith($employee, 'file', [$file->id])) {
            return true;
        }
        $chain = self::folderChain((int) $file->resort_id, (int) $file->Parent_File_ID);
        foreach ($chain as $folder) {
            if (!$folder->is_system_generated && (int) $folder->UnderON !== 0 && $folder->created_by && (int) $folder->created_by === (int) $admin->id) {
                return true;
            }
        }
        $root = end($chain);
        if ($employee && $root && $root->Folder_Type === 'categorized' && (string) $root->Folder_Name === (string) $employee->Emp_id) {
            return true;
        }
        // FM C1 (rule 2): a share of a folder above a system folder (grievance, incident, chat...) does not reach into it.
        if (collect($chain)->contains(fn ($f) => $f->is_system_generated)) {
            return false;
        }
        return $employee && $chain && self::sharedWith($employee, 'folder', array_map(fn ($f) => $f->id, $chain));
    }

    /** The file's bytes through StorageHelper, decrypted when stored as .enc; null when missing or unreadable. */
    public static function read(ChildFileManagement $file): ?string
    {
        if (!\App\Helpers\StorageHelper::exists($file->File_Path)) {
            return null;
        }
        $data = (string) \App\Helpers\StorageHelper::get($file->File_Path);
        if (substr($file->File_Path, -4) === '.enc') {
            $data = strlen($data) > 16
                ? openssl_decrypt(substr($data, 16), 'aes-256-cbc', Common::fileEncryptionKey(), OPENSSL_RAW_DATA, substr($data, 0, 16))
                : false;
        }
        return $data === false ? null : $data;
    }

    /** The folder and every folder above it, nearest first (stops at the root or on a loop). */
    public static function folderChain(int $resortId, int $folderId): array
    {
        $chain = [];
        $seen = [];
        while ($folderId && !isset($seen[$folderId]) && count($chain) < 20) {
            $seen[$folderId] = true;
            $folder = DB::table('filemangement_systems')->where('resort_id', $resortId)->where('id', $folderId)
                ->first(['id', 'UnderON', 'Folder_Name', 'Folder_Type', 'created_by', 'is_system_generated']);
            if (!$folder) {
                break;
            }
            $chain[] = $folder;
            $folderId = (int) $folder->UnderON;
        }
        return $chain;
    }

    private static function sharedWith($employee, string $type, array $ids): bool
    {
        return DB::table('file_shares as fs')
            ->where('fs.shareable_type', $type)->whereIn('fs.shareable_id', $ids)->where('fs.share_mode', 'internal')
            // An expired share grants nothing.
            ->when(self::$hasExpiry ??= \Illuminate\Support\Facades\Schema::hasColumn('file_shares', 'expires_at'),
                fn ($q) => $q->where(fn ($e) => $e->whereNull('fs.expires_at')->orWhere('fs.expires_at', '>', now())))
            ->where(function ($q) use ($employee) {
                $q->where(fn ($o) => $o->where('fs.scope_type', 'organization')->where('fs.resort_id', $employee->resort_id))
                  ->orWhereExists(fn ($e) => $e->from('file_share_employees as fse')->whereColumn('fse.share_id', 'fs.id')->where('fse.employee_id', $employee->id))
                  ->orWhereExists(fn ($d) => $d->from('file_share_departments as fsd')->whereColumn('fsd.share_id', 'fs.id')->where('fsd.department_id', (int) $employee->Dept_id));
            })
            ->exists();
    }
}
