<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client CR 7: industries are managed by the super admin (Admin > Industries) instead of being hard-coded. An industry
 * may name a starter pack to SUGGEST on the client's permissions page; choosing an industry never changes anything by
 * itself. Seeded with the starter-pack industries that existed in code.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('industries')) {
            Schema::create('industries', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120)->unique();
                $table->string('starter_pack', 40)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
            $now = now();
            DB::table('industries')->insert(array_map(fn ($r) => ['name' => $r[0], 'starter_pack' => $r[1], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now], [
                ['Hospitality', 'resort'], ['Construction', 'construction'], ['Retail & F&B', 'retail_fnb'], ['Banking', 'banking'], ['Government', 'government'],
            ]));
        }
        if (!Schema::hasColumn('resorts', 'industry_id')) {
            Schema::table('resorts', function (Blueprint $table) {
                $table->unsignedBigInteger('industry_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('resorts', fn (Blueprint $table) => $table->dropColumn('industry_id'));
        Schema::dropIfExists('industries');
    }
};
