<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F8 acknowledgement ledger: one append-only row each time someone accepts / signs something (a document, an approval,
 * an announcement). App\Services\AcknowledgementService is the only writer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acknowledgements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            $table->unsignedBigInteger('employee_id')->nullable();      // employees.id (null for a signer with no employee row)
            $table->unsignedBigInteger('resort_admin_id')->nullable();  // resort_admins.id of the signer, when known
            $table->string('subject_type', 64);                         // e.g. payroll-approval, announcement, offer-contract
            $table->string('subject_id', 64);
            $table->char('document_hash', 64);                          // sha256 of what was accepted
            $table->string('signature_path')->nullable();               // frozen signature snapshot (StorageHelper path)
            $table->string('signature_name')->nullable();               // signer name / typed signature
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('channel', 10)->default('web');              // web | mobile | system
            $table->dateTime('signed_at');
            $table->timestamps();
            $table->index(['resort_id', 'subject_type', 'subject_id']);
            $table->index(['resort_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acknowledgements');
    }
};
