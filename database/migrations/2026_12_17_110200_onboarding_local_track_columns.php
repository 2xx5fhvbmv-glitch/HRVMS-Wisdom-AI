<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W4: a local hire has no entry pass or flight ticket, so those two files become optional (still required for
 * expats by the controller). Adds the pickup chat link HR can give the new hire.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_itineraries', function (Blueprint $table) {
            $table->string('entry_pass_file')->nullable()->change();
            $table->string('flight_ticket_file')->nullable()->change();
            $table->string('pickup_chat_link', 500)->nullable()->after('pickup_status');
        });
    }

    public function down(): void
    {
        Schema::table('employee_itineraries', function (Blueprint $table) {
            $table->dropColumn('pickup_chat_link');
        });
    }
};
