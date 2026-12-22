<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client CR Part 2 — Group of Companies, cost split only: a group owns several organizations; an employee is paid by one
 * organization and part of their cost is charged to other organizations of the same group (employee_cost_splits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('company_groups')) {
            Schema::create('company_groups', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120)->unique();
                $table->timestamps();
            });
        }
        if (!Schema::hasColumn('resorts', 'company_group_id')) {
            Schema::table('resorts', function (Blueprint $table) {
                $table->unsignedBigInteger('company_group_id')->nullable()->index();
            });
        }
        if (!Schema::hasTable('employee_cost_splits')) {
            Schema::create('employee_cost_splits', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('resort_id');          // the paying organization
                $table->unsignedInteger('employee_id');
                $table->unsignedInteger('target_resort_id');   // the organization charged
                $table->decimal('percent', 5, 2);
                $table->timestamps();
                $table->unique(['employee_id', 'target_resort_id']);
                $table->index('resort_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_cost_splits');
        if (Schema::hasColumn('resorts', 'company_group_id')) {
            Schema::table('resorts', fn (Blueprint $table) => $table->dropColumn('company_group_id'));
        }
        Schema::dropIfExists('company_groups');
    }
};
