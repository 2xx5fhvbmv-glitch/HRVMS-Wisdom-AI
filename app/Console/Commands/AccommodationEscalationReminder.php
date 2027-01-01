<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\MaintanaceRequest;
use App\Models\EscalationDay;
use App\Models\AvailableAccommodationModel;
use App\Models\Employee;
use App\Services\Policy\PolicyResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Helpers\Common;
use Carbon\Carbon;

class AccommodationEscalationReminder extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'accommodation:escalation-reminder';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Daily accommodation alerts: maintenance past its priority SLA, room/building occupancy level, inventory low stock and inspection due, beds short for planned arrivals.';

    public function handle()
    {
        $this->notifyOverdueMaintenance();
        $this->autoCloseUnconfirmedRepairs();
        $this->notifyCriticalOccupancy();
        $this->checkInventory();
        $this->checkBedBuffer();
    }

    /**
     * Tiered SLA: a request open longer than its priority's hours (policy accommodation.maintenance_sla_hours_high /
     * _medium / _low) is escalated to the assignee, the assignee's department HOD/EXCOM, the Engineering head and HR,
     * again every period while it stays open (rule 9 / M7), and to the GM too once it is two periods late. A resort's own
     * Escalation Day row (Accommodation › Configuration), when set, caps every tier. Only approved, live work is
     * reminded (Open / Assigned / In-Progress): not pending, held, done, rejected or closed requests.
     */
    private function notifyOverdueMaintenance()
    {
        $escalationDays = [];

        MaintanaceRequest::whereIn('Status', ['Open', 'Assigned', 'In-Progress'])
            ->chunkById(100, function ($requests) use (&$escalationDays) {
                foreach ($requests as $request) {
                    $resortId = (int) $request->resort_id;
                    $escalationDays[$resortId] ??= (int) EscalationDay::where('resort_id', $resortId)->value('EscalationDay');
                    $priority = in_array($request->priority, ['High', 'Medium', 'Low'], true) ? $request->priority : 'Medium';
                    $limits = array_filter([
                        (float) PolicyResolver::get('accommodation.maintenance_sla_hours_' . strtolower($priority), null, null, $resortId),
                        $escalationDays[$resortId] * 24,
                    ], fn ($h) => $h > 0);
                    if (!$limits) continue;
                    $limit = min($limits);

                    $openedAt = Carbon::parse($request->getRawOriginal('created_at') ?: $request->date);
                    $hoursOpen = (int) $openedAt->diffInHours(now(), true);
                    if ($hoursOpen <= $limit) continue;
                    // Repeat once per period, not every day and not only once.
                    $last = $request->getRawOriginal('escalation_notified_at');
                    if ($last && Carbon::parse($last)->diffInHours(now(), true) < $limit) continue;

                    $assigneeDept = $request->Assigned_To ? Employee::where('id', $request->Assigned_To)->where('resort_id', $resortId)->value('Dept_id') : null;
                    $recipients = array_values(array_unique(array_filter(array_merge(
                        [$request->Assigned_To],
                        Common::getDepartmentHodExcomEmployeeIds($resortId, $assigneeDept),
                        Common::engineeringHeadIds($resortId),
                        Common::getResortHrEmployeeIds($resortId),
                        $hoursOpen >= 2 * $limit ? Common::getResortGmEmployeeIds($resortId) : []
                    ))));
                    if (empty($recipients)) continue;

                    try {
                        Common::notifyEmployees(
                            $resortId,
                            $recipients,
                            'Maintenance Request Overdue',
                            "Maintenance request {$request->Request_id} ({$priority} priority) has been open for {$hoursOpen} hours, past its {$limit}-hour SLA.",
                            'Accommodation',
                            $request->id,
                            'accommodation-maintenance-overdue'
                        );
                        $request->update(['escalation_notified_at' => now()]);
                    } catch (\Exception $e) {
                        \Log::warning('Maintenance escalation notification failed for request ' . $request->id . ': ' . $e->getMessage());
                    }
                }
            });
    }

    /**
     * Rule 9 (N5): a finished repair the requester has not confirmed within 3 days closes itself, noted
     * "auto-closed, no reply", and the requester is told. "Finished" is dated by the request's last update.
     */
    private function autoCloseUnconfirmedRepairs()
    {
        MaintanaceRequest::where('Status', \App\Support\MaintenanceStatus::AWAITING)->where('updated_at', '<=', now()->subDays(3))
            ->chunkById(100, function ($requests) {
                foreach ($requests as $request) {
                    try {
                        DB::transaction(function () use ($request) {
                            $request->update(['Status' => 'Closed']);
                            \App\Models\ChildMaintananceRequest::create(['maintanance_request_id' => $request->id, 'resort_id' => $request->resort_id,
                                'ApprovedBy' => 0, 'Status' => 'Closed', 'comments' => 'auto-closed, no reply', 'date' => date('Y-m-d')]);
                        });
                        Common::notifyEmployees((int) $request->resort_id, [(int) $request->Raised_By], 'Maintenance Request Closed',
                            "Maintenance request {$request->Request_id} was closed automatically: the repair was finished and not confirmed within 3 days.",
                            'Accommodation', $request->id);
                    } catch (\Throwable $e) {
                        \Log::warning('Maintenance auto-close failed for request ' . $request->id . ': ' . $e->getMessage());
                    }
                }
            });
    }

    /**
     * Inventory: (1) low stock — spare (Quantity - Occupied) below the item's Minimum Stock tells HR once, cleared
     * when stock recovers; (2) inspection — items whose stock count (last_inspected_at, else created_at) is older than
     * policy accommodation.inventory_inspection_days are listed to HR once per overdue cycle.
     */
    private function checkInventory()
    {
        $items = DB::table('inventory_modules')->get(['id', 'resort_id', 'ItemName', 'Quantity', 'Occupied', 'MinMumStockQty',
            'created_at', 'last_inspected_at', 'inspection_reminded_at', 'low_stock_notified_at']);

        foreach ($items->groupBy('resort_id') as $resortId => $resortItems) {
            $resortId = (int) $resortId;
            $hrIds = Common::getResortHrEmployeeIds($resortId);
            $inspectionDays = (int) PolicyResolver::get('accommodation.inventory_inspection_days', null, null, $resortId);
            $dueForInspection = [];

            foreach ($resortItems as $item) {
                $spare = (int) $item->Quantity - (int) $item->Occupied;
                $low = (int) $item->MinMumStockQty > 0 && $spare < (int) $item->MinMumStockQty;
                if ($low !== (bool) $item->low_stock_notified_at) {
                    DB::table('inventory_modules')->where('id', $item->id)->update(['low_stock_notified_at' => $low ? now() : null]);
                    if ($low) {
                        try {
                            Common::notifyEmployees($resortId, $hrIds, 'Low stock: ' . $item->ItemName,
                                "{$item->ItemName}: " . max(0, $spare) . " spare ({$item->Occupied} of {$item->Quantity} in use), below its minimum stock of {$item->MinMumStockQty}. Reorder needed.",
                                'Accommodation', $item->id, 'accommodation-inventory-low-stock');
                        } catch (\Throwable $e) {
                            \Log::warning("Low stock notification failed for item {$item->id}: " . $e->getMessage());
                        }
                    }
                }

                $countedAt = $item->last_inspected_at ?: $item->created_at;
                if ($inspectionDays > 0 && $countedAt && Carbon::parse($countedAt)->addDays($inspectionDays)->isPast()
                    && (!$item->inspection_reminded_at || $item->inspection_reminded_at < $countedAt)) {
                    $dueForInspection[$item->id] = $item->ItemName;
                }
            }

            if ($dueForInspection) {
                try {
                    $names = array_values($dueForInspection);
                    Common::notifyEmployees($resortId, $hrIds, 'Inventory inspection due',
                        count($names) . " inventory item(s) have not been counted in {$inspectionDays} days: " . implode(', ', array_slice($names, 0, 15))
                            . (count($names) > 15 ? ' and ' . (count($names) - 15) . ' more' : '') . '. Update their quantity on Inventory to record the inspection.',
                        'Accommodation', null, 'accommodation-inventory-inspection');
                    DB::table('inventory_modules')->whereIn('id', array_keys($dueForInspection))->update(['inspection_reminded_at' => now()]);
                } catch (\Throwable $e) {
                    \Log::warning("Inventory inspection reminder failed for resort {$resortId}: " . $e->getMessage());
                }
            }
        }
    }

    /**
     * Bed buffer: free beds (by the room's Block for gender) minus planned arrivals of that gender in the next
     * accommodation.arrival_lookahead_days must stay at or above accommodation.bed_buffer. Planned arrival = an employee
     * with no bed who is Onboarding (joining date unset or within the window) or Active with a future joining date
     * within the window. HR is told when the shortfall appears or changes; nothing is repeated while it stays the same.
     * ponytail: arrivals with no recorded gender are not counted; state kept in the cache, not a table.
     */
    private function checkBedBuffer()
    {
        foreach (DB::table('assing_accommodations')->distinct()->pluck('resort_id')->filter() as $resortId) {
            try {
                $resortId = (int) $resortId;
                $short = self::bedShortfall($resortId);
                $key = "accommodation:bed-buffer-alert:{$resortId}";
                $signature = json_encode($short);
                if (!$short) {
                    Cache::forget($key);
                    continue;
                }
                if (Cache::get($key) === $signature) continue;

                $lines = array_map(fn ($s) => "{$s['gender']}: {$s['free']} free bed(s) for {$s['arrivals']} planned arrival(s), {$s['left']} left (buffer {$s['buffer']})", $short);
                Common::notifyEmployees($resortId, Common::getResortHrEmployeeIds($resortId), 'Beds running short for planned arrivals',
                    implode('; ', $lines) . '.', 'Accommodation', null, 'accommodation-bed-buffer-alert');
                Cache::forever($key, $signature);
            } catch (\Throwable $e) {
                \Log::warning("Bed buffer alert failed for resort {$resortId}: " . $e->getMessage());
            }
        }
    }

    /** [['gender','free','arrivals','left','buffer'], ...] for each gender below the buffer; [] when fine. */
    public static function bedShortfall(int $resortId): array
    {
        $buffer = (int) PolicyResolver::get('accommodation.bed_buffer', null, null, $resortId);
        $today = Carbon::today()->toDateString();
        $horizon = Carbon::today()->addDays((int) PolicyResolver::get('accommodation.arrival_lookahead_days', null, null, $resortId))->toDateString();

        $free = DB::table('assing_accommodations as s')->join('available_accommodation_models as a', 'a.id', '=', 's.available_a_id')
            ->where('s.resort_id', $resortId)->where(fn ($q) => $q->whereNull('s.emp_id')->orWhere('s.emp_id', 0))
            ->selectRaw('lower(a.blockFor) as g, count(*) as n')->groupBy('g')->pluck('n', 'g');
        $arrivals = DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('e.resort_id', $resortId)
            ->where(fn ($q) => $q
                ->where(fn ($o) => $o->where('e.status', 'Onboarding')->where(fn ($d) => $d->whereNull('e.joining_date')->orWhere('e.joining_date', '<=', $horizon)))
                ->orWhere(fn ($a) => $a->whereIn('e.status', ['Active', 'Probationary'])->where('e.joining_date', '>', $today)->where('e.joining_date', '<=', $horizon)))
            ->whereNotExists(fn ($q) => $q->from('assing_accommodations as s')->whereColumn('s.emp_id', 'e.id'))
            ->selectRaw('lower(ra.gender) as g, count(*) as n')->groupBy('g')->pluck('n', 'g');

        $short = [];
        foreach (['male', 'female'] as $g) {
            $need = (int) ($arrivals[$g] ?? 0);
            $left = (int) ($free[$g] ?? 0) - $need;
            if ($need > 0 && $left < $buffer) {
                $short[] = ['gender' => ucfirst($g), 'free' => (int) ($free[$g] ?? 0), 'arrivals' => $need, 'left' => $left, 'buffer' => $buffer];
            }
        }
        return $short;
    }

    // ponytail: re-notifies every day a building stays at/below threshold
    // (no dedup state, unlike the maintenance path above) — upgrade to a
    // last-notified-date column if daily repeats prove too noisy.
    /**
     * Safety net for the per-bed check (App\Services\RoomOccupancyAlert): HR is told once when a room reaches its
     * occupancy alert level (percent full). The old version compared FREE beds with the level, so a 90% level fired
     * as soon as 10% of beds were taken, every day, from occupancy_levels_hit_a_critical_thresholds.
     */
    private function notifyCriticalOccupancy()
    {
        \App\Services\RoomOccupancyAlert::checkAll();
    }
}
