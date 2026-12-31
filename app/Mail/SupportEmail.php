<?php
namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\Support;
use App\Models\Resort;
use App\Models\EmailTemplate;


class SupportEmail extends Mailable
{
    use Queueable, SerializesModels;

    public $ticket;
    public $resort;

    public function __construct(Support $ticket, Resort $resort)
    {
        $this->ticket = $ticket;
        $this->resort = $resort;
    }

    public function build()
    {
        $emailPage = 'emails.commonEmail';

        $support = Support::with(['support_category','createdBy','assignedAdmin'])
                        ->where('id', $this->ticket->id)
                        ->first();

        $employeeName = trim(optional($support->createdBy)->first_name . " " . optional($support->createdBy)->last_name) ?: 'N/A';

        // Fetch Email Template
        $emailTemplate = EmailTemplate::find(config('settings.email_template.support_email'));

        $subjectLine = isset($emailTemplate) && $emailTemplate->subject != '' ? 
                    $emailTemplate->subject : 'New Support Ticket from [Employee Name]-[Resort Name]';

        $defaultBody = "<p>New Support Ticket Raised</p>
                        <p><strong>Ticket:</strong> [Ticket ID]</p>
                        <p><strong>Organization Name:</strong> [Resort Name]</p>
                        <p><strong>Employee Name:</strong> [Employee Name]</p>
                        <p><strong>Subject:</strong> [Subject]</p>
                        <p><strong>Description:</strong> [Description]</p>
                        <p><strong>Status:</strong> [Status]</p>
                        <p>Please log in to the system to review the ticket</p>";

        $data['body'] = isset($emailTemplate) && $emailTemplate->body != '' ? 
                        $emailTemplate->body : $defaultBody;

        // Replace placeholders with actual values
        // H1: values are user text printed into HTML — escape them.
        $placeholders = ["[Resort Name]", "[Employee Name]", "[Subject]", "[Description]", "[Status]", "[Ticket ID]"];
        $values = [e($this->resort->resort_name), e($employeeName), e($this->ticket->subject), nl2br(e($this->ticket->description)), e($this->ticket->status), e($this->ticket->ticketID)];

        $subject = str_replace($placeholders, [$this->resort->resort_name, $employeeName, $this->ticket->subject, '', $this->ticket->status, $this->ticket->ticketID], $subjectLine); // plain text
        $data['mainbody'] = str_replace($placeholders, $values, $data['body']);

        $mail = $this->subject($subject)
                    ->view($emailPage)
                    ->with($data);

        // Attachments are not mailed: ticket files live in the requester's document folder (stored as
        // {Filename, Child_id}), which public_path() could never read; the console opens them from the ticket.

        return $mail;
    }

}
