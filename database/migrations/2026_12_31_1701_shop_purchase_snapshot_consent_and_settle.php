<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shop QA (Module 19):
 *  C1 — each purchase remembers its product name, unit price and currency; amounts on the row
 *       (price, cash_paid, payroll_deducted, settled_amount) are in that currency. Back-filled
 *       from the current product.
 *  H1 — who recorded the consent and how (employee_app / in_person_hr) plus HR's reason.
 *  H2 — HR "Settle": amount, method, note, who and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payments')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table) {
            if (!Schema::hasColumn('payments', 'currency')) {
                $table->string('currency', 10)->default('USD')->after('price');
            }
            if (!Schema::hasColumn('payments', 'product_name')) {
                $table->string('product_name', 191)->nullable()->after('product_id');
            }
            if (!Schema::hasColumn('payments', 'unit_price')) {
                $table->decimal('unit_price', 10, 2)->nullable()->after('quantity');
            }
            if (!Schema::hasColumn('payments', 'consent_channel')) {
                $table->string('consent_channel', 20)->nullable()->after('status');
            }
            if (!Schema::hasColumn('payments', 'consented_by')) {
                $table->unsignedInteger('consented_by')->nullable()->after('consent_channel');
            }
            if (!Schema::hasColumn('payments', 'consent_reason')) {
                $table->string('consent_reason', 500)->nullable()->after('consented_by');
            }
            if (!Schema::hasColumn('payments', 'settled_amount')) {
                $table->decimal('settled_amount', 10, 2)->default(0)->after('payroll_deducted');
            }
            if (!Schema::hasColumn('payments', 'settle_method')) {
                $table->string('settle_method', 50)->nullable()->after('settled_amount');
            }
            if (!Schema::hasColumn('payments', 'settle_note')) {
                $table->string('settle_note', 500)->nullable()->after('settle_method');
            }
            if (!Schema::hasColumn('payments', 'settled_by')) {
                $table->unsignedInteger('settled_by')->nullable()->after('settle_note');
            }
            if (!Schema::hasColumn('payments', 'settled_at')) {
                $table->timestamp('settled_at')->nullable()->after('settled_by');
            }
        });

        // Back-fill the snapshot from today's product (the only record there is).
        if (Schema::hasTable('products')) {
            DB::statement("UPDATE payments pay JOIN products p ON p.id = pay.product_id
                SET pay.currency = CASE WHEN p.currency_type = 'MVR' THEN 'MVR' ELSE 'USD' END,
                    pay.product_name = COALESCE(pay.product_name, p.name),
                    pay.unit_price = COALESCE(pay.unit_price, CASE WHEN pay.quantity > 0 THEN ROUND(pay.price / pay.quantity, 2) ELSE pay.price END)");
        }
        // Older consents keep consent_channel NULL: nothing recorded whether the phone or HR gave them.
    }

    public function down(): void
    {
        if (!Schema::hasTable('payments')) {
            return;
        }
        Schema::table('payments', function (Blueprint $table) {
            foreach (['currency', 'product_name', 'unit_price', 'consent_channel', 'consented_by', 'consent_reason',
                      'settled_amount', 'settle_method', 'settle_note', 'settled_by', 'settled_at'] as $col) {
                if (Schema::hasColumn('payments', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
