<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Wave B reporting: scheduled distribution of a predefined report (report_schedules) and the archive of every run (report_runs). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('created_by');         // resort_admins.id — the report runs with this user's access
            $table->string('report_group', 30);               // payroll | visa | wfp | ... (ReportDistribution::GROUPS)
            $table->string('report_key', 100);
            $table->json('filters')->nullable();
            $table->string('format', 10)->default('pdf');     // pdf | excel | csv
            $table->string('frequency', 10);                  // daily | weekly | monthly
            $table->json('recipients');                       // {"employee_ids":[..],"emails":[..]}
            $table->boolean('active')->default(true);
            $table->dateTime('next_run_at')->nullable()->index();
            $table->dateTime('last_run_at')->nullable();
            $table->timestamps();
        });
        Schema::create('report_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('report_schedule_id')->nullable()->index();
            $table->string('report_group', 30);
            $table->string('report_key', 100);
            $table->string('format', 10);
            $table->string('file_name')->nullable();
            $table->string('file_path')->nullable();          // StorageHelper path
            $table->string('status', 10);                     // done | failed
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_runs');
        Schema::dropIfExists('report_schedules');
    }
};
