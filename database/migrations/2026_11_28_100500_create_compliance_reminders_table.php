<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One row per bell notification the compliance check sends HR about a breach
// (resort_notifications has no link back to the compliance row), so the issue
// panel on People › Compliance can list its past reminders.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compliance_reminders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('compliance_id');
            $table->unsignedInteger('resort_id');
            $table->unsignedInteger('sent_to')->nullable();  // employees.id of the HR person notified
            $table->unsignedInteger('sent_by')->nullable();  // resort_admins.id who ran the check; null = automatic
            $table->timestamp('sent_at')->useCurrent();
            $table->index(['compliance_id', 'resort_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_reminders');
    }
};
