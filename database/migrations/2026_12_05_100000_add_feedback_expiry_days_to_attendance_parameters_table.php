<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Learning Configuration: "Feedback form expiry (days after the training's
// last day)". Null = default 7 (Common::trainingFeedbackDueDate).
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('attendance_parameters', 'feedback_expiry_days')) {
            Schema::table('attendance_parameters', function (Blueprint $table) {
                $table->unsignedSmallInteger('feedback_expiry_days')->nullable()->after('threshold_percentage');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('attendance_parameters', 'feedback_expiry_days')) {
            Schema::table('attendance_parameters', function (Blueprint $table) {
                $table->dropColumn('feedback_expiry_days');
            });
        }
    }
};
