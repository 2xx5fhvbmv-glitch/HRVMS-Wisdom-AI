<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token table for the 'temp-clinic-doctor' password broker (config/auth.php):
 * the set-password link HR's create/reset emails to a temporary clinic doctor
 * instead of a plaintext password. Same shape as shopkeeper_password_resets.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('temp_clinic_doctor_password_resets')) {
            return;
        }
        Schema::create('temp_clinic_doctor_password_resets', function (Blueprint $table) {
            $table->id();
            $table->string('email', 190)->index();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('temp_clinic_doctor_password_resets');
    }
};
