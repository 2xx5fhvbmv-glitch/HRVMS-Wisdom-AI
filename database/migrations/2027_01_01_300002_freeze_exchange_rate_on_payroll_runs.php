<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Settings audit M3 (rule 4): a payroll run keeps the rate and currency it was made with. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('payroll', 'fx_rate')) {
            Schema::table('payroll', function (Blueprint $t) {
                $t->decimal('fx_rate', 12, 6)->nullable();        // MVR for one USD
                $t->string('fx_currency', 10)->nullable();        // Dollar | MVR: what the run's figures are in
            });
        }
        // Runs made before this: no rate was ever stored, so they keep the one they are shown with today.
        DB::statement("UPDATE payroll p JOIN resort_site_settings s ON s.resort_id = p.resort_id
            SET p.fx_rate = IF(s.DollertoMVR > 0, s.DollertoMVR, 15.42),
                p.fx_currency = CASE WHEN p.payroll_unit = 'MVR' THEN 'MVR' WHEN p.payroll_unit = 'USD' THEN 'Dollar' WHEN s.currency = 'MVR' THEN 'MVR' ELSE 'Dollar' END
            WHERE p.fx_rate IS NULL");
    }

    public function down(): void
    {
        Schema::table('payroll', fn (Blueprint $t) => $t->dropColumn(['fx_rate', 'fx_currency']));
    }
};
