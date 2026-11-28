<?php

namespace App\Console\Commands;

use App\Models\TaDocumentTemplate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Backfill: TA offer/contract templates uploaded before the fix sit on the public disk
 * (storage/app/public/ta_templates, reachable by URL). Copy each into private encrypted
 * storage, repoint file_path, then remove the public copy. Re-runnable: moved rows end in .enc.
 */
class MoveTaTemplateFiles extends Command
{
    protected $signature = 'ta:move-templates {--dry-run : List what would move, change nothing}';

    protected $description = 'Move public TA document template files into private storage';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $public = Storage::disk('public');
        $moved = $missing = $failed = 0;

        TaDocumentTemplate::whereNotNull('file_path')->where('file_path', '!=', '')->where('file_path', 'not like', '%.enc')
            ->orderBy('id')->get()->each(   // get(): moved rows leave the filter, chunked paging would skip some
                function (TaDocumentTemplate $row) use ($dry, $public, &$moved, &$missing, &$failed) {
                $old = $row->file_path;
                if (!$public->exists($old)) {
                    $missing++;
                    $this->warn("#{$row->id} missing on public disk: {$old}");
                    return;
                }
                if ($dry) {
                    $moved++;
                    $this->line("#{$row->id} resort {$row->resort_id} {$row->type}: {$old}");
                    return;
                }
                // storeFile throws unless the private copy was written and reads back byte-identical (run-5 U5),
                // so file_path moves and the public copy is deleted only after that check.
                try {
                    $new = TaDocumentTemplate::storeFile((int) $row->resort_id, $row->type, $public->get($old));
                    $row->file_path = $new;
                    $row->save();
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
