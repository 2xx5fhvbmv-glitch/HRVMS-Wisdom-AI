<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * One check for every path that puts an employee in a bed (web assign / move, mobile assign / move, bulk import).
 * Returns why the assignment must be refused, or null when it may go ahead.
 *  - double booking: the bed already holds someone else (rooms have exactly Capacity bed rows, so a free bed row
 *    is also the capacity check);
 *  - who may be housed (rule 5): Active (or On Leave) employees, Onboarding employees with a start date. Offboarding
 *    employees keep their bed but get no new one and are not moved; Inactive employees are refused;
 *  - gender rule: the room's "Block for" (Male/Female), then the floor's gender, else the building's (M/F; X = mixed).
 *    An employee with no recorded gender is not refused (nothing to compare);
 *  - rank rule (rule 4): the room's RoomType must be the employee's rank, unless HR writes a reason ($rankReason),
 *    which the caller stores in the accommodation history.
 * Locks the bed row (lockForUpdate): call it inside the caller's transaction so a concurrent assign waits, then sees the bed taken.
 */
class BedAssignmentGuard
{
    public static function refusal($bedId, $employeeId, $resortId, ?string $rankReason = null): ?string
    {
        $bed = DB::table('assing_accommodations as s')
            ->join('available_accommodation_models as a', 'a.id', '=', 's.available_a_id')
            ->leftJoin('building_models as b', 'b.id', '=', 'a.BuildingName')
            ->leftJoin('building_floors as f', fn ($j) => $j->on('f.building_id', '=', 'b.id')->on('f.floor', '=', 'a.Floor'))
            ->where('s.id', $bedId)->where('s.resort_id', $resortId)
            ->lockForUpdate()
            ->first(['s.emp_id', 's.BedNo', 'a.RoomNo', 'a.RoomType', 'a.blockFor', 'f.gender as floor_gender', 'b.gender as building_gender']);
        if (!$bed) {
            return 'Bed not found.';
        }
        if (!empty($bed->emp_id) && (int) $bed->emp_id !== (int) $employeeId) {
            return "{$bed->BedNo} in room {$bed->RoomNo} is already taken.";
        }

        $emp = DB::table('employees as e')->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('e.id', $employeeId)->where('e.resort_id', $resortId)
            ->first(['e.status', 'e.rank', 'e.joining_date', 'ra.gender']);
        if (!$emp) {
            return 'Employee not found.';
        }
        $status = (string) $emp->status;
        if ($status === 'Offboarding') {
            return 'This employee is leaving: they keep their current bed but cannot be given a new one or moved.';
        }
        if ($status === 'Onboarding' && empty($emp->joining_date)) {
            return 'This employee is still onboarding without a start date; set the start date first.';
        }
        if (!in_array($status, ['Active', 'On Leave', 'Onboarding'], true)) {
            return "This employee's status is {$status}; only active or onboarding staff can be given a bed.";
        }

        $gender = strtolower((string) $emp->gender);
        if (in_array($gender, ['male', 'female'], true)) {
            $rules = [
                'room' => strtolower((string) $bed->blockFor),
                'floor/building' => ['m' => 'male', 'f' => 'female'][strtolower((string) ($bed->floor_gender ?: $bed->building_gender))] ?? '',
            ];
            foreach ($rules as $where => $rule) {
                if (in_array($rule, ['male', 'female'], true) && $rule !== $gender) {
                    return "Room {$bed->RoomNo} is for {$rule} staff only ({$where} rule); this employee is {$gender}.";
                }
            }
        }

        if ((string) $bed->RoomType !== '' && (string) $bed->RoomType !== (string) $emp->rank && trim((string) $rankReason) === '') {
            $label = config('settings.eligibilty')[$bed->RoomType] ?? $bed->RoomType;
            return "Room {$bed->RoomNo} is meant for rank {$label}; give a written reason to house this employee there.";
        }
        return null;
    }
}
