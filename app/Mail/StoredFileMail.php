<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Queued email (shared emails.commonEmail layout) with one attachment read from the storage disk (StorageHelper's
 * disk) when sent — used for scheduled report distribution and billing invoices. $bodyHtml must already be escaped.
 */
class StoredFileMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public string $subjectLine, public string $bodyHtml, public ?string $path, public ?string $fileName, public ?string $resortName = null)
    {
    }

    public function build()
    {
        $mail = $this->subject($this->subjectLine)->view('emails.commonEmail')
            ->with(['mainbody' => $this->bodyHtml, 'resortName' => $this->resortName]);
        if ($this->path) {
            $mail->attachFromStorageDisk((string) config('settings.storage_driver'), $this->path, $this->fileName);
        }
        return $mail;
    }
}
