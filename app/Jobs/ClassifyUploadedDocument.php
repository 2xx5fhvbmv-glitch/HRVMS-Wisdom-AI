<?php

namespace App\Jobs;

use App\Services\Ai\DocumentSorter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Wave C: classify one parked bulk-upload file (DocumentSorter::classify) and store the suggestion for its token. */
class ClassifyUploadedDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 120;

    public function __construct(public int $resortId, public string $token, public string $path, public string $fileName)
    {
    }

    public function handle(): void
    {
        try {
            $state = DocumentSorter::classify($this->resortId, $this->path, $this->fileName);
        } catch (\Throwable $e) {
            \Log::warning('document sort classify failed: ' . $e->getMessage());
            $state = ['status' => 'done', 'file' => $this->fileName, 'path' => $this->path, 'doc_type' => 'other',
                'doc_label' => DocumentSorter::TYPES['other'], 'source' => 'none', 'person_name' => null, 'employees' => []];
        }
        DocumentSorter::put($this->resortId, $this->token, $state);
    }
}
