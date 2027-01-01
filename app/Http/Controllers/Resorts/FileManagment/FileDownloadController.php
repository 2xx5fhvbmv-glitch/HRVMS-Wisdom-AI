<?php

namespace App\Http\Controllers\Resorts\FileManagment;

use App\Http\Controllers\Controller;
use App\Models\ChildFileManagement;
use App\Services\Files\FileAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Wave B: File Management downloads served by the server (never a raw bucket link): access checked by FileAccess,
 * the file read through StorageHelper (decrypted when stored as .enc) and every download logged in file_download_logs.
 */
class FileDownloadController extends Controller
{
    public function download(Request $request, string $uniqueId)
    {
        $admin = Auth::guard('resort-admin')->user();
        $file = ChildFileManagement::where('resort_id', $admin->resort_id)->where('unique_id', $uniqueId)->first();
        if (!$file) {
            abort(404, 'File not found.');
        }
        if (!FileAccess::canAccessFile($admin, $file)) {
            abort(403, 'You do not have permission to download this file.');
        }
        $data = FileAccess::read($file);
        if ($data === null) {
            abort(404, 'This file is no longer available or cannot be opened.');
        }

        DB::table('file_download_logs')->insert([
            'resort_id' => $file->resort_id, 'file_id' => $file->id, 'downloaded_by' => $admin->id,
            'ip' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 255), 'created_at' => now(),
        ]);
        // FM H2 (rule 6): the audit page's Download row is written here, after the access check — no longer by a
        // separate endpoint the page script posted to (that one trusted any id and let anyone forge a row).
        \App\Models\AuditLogs::create([
            'resort_id' => $file->resort_id, 'file_id' => $file->id, 'TypeofAction' => 'Download', 'file_path' => $file->File_Path,
        ]);

        $name = basename(str_replace("\\", "/", (string) $file->File_Name)) ?: str_replace('.enc', '', basename($file->File_Path));
        return response()->streamDownload(fn () => print($data), $name, ['Content-Type' => 'application/octet-stream']);
    }

    /** An encrypted photo for a portal list; the link is built by Common::GetApplicantAWSFile and lasts 30 minutes. */
    public function photo(Request $request)
    {
        try {
            [$path, $until] = json_decode(\Illuminate\Support\Facades\Crypt::decryptString((string) $request->query('t')), true);
        } catch (\Throwable $e) {
            abort(404);
        }
        $folder = Auth::guard('resort-admin')->user()->resort->resort_id ?? null;
        abort_unless($folder && str_starts_with($path, $folder . '/') && $until >= now()->timestamp, 404);
        $bytes = \App\Helpers\StorageHelper::bytes($path);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => \App\Helpers\Common::mimeForPath($path),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=1200',
        ]);
    }
}
