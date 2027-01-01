<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clinic L3 (owner decision 2027-01-01): an agency doctor may use one email at several organizations, so the email is
 * unique per organization. Set-password links are kept per account (TemporaryClinicDoctor::getEmailForPasswordReset);
 * links already sent keep working.
 */
return new class extends Migration
{
    public function up(): void
    {
        $indexes = collect(Schema::getIndexes('temporary_clinic_doctors'))->pluck('name');
        Schema::table('temporary_clinic_doctors', function (Blueprint $table) use ($indexes) {
            if (!$indexes->contains('temporary_clinic_doctors_resort_id_email_unique')) {
                $table->unique(['resort_id', 'email']);
            }
            if ($indexes->contains('temporary_clinic_doctors_email_unique')) {
                $table->dropUnique('temporary_clinic_doctors_email_unique');
            }
            if (!$indexes->contains('temporary_clinic_doctors_email_index')) {
                $table->index('email');   // login looks accounts up by email
            }
        });

        DB::table('temp_clinic_doctor_password_resets as r')
            ->join('temporary_clinic_doctors as d', 'd.email', '=', 'r.email')
            ->update(['r.email' => DB::raw("CONCAT('doctor:', d.id)")]);
    }

    public function down(): void
    {
        // An email used at two organizations cannot go back to unique; fails loudly then.
        Schema::table('temporary_clinic_doctors', function (Blueprint $table) {
            $table->unique('email');
            $table->dropIndex('temporary_clinic_doctors_email_index');
        });
        $hasResortIndex = collect(Schema::getIndexes('temporary_clinic_doctors'))->contains(fn ($i) => $i['columns'] === ['resort_id']);
        Schema::table('temporary_clinic_doctors', function (Blueprint $table) use ($hasResortIndex) {
            $hasResortIndex || $table->index('resort_id');
            $table->dropUnique(['resort_id', 'email']);
        });
    }
};
