<?php

use App\Models\Compliance;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Give existing rule-based compliance rows their fixed default severity
 * (Compliance::DEFAULT_SEVERITY), so the Compliance page stops showing them
 * as "Unrated". New rows get it from the Compliance `creating` hook.
 *
 * Only rows with severity_ai NULL are touched (soft-deleted ones included, so a
 * restore isn't unrated). Rows the AI has rated are never changed.
 *
 * Rollback marker: filled rows get ai_status = 'default' (no new table/column).
 * Nothing reads a stored ai_status except "== 'ready'" right after an AI call,
 * and the AI batch picks rows by ai_generated_at, so the marker changes no
 * behaviour; a later AI run overwrites it with 'ready'/'failed'. down() clears
 * severity_ai + ai_status on rows still marked 'default'. A filled row that had
 * ai_status 'failed'/'timeout' comes back as NULL (that value has no reader).
 */
return new class extends Migration
{
    public function up(): void
    {
        $names = DB::table('compliances')->whereNull('severity_ai')->distinct()->pluck('compliance_breached_name');

        foreach ($names as $name) {
            DB::table('compliances')->whereNull('severity_ai')->where('compliance_breached_name', $name)
                ->update(['severity_ai' => Compliance::defaultSeverity($name), 'ai_status' => 'default']);
        }
    }

    public function down(): void
    {
        DB::table('compliances')->where('ai_status', 'default')->update(['severity_ai' => null, 'ai_status' => null]);
    }
};
