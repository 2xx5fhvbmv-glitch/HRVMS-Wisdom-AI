<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clinic audit H9 / rule 6: every edit of a treatment note keeps the old text (who, when) — never deleted.
 * Clinic audit H10 / rule 8: who opened whose medical history, treatment or certificate, and when (no medical content).
 * author/viewer type: employee | doctor (temporary_clinic_doctors.id) | admin (resort_admins.id).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('clinic_treatment_versions')) {
            Schema::create('clinic_treatment_versions', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('resort_id')->index();
                $table->unsignedBigInteger('clinic_treatment_id')->index();
                $table->text('treatment_provided')->nullable();
                $table->text('additional_notes')->nullable();
                $table->string('author_type', 20)->nullable();
                $table->unsignedBigInteger('author_id')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('clinic_record_access_logs')) {
            Schema::create('clinic_record_access_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('resort_id')->index();
                $table->string('viewer_type', 20);
                $table->unsignedBigInteger('viewer_id');
                $table->unsignedInteger('patient_employee_id')->index();
                $table->string('record_type', 30);   // medical_history | treatment | medical_certificate
                $table->unsignedBigInteger('record_id')->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_record_access_logs');
        Schema::dropIfExists('clinic_treatment_versions');
    }
};
