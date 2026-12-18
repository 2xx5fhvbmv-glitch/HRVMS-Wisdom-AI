<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Read receipts: first time an employee opens an announcement (mobile detail or web view). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcement_reads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('announcement_id');
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('read_at');
            $table->unique(['announcement_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_reads');
    }
};
