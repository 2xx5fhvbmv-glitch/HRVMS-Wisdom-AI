<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Imports\ImportAttandance;
use Maatwebsite\Excel\Facades\Excel;
class ImportAttandanceJob implements ShouldQueue
{

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $file;
    protected $resortId;
    protected $departmentId;
    protected $positionId;

    protected $notifyEmpId;

    public function __construct($file, $resortId, $notifyEmpId = null)
    {
        $this->file = $file;
        $this->resortId = $resortId;
        $this->notifyEmpId = $notifyEmpId; // employees.id of the uploader (QA M5-H6)
    }

    public function handle()
    {
        $import = new ImportAttandance($this->resortId);
        try {
            Excel::import($import, $this->file);
        } catch (\Throwable $e) {
            \Log::error('Attendance import failed: ' . $e->getMessage());
            $this->report('Attendance import failed', 'The attendance file could not be imported: ' . $e->getMessage());
            throw $e;
        }
        // QA M5-H6: the screen only says the file was received — tell the uploader what was saved and skipped.
        $skipped = $import->skipped;
        $this->report('Attendance import finished', $import->saved . ' day(s) imported, ' . count($skipped) . ' skipped.'
            . ($skipped ? ' Skipped: ' . implode('; ', array_slice($skipped, 0, 10)) . (count($skipped) > 10 ? ' … and ' . (count($skipped) - 10) . ' more.' : '.') : ''));
    }

    private function report(string $title, string $message): void
    {
        if (!$this->notifyEmpId) {
            return;
        }
        try {
            \App\Helpers\Common::notifyEmployees($this->resortId, [(int) $this->notifyEmpId], $title, $message, 'Attendance', null, 'attendance-import');
        } catch (\Throwable $e) {
            \Log::warning('Attendance import notification failed: ' . $e->getMessage());
        }
    }
}
