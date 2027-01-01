<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wave B support: employee → HR tickets (separate from `support`, which goes to the platform team), with response and
 * resolve due times from policy and the SLA reminder / escalation stamps `hr-tickets:sla` sets once each.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['support.hr_response_hours', 'support', 'number', 24, 'Hours HR has to give a first reply to an employee ticket'],
        ['support.hr_resolve_hours', 'support', 'number', 72, 'Hours HR has to resolve an employee ticket'],
    ];

    public function up(): void
    {
        Schema::create('hr_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('employee_id')->index();      // raised by (employees.id)
            $table->string('category', 50)->nullable();
            $table->string('subject');
            $table->text('description');
            $table->string('status', 15)->default('open');           // open | answered | resolved
            $table->unsignedBigInteger('assigned_to')->nullable();   // employees.id (HR)
            $table->dateTime('response_due_at');
            $table->dateTime('resolve_due_at');
            $table->dateTime('first_response_at')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('response_reminded_at')->nullable();
            $table->dateTime('resolve_escalated_at')->nullable();
            $table->timestamps();
        });
        Schema::create('hr_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('hr_ticket_id')->index();
            $table->unsignedBigInteger('employee_id');               // author (employees.id)
            $table->text('body');
            $table->timestamps();
        });
        $now = now();
        DB::table('policy_definitions')->insertOrIgnore(array_map(fn ($d) => [
            'key' => $d[0], 'module' => $d[1], 'value_type' => $d[2], 'default_value' => json_encode($d[3]),
            'description' => $d[4], 'created_at' => $now, 'updated_at' => $now,
        ], self::DEFINITIONS));
    }

    public function down(): void
    {
        DB::table('policy_definitions')->whereIn('key', array_column(self::DEFINITIONS, 0))->delete();
        Schema::dropIfExists('hr_ticket_messages');
        Schema::dropIfExists('hr_tickets');
    }
};
