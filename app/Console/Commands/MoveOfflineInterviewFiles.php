<?php

namespace App\Console\Commands;

use App\Models\ApplicantOfferContract;
use App\Models\Resort;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * N18 / U3 backfill (audit run-5): offline-interview wizard documents uploaded before the fix sit on the public disk
 * (storage/app/public, reachable by URL). Copy each into private encrypted storage (same path scheme as
 * OfflineInterviewController::storeUploadedFile), repoint the document row and the interview's offer_letter_path, then
 * remove the public copy. Re-runnable: moved rows end in .enc.
 */
class MoveOfflineInterviewFiles extends Command
{
    protected $signature = 'ta:move-offline-interview-files {--dry-run : List what would move, change nothing}';

    protected $description = 'Move public offline-interview documents into private storage';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $public = Storage::disk('public');
        $moved = $missing = $failed = 0;

        DB::table('offline_interview_documents as d')
            ->join('offline_interviews as oi', 'oi.id', '=', 'd.offline_interview_id')
            ->whereNotNull('d.file_path')->where('d.file_path', '!=', '')->where('d.file_path', 'not like', '%.enc')
            ->orderBy('d.id')->get(['d.id', 'd.file_path', 'd.offline_interview_id', 'oi.resort_id'])   // not each(): moved rows leave the filter, offset paging would skip some
            ->each(function ($row) use ($dry, $public, &$moved, &$missing, &$failed) {
                $old = $row->file_path;
                if (!$public->exists($old)) {
                    $missing++;
                    $this->warn("#{$row->id} missing on public disk: {$old}");
                    return;
                }
                if ($dry) {
                    $moved++;
                    $this->line("#{$row->id} resort {$row->resort_id}: {$old}");
                    return;
                }
                try {
                    $folder = Resort::where('id', $row->resort_id)->value('resort_id') ?: $row->resort_id;
                    $ext = strtolower(pathinfo($old, PATHINFO_EXTENSION)) ?: 'bin';
                    $new = $folder . '/private/talent_acquisition/offline/oi-' . $row->offline_interview_id . '/oi_' . time() . '_' . Str::random(12) . '.' . $ext . '.enc';
                    // putPrivate throws unless the private copy was written and reads back byte-identical (run-5 U5),
                    // so the rows move and the public copy is deleted only after that check.
                    ApplicantOfferContract::putPrivate($new, $public->get($old));
                    DB::transaction(function () use ($row, $old, $new) {
                        DB::table('offline_interview_documents')->where('id', $row->id)->update(['file_path' => $new, 'updated_at' => now()]);
                        DB::table('offline_interviews')->where('id', $row->offline_interview_id)->where('offer_letter_path', $old)
                            ->update(['offer_letter_path' => $new, 'updated_at' => now()]);
                    });
                    $public->delete($old);
                    $moved++;
                    $this->line("#{$row->id} {$old} -> {$new}");
                } catch (\Throwable $e) {
                    $failed++;
                    $this->error("#{$row->id} failed: " . $e->getMessage());
                }
            });

        $this->info(($dry ? 'Would move' : 'Moved') . " {$moved}, missing {$missing}, failed {$failed}.");
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
