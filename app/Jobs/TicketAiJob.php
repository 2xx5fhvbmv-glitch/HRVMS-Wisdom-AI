<?php

namespace App\Jobs;

use App\Services\Support\TicketAi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Wave C 2b: ticket triage suggestion or AI handoff summary, off the request. Never closes or reassigns a ticket. */
class TicketAiJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 120;

    public function __construct(public string $kind, public int $id, public string $what)
    {
    }

    public function handle(): void
    {
        if (!in_array($this->kind, ['hr_tickets', 'support'], true)) {
            return;
        }
        if ($this->what === 'triage') {
            TicketAi::triage($this->kind, $this->id);
            return;
        }
        $ticket = DB::table($this->kind)->find($this->id);
        if ($ticket && trim((string) $ticket->ai_transcript) !== '') {
            $summary = TicketAi::handoffSummary((int) $ticket->resort_id, $ticket->ai_transcript);
            DB::table($this->kind)->where('id', $this->id)->update(['ai_handoff_summary' => json_encode($summary)]);
        }
    }
}
