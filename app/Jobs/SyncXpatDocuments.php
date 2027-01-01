<?php

namespace App\Jobs;

use App\Helpers\StorageHelper;
use App\Http\Controllers\Resorts\Visa\FetchDataAiController;
use App\Models\VisaSyncJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One employee of a bulk Xpat sync (FetchDataAiController::bulkStore). Pulls the two parked PDFs back from storage,
 * runs the same syncFiles() as the single upload, records the result on its visa_sync_jobs row and removes the
 * parked files. Not retried: a second run would create the renewal rows twice.
 */
class SyncXpatDocuments implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 300;

    public function __construct(public int $syncJobId, public string $xpatPath, public string $xpatName, public string $quotaPath, public string $quotaName)
    {
    }

    public function handle(): void
    {
        $job = VisaSyncJob::find($this->syncJobId);
        if (!$job || !VisaSyncJob::where('id', $job->id)->where('status', 'queued')->update(['status' => 'running'])) {
            return; // gone, or already picked up
        }
        $tmp = [];
        try {
            $file = function (string $path, string $name) use (&$tmp) {
                $local = tempnam(sys_get_temp_dir(), 'xpat');
                file_put_contents($local, (string) StorageHelper::get($path));
                $tmp[] = $local;
                return new UploadedFile($local, $name, 'application/pdf', null, true);
            };
            $payload = app(FetchDataAiController::class)->syncFiles((int) $job->resort_id, $file($this->xpatPath, $this->xpatName), $file($this->quotaPath, $this->quotaName));
        } catch (\Throwable $e) {
            \Log::error('bulk xpat sync failed: ' . $e->getMessage(), ['visa_sync_job' => $job->id]);
            $payload = ['success' => false, 'errors' => ['message' => 'Could not sync ' . $this->xpatName . '. Please try it on its own.']];
        } finally {
            array_map('unlink', array_filter($tmp, 'is_file'));
            StorageHelper::delete([$this->xpatPath, $this->quotaPath]);
        }
        $job->update(['status' => !empty($payload['success']) ? 'done' : 'failed', 'result' => $payload + ['file' => $this->xpatName]]);
    }

    /** Worker timeout / crash: end the row so the page stops polling it. */
    public function failed(?\Throwable $e): void
    {
        try {
            StorageHelper::delete([$this->xpatPath, $this->quotaPath]);
        } catch (\Throwable $ignored) {
        }
        VisaSyncJob::where('id', $this->syncJobId)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed',
            'result' => json_encode(['success' => false, 'file' => $this->xpatName, 'errors' => ['message' => 'Could not sync ' . $this->xpatName . '. Please try it on its own.']])]);
    }
}
