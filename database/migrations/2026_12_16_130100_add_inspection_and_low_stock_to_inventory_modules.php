<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * last_inspected_at: set when HR saves the item's stock count (Inventory › edit); inspection reminders count from it
 * (or created_at). inspection_reminded_at / low_stock_notified_at: once-per-crossing guards for the daily
 * accommodation:escalation-reminder run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_modules', function (Blueprint $table) {
            $table->timestamp('last_inspected_at')->nullable()->after('default_qty_per_unit');
            $table->timestamp('inspection_reminded_at')->nullable()->after('last_inspected_at');
            $table->timestamp('low_stock_notified_at')->nullable()->after('inspection_reminded_at');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_modules', function (Blueprint $table) {
            $table->dropColumn(['last_inspected_at', 'inspection_reminded_at', 'low_stock_notified_at']);
        });
    }
};
