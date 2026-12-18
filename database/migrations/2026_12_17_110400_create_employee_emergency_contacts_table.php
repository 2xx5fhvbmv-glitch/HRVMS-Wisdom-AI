<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Several emergency contacts per employee. The first row (sort_order 0) mirrors the old flat employees.emg_cont_*
 * columns, which stay and stay readable (App\Services\PeopleService keeps the two in step). Existing contacts are
 * copied into the first row here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_emergency_contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('employee_id')->index();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('relationship')->nullable();
            $table->string('phone')->nullable();
            $table->string('alt_phone')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->unsignedInteger('sort_order')->default(0);   // 0 = primary (= the flat columns)
            $table->timestamps();
        });

        $now = now();
        DB::table('employees')
            ->where(fn ($q) => $q->whereNotNull('emg_cont_first_name')->where('emg_cont_first_name', '!=', '')
                ->orWhere(fn ($w) => $w->whereNotNull('emg_cont_no')->where('emg_cont_no', '!=', '')))
            ->select('id', 'resort_id', 'emg_cont_first_name', 'emg_cont_last_name', 'emg_cont_relationship', 'emg_cont_no',
                'emg_cont_alt_no', 'emg_cont_email', 'emg_cont_current_address')
            ->orderBy('id')
            ->chunk(500, function ($rows) use ($now) {
                DB::table('employee_emergency_contacts')->insert($rows->map(fn ($e) => [
                    'resort_id' => $e->resort_id, 'employee_id' => $e->id,
                    'first_name' => $e->emg_cont_first_name, 'last_name' => $e->emg_cont_last_name,
                    'relationship' => $e->emg_cont_relationship, 'phone' => $e->emg_cont_no, 'alt_phone' => $e->emg_cont_alt_no,
                    'email' => $e->emg_cont_email, 'address' => $e->emg_cont_current_address,
                    'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_emergency_contacts');
    }
};
