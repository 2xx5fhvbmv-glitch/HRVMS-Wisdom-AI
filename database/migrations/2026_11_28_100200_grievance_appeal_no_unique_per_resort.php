<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GrievanceAppeal numbers appeals per resort (APL-00001, APL-00002 ... in each resort), but appeal_no was unique across
 * all resorts, so the first appeal in a second resort failed with "Duplicate entry 'APL-00001'". Unique per resort instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        $indexes = collect(DB::select('SHOW INDEX FROM grievance_appeals'))->pluck('Key_name');
        Schema::table('grievance_appeals', function (Blueprint $t) use ($indexes) {
            if ($indexes->contains('grievance_appeals_appeal_no_unique')) {
                $t->dropUnique('grievance_appeals_appeal_no_unique');
            }
            if (!$indexes->contains('grievance_appeals_resort_appeal_no_unique')) {
                $t->unique(['resort_id', 'appeal_no'], 'grievance_appeals_resort_appeal_no_unique');
            }
        });
    }

    public function down(): void
    {
        Schema::table('grievance_appeals', function (Blueprint $t) {
            $t->dropUnique('grievance_appeals_resort_appeal_no_unique');
            $t->unique('appeal_no');
        });
    }
};
