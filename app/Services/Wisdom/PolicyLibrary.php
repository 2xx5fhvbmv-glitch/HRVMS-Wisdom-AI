<?php

namespace App\Services\Wisdom;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Jobs\SyncCompanyPolicies;
use App\Models\ChildFileManagement;
use App\Models\FilemangementSystem;
use App\Models\ResortAdmin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Company policy documents for Wisdom AI. HR uploads them into a "Company Policies" folder in File Management;
 * the AI service (HRVMS-Wisdom-AI-Code, /policies) indexes each resort's files separately and searches them
 * together with the shared employment-law library. This class keeps that index in line with the folder and
 * runs the searches.
 */
class PolicyLibrary
{
    /** Folder names HR may give the policy folder (compared trimmed and lower-cased). */
    const FOLDER_NAMES = ['company policies', 'company policy', 'policies'];

    /**
     * The resort's policy folder(s) and their direct sub-folders. A policy folder is a top-level folder (HR may
     * create it as categorized or uncategorized) with one of the names above; top-level only, so an employee's
     * own sub-folder that happens to be called "Policies" is never read.
     */
    public static function folderIds(int $resortId): array
    {
        $roots = self::rootFolders()->where('resort_id', $resortId)->pluck('id')->all();
        if (!$roots) {
            return [];
        }
        return array_merge($roots, DB::table('filemangement_systems')->where('resort_id', $resortId)->whereIn('UnderON', $roots)->pluck('id')->all());
    }

    /** Top-level folders named like a policy folder, across resorts. */
    public static function rootFolders()
    {
        return DB::table('filemangement_systems')->where('UnderON', 0)->whereIn(DB::raw('LOWER(TRIM(Folder_Name))'), self::FOLDER_NAMES);
    }

    /** Called on every file create / move / delete: re-sync that resort when a policy folder is involved. */
    public static function fileChanged(ChildFileManagement $file): void
    {
        try {
            $folders = array_filter([(int) $file->Parent_File_ID, (int) $file->getOriginal('Parent_File_ID')]);
            if (array_intersect($folders, self::folderIds((int) $file->resort_id))) {
                SyncCompanyPolicies::dispatch((int) $file->resort_id)->afterCommit();
            }
        } catch (\Throwable $e) {
            // An upload or delete must never fail because of the assistant's index; the hourly sync catches up.
            Log::warning('Company policy sync not queued: ' . $e->getMessage());
        }
    }

    /**
     * Called on folder rename / move / delete: a folder renamed to or from a policy name, or moved into or out of a
     * policy folder, changes what is indexed (W2-7). RenameFile writes `Folder_name`, other paths `Folder_Name`.
     */
    public static function folderChanged(FilemangementSystem $folder): void
    {
        try {
            $names = [];
            foreach (['Folder_Name', 'Folder_name'] as $k) {
                $names[] = $folder->getOriginal($k);
                $names[] = $folder->getAttributes()[$k] ?? null;
            }
            $names = array_map(fn ($n) => strtolower(trim((string) $n)), $names);
            $parents = array_filter([(int) $folder->UnderON, (int) $folder->getOriginal('UnderON')]);
            if (array_intersect($names, self::FOLDER_NAMES) || array_intersect($parents, self::folderIds((int) $folder->resort_id))) {
                SyncCompanyPolicies::dispatch((int) $folder->resort_id)->afterCommit();
            }
        } catch (\Throwable $e) {
            Log::warning('Company policy sync not queued: ' . $e->getMessage());
        }
    }

    /**
     * W2-5: only files uploaded by the group File Management treats as privileged (HR, master admin) are policies.
     * File_Upload_By is a resort_admins id (web and mobile guards both use resort_admins).
     */
    private static function hrUploaderIds(array $adminIds): array
    {
        return ResortAdmin::whereIn('id', array_filter(array_unique($adminIds)) ?: [0])->with('GetEmployee')->get()
            ->filter(fn ($a) => ($a->type ?? null) === 'super' || ($a->is_master_admin ?? 0)
                || ($a->GetEmployee && Common::isFileManagementPrivileged($a->GetEmployee)))
            ->pluck('id')->all();
    }

    /** Bring the AI index in line with the folder: index files it doesn't have, drop files that are gone. */
    public static function sync(int $resortId): array
    {
        // Verify-3 L14: a resort with no policy folder whose index was already found empty needs no call to the AI
        // service (the hourly run covers every resort with File Management folders). The flag is dropped as soon as
        // a policy folder exists, so a new folder is indexed on the next run.
        $folderIds = self::folderIds($resortId);
        $noneKey = "wisdom:policies:none:{$resortId}";
        if (!$folderIds && \Illuminate\Support\Facades\Cache::get($noneKey)) {
            return ['indexed' => 0, 'removed' => 0, 'failed' => [], 'skipped' => true];
        }
        if ($folderIds) {
            \Illuminate\Support\Facades\Cache::forget($noneKey);
        }
        $files = ChildFileManagement::where('resort_id', $resortId)->whereIn('Parent_File_ID', $folderIds ?: [0])
            ->orderByDesc('id')->get(['id', 'Parent_File_ID', 'File_Name', 'File_Path', 'File_Upload_By', 'policy_status', 'policy_path']);
        // HR uploads only (a same-named upload by anyone else neither becomes a policy nor hides HR's). A re-upload
        // with the same name keeps the old row as a version; the newest HR-uploaded one is the policy.
        $hr = array_flip(self::hrUploaderIds($files->pluck('File_Upload_By')->all()));
        $all = $files;
        $files = $files->filter(fn ($f) => isset($hr[$f->File_Upload_By]))
            ->unique(fn ($f) => $f->Parent_File_ID . '|' . mb_strtolower(trim($f->File_Name)));
        // M6: what happened to each file, shown to HR under its name in File Management (no events, no "modified" date).
        $mark = fn ($f, string $status, ?string $path = null) => DB::table('child_file_management')->where('id', $f->id)
            ->update(['policy_status' => $status] + ($path !== null ? ['policy_path' => $path] : []));
        foreach ($all->whereNotIn('id', $files->pluck('id')) as $f) {
            $mark($f, isset($hr[$f->File_Upload_By]) ? 'replaced' : 'not_hr');
        }
        $indexed = collect(self::http()->get("/policies/{$resortId}")->throw()->json('documents') ?? [])->keyBy('file_id');

        $result = ['indexed' => 0, 'removed' => 0, 'failed' => []];
        foreach ($files as $f) {
            if ($indexed->has($f->id) && ($f->policy_path ?? $f->File_Path) === $f->File_Path) {
                if ($f->policy_path === null || !in_array($f->policy_status, ['indexed', 'no_text'], true)) {
                    $mark($f, 'indexed', $f->File_Path);
                }
                continue;
            }
            try {
                if ($indexed->has($f->id)) {   // a new version of the same file: its old text goes first
                    self::http()->delete("/policies/{$resortId}/{$f->id}")->throw();
                }
                $bytes = (string) StorageHelper::disk()->get($f->File_Path);
                if ($bytes === '') {
                    throw new \RuntimeException('the stored file is missing or empty — re-upload it');
                }
                // Same rule as File Management's viewer: the AES pipeline names its files *.enc (is_secure isn't reliable).
                if (str_ends_with($f->File_Path, '.enc')) {
                    $bytes = Common::decryptFileBytes($bytes);
                }
                // Already-indexed files are skipped above (by file id), so each policy file is embedded once.
                $started = microtime(true);
                $ok = false;
                try {
                    $chunks = self::http()->attach('file', $bytes, $f->File_Name)
                        ->post('/policies/index', ['resort_id' => $resortId, 'file_id' => $f->id, 'file_name' => $f->File_Name])
                        ->throw()->json('chunks');
                    $ok = true;
                } finally {
                    Common::recordAiServiceUsage($resortId, 'policies_index', $started, $ok);
                }
                $result['indexed']++;
                $mark($f, $chunks ? 'indexed' : 'no_text', $f->File_Path);
                if (!$chunks) {
                    $result['failed'][] = "{$f->File_Name}: no readable text (a scanned PDF needs a text version)";
                }
            } catch (\Throwable $e) {
                $mark($f, 'failed');
                $result['failed'][] = "{$f->File_Name}: " . $e->getMessage();
                Log::warning("Company policy not indexed (resort {$resortId}, file {$f->id}): " . $e->getMessage());
            }
        }
        $withdrawn = [];
        foreach ($indexed->keys()->diff($files->pluck('id')) as $fileId) {
            self::http()->delete("/policies/{$resortId}/{$fileId}")->throw();
            $result['removed']++;
            $f = $all->firstWhere('id', $fileId);
            $withdrawn[] = ($f->File_Name ?? $indexed[$fileId]['file_name'] ?? "file {$fileId}") . ' ('
                . (!$f ? 'no longer in the policy folder' : (isset($hr[$f->File_Upload_By]) ? 'replaced by a newer upload' : 'uploaded by someone who is no longer HR — re-upload it as HR')) . ')';
        }
        if ($withdrawn) { // W2-5: tell HR which policies left the AI index and why
            Log::info("Company policies withdrawn from Wisdom AI (resort {$resortId}): " . implode('; ', $withdrawn));
        }
        if (!$folderIds) { // no folder and everything withdrawn: nothing left to check until a policy folder appears
            \Illuminate\Support\Facades\Cache::forever($noneKey, true);
        }
        return $result;
    }

    /** Passages from the resort's own policies and from the employment-law library, with document and page. */
    public static function search(int $resortId, string $question, int $k = 4): array
    {
        $started = microtime(true);
        $ok = false;
        try {
            $result = self::http()->timeout(30)->post('/policies/search', ['resort_id' => $resortId, 'query' => $question, 'k' => $k])->throw()->json();
            $ok = true;
            return $result;
        } finally {
            Common::recordAiServiceUsage($resortId, 'policies_search', $started, $ok);
        }
    }

    private static function http()
    {
        return Http::baseUrl(rtrim((string) config('services.ai_service.url'), '/'))
            ->withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
            ->timeout(180);
    }
}
