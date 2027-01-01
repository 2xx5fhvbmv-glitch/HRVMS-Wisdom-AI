<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner decision 2027-01-01: organizations 25 and 28 both had prefix SR. 25 (Spring Resort) keeps it; 28 (Test Resort)
 * becomes TR. Its SR-n employee codes become TR-n (they sign in to the app with the new code), with the copies of the
 * code in payroll rows and the names of their File Management folders.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('SR', 'TR');
    }

    public function down(): void
    {
        $this->rename('TR', 'SR');
    }

    private function rename(string $from, string $to): void
    {
        $id = 28;
        $isTestResort = DB::table('resorts')->where('id', $id)->where('resort_name', 'Test Resort')->where('resort_prefix', $from)->exists();
        if (!$isTestResort || ($to === 'TR' && DB::table('resorts')->where('id', '!=', $id)->where('resort_prefix', $to)->exists())) {
            return;
        }
        $new = DB::raw("CONCAT('{$to}', SUBSTRING(Emp_id, " . (strlen($from) + 1) . '))');
        DB::transaction(function () use ($id, $from, $to, $new) {
            if (DB::table('employees')->where('resort_id', $id)->where('Emp_id', 'like', "{$to}-%")->exists()) {
                throw new RuntimeException("Employee codes starting with {$to}- already exist in organization {$id}; nothing changed.");
            }
            $codes = DB::table('employees')->where('resort_id', $id)->where('Emp_id', 'like', "{$from}-%")->pluck('Emp_id')->unique()->all();
            foreach (['payroll_employees', 'payroll_reviews', 'payroll_deductions', 'payroll_service_charges', 'payroll_time_and_attandance'] as $table) {
                DB::table($table)->whereIn('payroll_id', DB::table('payroll')->where('resort_id', $id)->select('id'))->whereIn('Emp_id', $codes)->update(['Emp_id' => $new]);
            }
            DB::table('filemangement_systems')->where('resort_id', $id)->where('Folder_Type', 'categorized')->where('UnderON', 0)->whereIn('Folder_Name', $codes)
                ->update(['Folder_Name' => DB::raw(str_replace('Emp_id', 'Folder_Name', "CONCAT('{$to}', SUBSTRING(Emp_id, " . (strlen($from) + 1) . '))'))]);
            DB::table('employees')->where('resort_id', $id)->whereIn('Emp_id', $codes)->update(['Emp_id' => $new]);
            DB::table('resorts')->where('id', $id)->update(['resort_prefix' => $to]);
        });
    }
};
