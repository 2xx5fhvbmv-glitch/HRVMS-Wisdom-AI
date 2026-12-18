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

        $name = basename(str_replace("\\", "/", (string) $file->File_Name)) ?: str_replace('.enc', '', basename($file->File_Path));
        return response()->streamDownload(fn () => print($data), $name, ['Content-Type' => 'application/octet-stream']);
    }
}
