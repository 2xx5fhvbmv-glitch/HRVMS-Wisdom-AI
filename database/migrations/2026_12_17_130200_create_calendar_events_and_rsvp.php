<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave B calendar: system events stored by `calendar:sync` instead of computed on every read (leave, holidays,
 * shifts, accommodation/maintenance, org events), plus an RSVP per invitee on child_events.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            $table->unsignedBigInteger('employee_id')->nullable();   // null = whole resort (public holiday)
            $table->unsignedBigInteger('dept_id')->nullable();
            $table->string('source_type', 30);                       // leave | holiday | shift | maintenance | event
            $table->unsignedBigInteger('source_id');
            $table->string('title');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('start_time', 20)->nullable();
            $table->string('end_time', 20)->nullable();
            $table->string('status', 30)->nullable();
            $table->timestamps();
            $table->index(['resort_id', 'start_date']);
            $table->index(['resort_id', 'employee_id']);
        });
        Schema::table('child_events', function (Blueprint $table) {
            $table->string('rsvp_status', 10)->default('pending');  // pending | accepted | declined | maybe
            $table->dateTime('rsvp_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_events');
        Schema::table('child_events', fn (Blueprint $table) => $table->dropColumn(['rsvp_status', 'rsvp_at']));
    }
};
