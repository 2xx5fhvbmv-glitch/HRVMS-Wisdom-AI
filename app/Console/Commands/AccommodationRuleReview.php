<?php

namespace App\Console\Commands;

use App\Services\BedAssignmentGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Accommodation audit L1: people and items that break the bed rules (4, 5, 7), for HR to put right. Changes nothing. */
class AccommodationRuleReview extends Command
{
    protected $signature = 'accommodation:rule-review {--resort= : Only this organization id}';

    protected $description = 'List beds and inventory that break the accommodation rules (read only)';

    public function handle(): int
    {
        $beds = DB::table('assing_accommodations as a')
            ->join('available_accommodation_models as r', 'r.id', '=', 'a.available_a_id')
            ->join('employees as e', 'e.id', '=', 'a.emp_id')
            ->leftJoin('resort_admins as p', 'p.id', '=', 'e.Admin_Parent_id')
            ->leftJoin('building_models as b', 'b.id', '=', 'r.BuildingName')
            ->where('e.status', '!=', 'Offboarding')   // rule 5: they keep their bed until they leave
            ->when($this->option('resort'), fn ($q, $id) => $q->where('a.resort_id', $id))
            ->orderBy('a.resort_id')->orderBy('e.Emp_id')
            ->get(['a.id', 'a.emp_id', 'a.resort_id', 'a.BedNo', 'e.Emp_id', 'p.first_name', 'p.last_name', 'r.RoomNo', 'r.Floor', 'b.BuildingName']);

        $rows = [];
        foreach ($beds as $x) {
            // The same check that refuses a new assignment.
            // ponytail: a rank mismatch HR already approved with a reason is listed too; the reason is only in the room history.
            $problem = DB::transaction(fn () => BedAssignmentGuard::refusal($x->id, $x->emp_id, $x->resort_id));
            if ($problem) {
                $rows[] = [$x->resort_id, $x->Emp_id, trim("{$x->first_name} {$x->last_name}"),
                    ($x->BuildingName ?: '-') . " / floor {$x->Floor} / room {$x->RoomNo} / {$x->BedNo}", $problem];
            }
        }
        $this->table(['Organization', 'Code', 'Name', 'Bed', 'What is wrong'], $rows);

        $stock = DB::table('inventory_modules')->when($this->option('resort'), fn ($q, $id) => $q->where('resort_id', $id))
            ->whereColumn('Occupied', '>', 'Quantity')->orderBy('resort_id')->get(['resort_id', 'ItemName', 'ItemCode', 'Quantity', 'Occupied']);
        $this->table(['Organization', 'Item', 'Code', 'Quantity', 'In use'], $stock->map(fn ($i) => array_values((array) $i))->all());
        $this->info(count($rows) . ' bed(s) and ' . $stock->count() . ' inventory item(s) to review. Nothing was changed.');

        return self::SUCCESS;
    }
}
