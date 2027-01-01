<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** W4: structured do's & don'ts per resort, edited by HR on Onboarding › Configuration, shown to expat new hires. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboarding_dos_donts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->string('kind', 4);            // do | dont
            $table->string('text', 500);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_dos_donts');
    }
};
