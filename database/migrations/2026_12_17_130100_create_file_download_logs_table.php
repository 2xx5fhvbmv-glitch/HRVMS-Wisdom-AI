<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Wave B files: every download served by FileDownloadController (who, which file, from where). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_download_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('file_id')->index();          // child_file_management.id
            $table->unsignedBigInteger('downloaded_by')->nullable(); // resort_admins.id
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_download_logs');
    }
};
