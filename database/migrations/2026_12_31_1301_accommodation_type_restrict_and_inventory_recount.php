<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accommodation audit C1 / H3 (rules 6 and 7):
 *  - deleting an accommodation type no longer cascades through its rooms, beds and item links (FK -> RESTRICT;
 *    the controller refuses a type that rooms still use);
 *  - one-time recount of every item's "In use" (inventory_modules.Occupied) from the units placed in rooms
 *    (available_accommodation_inv_items.quantity). Assign / move / unassign / release no longer touch it.
 */
return new class extends Migration
{
    private string $fk = 'available_accommodation_models_accommodation_type_id_foreign';

    public function up(): void
    {
        if (Schema::hasTable('available_accommodation_models') && Schema::hasColumn('available_accommodation_models', 'Accommodation_type_id')) {
            $this->swapFk('restrict');
        }

        if (Schema::hasTable('inventory_modules') && Schema::hasTable('available_accommodation_inv_items') && Schema::hasColumn('inventory_modules', 'Occupied')) {
            DB::statement("
                UPDATE inventory_modules i
                LEFT JOIN (
                    SELECT l.Item_id, SUM(COALESCE(l.quantity, 1)) placed
                    FROM available_accommodation_inv_items l
                    JOIN available_accommodation_models a ON a.id = l.Available_Acc_id
                    JOIN inventory_modules im ON im.id = l.Item_id AND im.resort_id = a.resort_id
                    GROUP BY l.Item_id
                ) p ON p.Item_id = i.id
                SET i.Occupied = COALESCE(p.placed, 0)
            ");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('available_accommodation_models') && Schema::hasColumn('available_accommodation_models', 'Accommodation_type_id')) {
            $this->swapFk('cascade');
        }
    }

    private function swapFk(string $onDelete): void
    {
        $exists = collect(DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            ['available_accommodation_models', $this->fk]
        ))->isNotEmpty();

        Schema::table('available_accommodation_models', function (Blueprint $t) use ($exists, $onDelete) {
            if ($exists) {
                $t->dropForeign($this->fk);
            }
            $t->foreign('Accommodation_type_id', $this->fk)->references('id')->on('accommodation_types')->onDelete($onDelete);
        });
    }
};
