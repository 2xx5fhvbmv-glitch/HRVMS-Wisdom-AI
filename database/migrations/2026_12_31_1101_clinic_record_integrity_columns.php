<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clinic audit (2026-12-24):
 *  H7  clinical notes were varchar(191) and silently cut (non-strict MySQL) -> text.
 *  H2  a booking no longer needs a rank-12 employee (agency doctors can take it) -> doctor_id nullable.
 *  L5  deleting the clinic employee cascaded away every appointment -> restrict.
 *  M1  a reason for Rejected / Cancel -> status_reason.
 *  H9  agency doctors left no author -> author_type / author_id on treatments and certificates.
 *  H6  one active certificate per leave, the old one kept -> superseded_by.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clinic_appointment')) {
            Schema::table('clinic_appointment', function (Blueprint $table) {
                $table->text('description')->nullable()->change();
                if (!Schema::hasColumn('clinic_appointment', 'status_reason')) {
                    $table->text('status_reason')->nullable()->after('status');
                }
            });
            if ($this->foreignKeyExists('clinic_appointment', 'clinic_appointment_doctor_id_foreign')) {
                Schema::table('clinic_appointment', fn (Blueprint $t) => $t->dropForeign('clinic_appointment_doctor_id_foreign'));
            }
            Schema::table('clinic_appointment', function (Blueprint $table) {
                $table->unsignedInteger('doctor_id')->nullable()->change();
                $table->foreign('doctor_id')->references('id')->on('employees')->restrictOnDelete();
            });
        }

        if (Schema::hasTable('clinic_treatment')) {
            Schema::table('clinic_treatment', function (Blueprint $table) {
                $table->text('treatment_provided')->change();
                $table->text('additional_notes')->change();
                if (!Schema::hasColumn('clinic_treatment', 'author_type')) {
                    $table->string('author_type', 20)->nullable()->after('priority');
                    $table->unsignedBigInteger('author_id')->nullable()->after('author_type');
                }
            });
        }

        if (Schema::hasTable('clinic_medical_certificate')) {
            Schema::table('clinic_medical_certificate', function (Blueprint $table) {
                $table->text('description')->nullable()->change();
                $table->text('attachment')->nullable()->change();
                if (!Schema::hasColumn('clinic_medical_certificate', 'author_type')) {
                    $table->string('author_type', 20)->nullable()->after('attachment');
                    $table->unsignedBigInteger('author_id')->nullable()->after('author_type');
                }
                if (!Schema::hasColumn('clinic_medical_certificate', 'superseded_by')) {
                    $table->unsignedBigInteger('superseded_by')->nullable()->after('author_id');
                }
            });
        }
    }

    public function down(): void
    {
        // Text columns are not shortened again (that would cut the notes this migration exists to keep).
        if (Schema::hasTable('clinic_medical_certificate')) {
            Schema::table('clinic_medical_certificate', function (Blueprint $table) {
                foreach (['superseded_by', 'author_id', 'author_type'] as $c) {
                    if (Schema::hasColumn('clinic_medical_certificate', $c)) {
                        $table->dropColumn($c);
                    }
                }
            });
        }
        if (Schema::hasTable('clinic_treatment')) {
            Schema::table('clinic_treatment', function (Blueprint $table) {
                foreach (['author_id', 'author_type'] as $c) {
                    if (Schema::hasColumn('clinic_treatment', $c)) {
                        $table->dropColumn($c);
                    }
                }
            });
        }
        if (Schema::hasTable('clinic_appointment') && Schema::hasColumn('clinic_appointment', 'status_reason')) {
            Schema::table('clinic_appointment', fn (Blueprint $t) => $t->dropColumn('status_reason'));
        }
    }

    private function foreignKeyExists(string $table, string $name): bool
    {
        return (bool) DB::selectOne(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?',
            [$table, $name, 'FOREIGN KEY']
        );
    }
};
