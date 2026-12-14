<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Helpers\StorageHelper;
use Carbon\Carbon;

/**
 * FM-01 — FileManageController's "view" and "share link" actions decrypt an
 * employee's document (passports, contracts, medical certs, ...) to a
 * plaintext copy under temp/decrypted_* or temp/share_* so a signed URL can
 * be handed back, but nothing ever deleted those copies: every open/share
 * left another decrypted personal document sitting in storage permanently.
 * Sweeps anything older than an hour — the signed URLs themselves expire at
 * 30 minutes, so nothing legitimate still needs the file by then.
 */
class CleanupOldFileManagementTempFiles extends Command
{
    protected $signature = 'filemanagement:cleanup-temp-files';

    protected $description = 'Delete transient temp/ copies older than 1 hour (applicant draft videos: 1 day).';

    public function handle()
    {
        $cutoff = Carbon::now()->subHour();
        $deleted = 0;

        // R11-D5: everything under temp/ is a transient copy, whatever its name (decrypted_*, share_*, older
        // sig_view_* copies...). Applicant draft videos (temp/applicant-drafts/) live for a day so a half-filled
        // public application form can still be finished.
        $draftCutoff = Carbon::now()->subDay();
        foreach (StorageHelper::allFiles('temp') as $path) {
            $limit = str_starts_with($path, 'temp/applicant-drafts/') ? $draftCutoff : $cutoff;
            $modified = StorageHelper::disk()->lastModified($path);
            if ($modified !== false && Carbon::createFromTimestamp($modified)->lt($limit)) {
                StorageHelper::delete($path);
                $deleted++;
            }
        }

        $this->info("Deleted {$deleted} temp file(s).");
    }
}
