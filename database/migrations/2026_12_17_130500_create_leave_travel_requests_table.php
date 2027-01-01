<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave B leave: a typed transfer (airport | ferry | seaplane) or ticket booking request for a leave, with a status HR
 * moves along and, once booked, the ticket file — filed in the employee's own folder (Flight_Ticket_Received).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_travel_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('employee_id')->index();
            $table->unsignedBigInteger('leave_request_id')->nullable()->index();
            $table->string('kind', 10);                          // transfer | ticket
            $table->string('transfer_type', 10)->nullable();     // airport | ferry | seaplane (transfer only)
            $table->string('direction', 10);                     // departure | return
            $table->date('travel_date');
            $table->string('destination')->nullable();
            $table->string('status', 12)->default('requested');  // requested | booked | cancelled
            $table->string('booking_reference', 60)->nullable();
            $table->unsignedBigInteger('ticket_file_id')->nullable(); // child_file_management.id (employee's Flight_Ticket_Received folder)
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('handled_by')->nullable(); // resort_admins.id
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_travel_requests');
    }
};
