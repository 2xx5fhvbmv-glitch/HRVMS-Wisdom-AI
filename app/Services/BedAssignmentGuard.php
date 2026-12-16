<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * One check for every path that puts an employee in a bed (web assign / move, mobile assign / move, bulk import).
 * Returns why the assignment must be refused, or null when it may go ahead.
 *  - double booking: the bed already holds someone else (rooms have exactly Capacity bed rows, so a free bed row
 *    is also the capacity check);
 *  - gender rule: the room's "Block for" (Male/Female), then the floor's gender, else the building's (M/F; X = mixed).
 *    An employee with no recorded gender is not refused (nothing to compare).
 * Locks the bed row (lockForUpdate): call it inside the caller's transaction so a concurrent assign waits, then sees the bed taken.
 */
class BedAssignmentGuard
{
    public static function refusal($bedId, $employeeId, $resortId): ?string
    {
        $bed = DB::table('assing_accommodations as s')
            ->join('available_accommodation_models as a', 'a.id', '=', 's.available_a_id')
            ->leftJoin('building_models as b', 'b.id', '=', 'a.BuildingName')
            ->leftJoin('building_floors as f', fn ($j) => $j->on('f.building_id', '=', 'b.id')->on('f.floor', '=', 'a.Floor'))
            ->where('s.id', $bedId)->where('s.resort_id', $resortId)
            ->lockForUpdate()
            ->first(['s.emp_id', 's.BedNo', 'a.RoomNo', 'a.blockFor', 'f.gender as floor_gender', 'b.gender as building_gender']);
        if (!$bed) {
            return 'Bed not found.';
        }
        if (!empty($bed->emp_id) && (int) $bed->emp_id !== (int) $employeeId) {
            return "{$bed->BedNo} in room {$bed->RoomNo} is already taken.";
        }

        $gender = strtolower((string) DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('e.id', $employeeId)->where('e.resort_id', $resortId)->value('ra.gender'));
        if (!in_array($gender, ['male', 'female'], true)) {
            return null;
        }
        $rules = [
            'room' => strtolower((string) $bed->blockFor),
            'floor/building' => ['m' => 'male', 'f' => 'female'][strtolower((string) ($bed->floor_gender ?: $bed->building_gender))] ?? '',
        ];
        foreach ($rules as $where => $rule) {
            if (in_array($rule, ['male', 'female'], true) && $rule !== $gender) {
                return "Room {$bed->RoomNo} is for {$rule} staff only ({$where} rule); this employee is {$gender}.";
            }
        }
        return null;
    }
}
