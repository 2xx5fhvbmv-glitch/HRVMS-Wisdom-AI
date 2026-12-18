<?php

namespace App\Http\Controllers\Resorts\Support;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Services\Support\HrTickets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Wave B: HR tickets on the web portal — employees see and raise their own, HR sees, answers and resolves all. */
class HrTicketController extends Controller
{
    public function index(Request $request)
    {
        $employee = $this->employee();
        $isHr = Common::isHR();
        $tickets = HrTickets::visibleTo($employee, $isHr)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderByRaw("status = 'resolved'")->orderBy('resolve_due_at')->limit(200)->get();
        $current = $request->filled('ticket') ? HrTickets::visibleTo($employee, $isHr)->where('id', (int) $request->query('ticket'))->first() : null;
        $thread = $current ? HrTickets::thread($current) : [];
        $page_title = 'HR Tickets';
        $categories = HrTickets::CATEGORIES;
        return view('resorts.support.hr_tickets', compact('tickets', 'current', 'thread', 'isHr', 'page_title', 'categories'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'category' => ['nullable', Rule::in(HrTickets::CATEGORIES)],
            'subject' => 'required|string|max:255', 'description' => 'required|string|max:5000',
        ]);
        $employee = $this->employee();
        if ($request->boolean('share_ai_chat')) {   // opt-in: attach this session's Wisdom chat (+ handoff summary)
            $data['ai_transcript'] = \App\Services\Support\TicketAi::wisdomTranscript($employee, (string) \Illuminate\Support\Facades\DB::table('resorts')->where('id', $employee->resort_id)->value('resort_name'));
        }
        $id = HrTickets::create($employee, $data);
        return redirect()->route('resort.hr_tickets.index', ['ticket' => $id])->with('success', 'Ticket sent to HR.');
    }

    public function reply(Request $request, $id)
    {
        $data = $request->validate(['body' => 'required|string|max:5000']);
        $employee = $this->employee();
        $isHr = Common::isHR();
        $ticket = HrTickets::visibleTo($employee, $isHr)->where('id', (int) $id)->first();
        abort_unless($ticket, 404);
        HrTickets::reply($ticket, $employee, $data['body'], $isHr && (int) $ticket->employee_id !== (int) $employee->id);
        return redirect()->route('resort.hr_tickets.index', ['ticket' => $ticket->id]);
    }

    public function resolve($id)
    {
        $employee = $this->employee();
        $isHr = Common::isHR();
        $ticket = HrTickets::visibleTo($employee, $isHr)->where('id', (int) $id)->where('status', '!=', 'resolved')->first();
        abort_unless($ticket, 404);
        HrTickets::resolve($ticket, $employee);
        return redirect()->route('resort.hr_tickets.index', ['ticket' => $ticket->id])->with('success', 'Ticket resolved.');
    }

    /** HR overrides the triage suggestion: category, priority, group. Never closes the ticket. */
    public function triage(Request $request, $id)
    {
        abort_unless(Common::isHR(), 403);
        $data = $request->validate([
            'category' => ['nullable', Rule::in(HrTickets::CATEGORIES)],
            'priority' => ['required', Rule::in(\App\Services\Support\TicketAi::PRIORITIES)],
            'assignee_group' => ['nullable', Rule::in(\App\Services\Support\TicketAi::GROUPS['hr_tickets'])],
        ]);
        $ticket = HrTickets::visibleTo($this->employee(), true)->where('id', (int) $id)->first();
        abort_unless($ticket, 404);
        HrTickets::override($ticket, $data);
        return redirect()->route('resort.hr_tickets.index', ['ticket' => $ticket->id])->with('success', 'Ticket updated.');
    }

    private function employee()
    {
        $employee = Auth::guard('resort-admin')->user()->GetEmployee;
        abort_unless($employee, 403, 'Only employees can use HR tickets.');
        return $employee;
    }
}
