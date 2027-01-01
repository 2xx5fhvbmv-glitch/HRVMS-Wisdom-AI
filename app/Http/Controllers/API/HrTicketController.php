<?php

namespace App\Http\Controllers\API;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Services\Support\HrTickets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Wave B: HR tickets for the mobile app (same rules as the web: own tickets, HR sees all). */
class HrTicketController extends Controller
{
    public function index(Request $request)
    {
        $employee = $this->employee();
        $tickets = HrTickets::visibleTo($employee, Common::isHR($employee))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderByDesc('id')->limit(200)->get();
        return response()->json(['success' => true, 'data' => $tickets]);
    }

    public function store(Request $request)
    {
        $v = Validator::make($request->all(), [
            'category' => ['nullable', Rule::in(HrTickets::CATEGORIES)],
            'subject' => 'required|string|max:255', 'description' => 'required|string|max:5000',
        ]);
        if ($v->fails()) {
            return response()->json(['success' => false, 'errors' => $v->errors()], 422);
        }
        $id = HrTickets::create($this->employee(), $v->validated());
        return response()->json(['success' => true, 'data' => ['id' => $id]], 201);
    }

    public function show($id)
    {
        $employee = $this->employee();
        $ticket = HrTickets::visibleTo($employee, Common::isHR($employee))->where('id', (int) $id)->first();
        if (!$ticket) {
            return response()->json(['success' => false, 'message' => 'Ticket not found.'], 404);
        }
        return response()->json(['success' => true, 'data' => ['ticket' => $ticket, 'messages' => HrTickets::thread($ticket)]]);
    }

    public function reply(Request $request, $id)
    {
        $v = Validator::make($request->all(), ['body' => 'required|string|max:5000']);
        if ($v->fails()) {
            return response()->json(['success' => false, 'errors' => $v->errors()], 422);
        }
        $employee = $this->employee();
        $isHr = Common::isHR($employee);
        $ticket = HrTickets::visibleTo($employee, $isHr)->where('id', (int) $id)->first();
        if (!$ticket) {
            return response()->json(['success' => false, 'message' => 'Ticket not found.'], 404);
        }
        HrTickets::reply($ticket, $employee, $request->input('body'), $isHr && (int) $ticket->employee_id !== (int) $employee->id);
        return response()->json(['success' => true, 'message' => 'Reply sent.']);
    }

    public function resolve($id)
    {
        $employee = $this->employee();
        $ticket = HrTickets::visibleTo($employee, Common::isHR($employee))->where('id', (int) $id)->where('status', '!=', 'resolved')->first();
        if (!$ticket) {
            return response()->json(['success' => false, 'message' => 'Ticket not found.'], 404);
        }
        HrTickets::resolve($ticket, $employee);
        return response()->json(['success' => true, 'message' => 'Ticket resolved.']);
    }

    private function employee()
    {
        $employee = Auth::guard('api')->user()->GetEmployee ?? null;
        abort_unless($employee, 403, 'Only employees can use HR tickets.');
        return $employee;
    }
}
