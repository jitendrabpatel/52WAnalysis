<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client onboarding for registered (SEBI Research Analyst) mode: the KYC details a client gives and
 * the version of the client terms they accepted, with when and from where. The PAN is stored encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('full_name', 120);
            $table->text('pan');
            $table->date('date_of_birth');
            $table->string('terms_version', 20);
            $table->boolean('ai_use_acknowledged')->default(false);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('accepted_at');
            $table->index(['user_id', 'terms_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_agreements');
    }
};
