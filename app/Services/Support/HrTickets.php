<?php

namespace App\Services\Support;

use App\Helpers\Common;
use App\Models\Employee;
use App\Services\Policy\PolicyResolver;
use Illuminate\Support\Facades\DB;

/**
 * Wave B: employee → HR tickets (web + mobile share this). Due times come from support.hr_response_hours /
 * support.hr_resolve_hours; `hr-tickets:sla` reminds HR once when the first reply is late and tells the HR head once
 * when resolving is late. Statuses: open → answered (HR replied) → resolved; an employee reply re-opens.
 */
class HrTickets
{
    public const CATEGORIES = ['Payroll', 'Leave', 'Documents', 'Accommodation', 'Benefits', 'Other'];

    public static function create(Employee $employee, array $data): int
    {
        $now = now();
        $id = DB::table('hr_tickets')->insertGetId([
            'resort_id' => $employee->resort_id, 'employee_id' => $employee->id, 'category' => $data['category'] ?? null,
            'subject' => $data['subject'], 'description' => $data['description'], 'status' => 'open',
            'response_due_at' => $now->copy()->addHours((float) PolicyResolver::get('support.hr_response_hours', $employee)),
            'resolve_due_at' => $now->copy()->addHours((float) PolicyResolver::get('support.hr_resolve_hours', $employee)),
            'ai_transcript' => !empty($data['ai_transcript']) ? $data['ai_transcript'] : null,   // opt-in only (share_ai_chat)
            'created_at' => $now, 'updated_at' => $now,
        ]);
        self::notify($employee->resort_id, Common::getResortHrEmployeeIds($employee->resort_id), 'New HR ticket', "#{$id}: {$data['subject']}", $id);
        // Wave C 2b: queued triage suggestion (rules first, AI only when no rule decides) + handoff summary of a shared AI chat.
        TicketAi::queueTriage('hr_tickets', $id);
        TicketAi::attachHandoff('hr_tickets', $id);
        return $id;
    }

    /** A message on the ticket. From HR: first response is stamped and the employee told; from the employee: HR told. */
    public static function reply(object $ticket, Employee $author, string $body, bool $byHr): void
    {
        DB::transaction(function () use ($ticket, $author, $body, $byHr) {
            DB::table('hr_ticket_messages')->insert([
                'resort_id' => $ticket->resort_id, 'hr_ticket_id' => $ticket->id, 'employee_id' => $author->id, 'body' => $body,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $update = ['status' => $byHr ? 'answered' : 'open', 'updated_at' => now()];
            if ($byHr) {
                $update['assigned_to'] = $ticket->assigned_to ?: $author->id;
                if (!$ticket->first_response_at) {
                    $update['first_response_at'] = now();
                }
            }
            DB::table('hr_tickets')->where('id', $ticket->id)->update($update);
        });
        $byHr
            ? self::notify($ticket->resort_id, [$ticket->employee_id], 'HR replied to your ticket', "#{$ticket->id}: {$ticket->subject}", $ticket->id)
            : self::notify($ticket->resort_id, $ticket->assigned_to ? [$ticket->assigned_to] : Common::getResortHrEmployeeIds($ticket->resort_id), 'Employee replied on a ticket', "#{$ticket->id}: {$ticket->subject}", $ticket->id);
    }

    public static function resolve(object $ticket, Employee $by): void
    {
        DB::table('hr_tickets')->where('id', $ticket->id)->update([
            'status' => 'resolved', 'resolved_at' => now(), 'first_response_at' => $ticket->first_response_at ?: now(),
            'assigned_to' => $ticket->assigned_to ?: $by->id, 'updated_at' => now(),
        ]);
        if ((int) $ticket->employee_id !== (int) $by->id) {
            self::notify($ticket->resort_id, [$ticket->employee_id], 'Your HR ticket was resolved', "#{$ticket->id}: {$ticket->subject}", $ticket->id);
        }
    }

    /** HR's own choice of category / priority / group (overrides the triage suggestion, which stays for reference). */
    public static function override(object $ticket, array $data): void
    {
        DB::table('hr_tickets')->where('id', $ticket->id)->update(array_intersect_key($data, array_flip(['category', 'priority', 'assignee_group'])) + ['updated_at' => now()]);
    }

    /** Tickets the employee may see: their own, or every ticket of the resort for HR. */
    public static function visibleTo(Employee $employee, bool $isHr)
    {
        return DB::table('hr_tickets')->where('resort_id', $employee->resort_id)
            ->when(!$isHr, fn ($q) => $q->where('employee_id', $employee->id));
    }

    public static function thread(object $ticket): array
    {
        return DB::table('hr_ticket_messages as m')->join('employees as e', 'e.id', '=', 'm.employee_id')
            ->join('resort_admins as a', 'a.id', '=', 'e.Admin_Parent_id')
            ->where('m.resort_id', $ticket->resort_id)->where('m.hr_ticket_id', $ticket->id)->orderBy('m.id')
            ->get(['m.id', 'm.body', 'm.employee_id', 'm.created_at', 'a.first_name', 'a.last_name'])
            ->map(fn ($m) => ['id' => $m->id, 'body' => $m->body, 'by' => trim($m->first_name . ' ' . $m->last_name), 'by_employee_id' => (int) $m->employee_id, 'at' => (string) $m->created_at])
            ->all();
    }

    /** SLA pass: one reminder per late first reply (HR team), one escalation per late resolve (HR head). Returns [reminded, escalated]. */
    public static function runSla(): array
    {
        $reminded = $escalated = 0;
        DB::table('hr_tickets')->whereNull('first_response_at')->whereNull('response_reminded_at')->where('status', 'open')
            ->where('response_due_at', '<=', now())->get()
            ->each(function ($t) use (&$reminded) {
                DB::table('hr_tickets')->where('id', $t->id)->update(['response_reminded_at' => now()]);
                self::notify($t->resort_id, Common::getResortHrEmployeeIds($t->resort_id), 'HR ticket waiting for a reply', "#{$t->id}: {$t->subject} is past its response time.", $t->id);
                $reminded++;
            });
        DB::table('hr_tickets')->whereNull('resolved_at')->whereNull('resolve_escalated_at')->where('status', '!=', 'resolved')
            ->where('resolve_due_at', '<=', now())->get()
            ->each(function ($t) use (&$escalated) {
                DB::table('hr_tickets')->where('id', $t->id)->update(['resolve_escalated_at' => now()]);
                $head = Common::FindResortHR((int) $t->resort_id);
                self::notify($t->resort_id, $head ? [$head->id] : Common::getResortHrEmployeeIds($t->resort_id), 'HR ticket overdue', "#{$t->id}: {$t->subject} is past its resolve time.", $t->id);
                $escalated++;
            });
        return [$reminded, $escalated];
    }

    private static function notify($resortId, array $employeeIds, string $title, string $message, int $ticketId): void
    {
        try {
            Common::notifyEmployees((int) $resortId, $employeeIds, $title, $message, 'Support', $ticketId, 'hr-ticket');
        } catch (\Throwable $e) {
            \Log::warning('HR ticket notification failed: ' . $e->getMessage());
        }
    }
}
