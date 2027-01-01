<?php

namespace App\Console\Commands;

use App\Helpers\StorageHelper;
use App\Models\ApplicantOfferContract;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * File management N6 / TA audit M12, one time: files uploaded before every upload was encrypted. Each file is written
 * again encrypted (read back and compared by putPrivate), every column that holds the old path is repointed, and only
 * then the plain copy is removed. Profile and chat-group pictures stay as they are. Re-runnable: done files end in .enc.
 */
class EncryptOldFiles extends Command
{
    protected $signature = 'files:encrypt-old {--dry-run : Count and list, change nothing}';

    protected $description = 'Encrypt employee documents and applicant files uploaded before encryption was the default';

    /** Columns whose files stay readable (pictures shown on every list). */
    private const PICTURES = ['resort_admins.profile_picture', 'chat_group.profile_picture'];

    /** History of what was where, not a link to the file. */
    private const SKIP_TABLES = ['audit_logs', 'jobs', 'failed_jobs', 'cache', 'sessions', 'child_file_management'];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $refs = $this->references();
        $old = DB::table('child_file_management')->whereNotNull('File_Path')->where('File_Path', '!=', '')
            ->where('File_Path', 'not like', '%.enc')->where(fn ($q) => $q->whereNull('is_secure')->orWhere('is_secure', 0))
            ->pluck('id', 'File_Path')->all();
        foreach (array_keys($refs) as $path) {   // applicant files have no File Management row
            if (str_contains($path, '/public/talent_acquisition/') && !str_contains($path, '/video_')) {
                $old[$path] ??= null;
            }
        }

        $done = $pictures = $missing = $failed = 0;
        foreach ($old as $path => $fileId) {
            $uses = $refs[$path] ?? [];
            if (array_filter($uses, fn ($u) => in_array("{$u[0]}.{$u[1]}", self::PICTURES, true))) {
                $pictures++;
                continue;
            }
            try {
                if (!StorageHelper::exists($path)) {
                    $missing++;
                    $this->warn("missing: {$path}");
                    continue;
                }
                if ($dry) {
                    $done++;
                    $this->line($path);
                    continue;
                }
                $new = str_replace('/public/talent_acquisition/', '/private/talent_acquisition/', $path) . '.enc';
                if (strlen($new) > 191) {
                    throw new \RuntimeException('path too long');
                }
                ApplicantOfferContract::putPrivate($new, (string) StorageHelper::get($path));
                DB::transaction(function () use ($uses, $path, $new, $fileId) {
                    foreach ($uses as [$table, $column, $id]) {
                        $value = (string) DB::table($table)->where('id', $id)->lockForUpdate()->value($column);
                        $value = str_replace([$path, str_replace('/', '\/', $path)], [$new, str_replace('/', '\/', $new)], $value);
                        DB::table($table)->where('id', $id)->update([$column => $value]);
                        // The database is not strict: a value too long for its column is cut without an error.
                        if (DB::table($table)->where('id', $id)->value($column) !== $value) {
                            throw new \RuntimeException("new path does not fit {$table}.{$column} (id {$id})");
                        }
                    }
                    if ($fileId) {
                        DB::table('child_file_management')->where('policy_path', $path)->update(['policy_path' => $new]);   // not a new policy version
                        DB::table('child_file_management')->where('File_Path', $path)->update(['File_Path' => $new, 'is_secure' => 1]);
                    }
                });
                StorageHelper::delete($path);
                $done++;
            } catch (\Throwable $e) {
                $failed++;
                $this->error("failed: {$path}: " . $e->getMessage());
            }
        }
        $this->info(($dry ? 'Would encrypt' : 'Encrypted') . " {$done}, pictures left as they are {$pictures}, missing in storage {$missing}, failed {$failed}.");
        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Every stored use of an uploaded file's path, in any text column (plain or inside JSON): path => [[table, column, id], …]. */
    private function references(): array
    {
        $columns = DB::select("SELECT c.TABLE_NAME t, c.COLUMN_NAME c FROM information_schema.COLUMNS c
            JOIN information_schema.TABLES b ON b.TABLE_SCHEMA = c.TABLE_SCHEMA AND b.TABLE_NAME = c.TABLE_NAME AND b.TABLE_TYPE = 'BASE TABLE'
            JOIN information_schema.COLUMNS i ON i.TABLE_SCHEMA = c.TABLE_SCHEMA AND i.TABLE_NAME = c.TABLE_NAME AND i.COLUMN_NAME = 'id'
            WHERE c.TABLE_SCHEMA = DATABASE() AND c.DATA_TYPE IN ('varchar','text','mediumtext','longtext','json')");
        $refs = [];
        foreach ($columns as $col) {
            if (in_array($col->t, self::SKIP_TABLES, true)) {
                continue;
            }
            foreach (DB::table($col->t)->where($col->c, 'like', '%public%categorized%')->orWhere($col->c, 'like', '%public%talent_acquisition%')->get(['id', $col->c]) as $row) {
                $value = str_replace('\/', '/', (string) $row->{$col->c});
                if (preg_match_all('#[^"\s,\[\]]+/public/(?:categorized|uncategorized|talent_acquisition)/[^"\s,\]]+#', $value, $m)) {
                    foreach (array_unique($m[0]) as $path) {
                        $refs[$path][] = [$col->t, $col->c, $row->id];
                    }
                }
            }
        }
        return $refs;
    }
}
