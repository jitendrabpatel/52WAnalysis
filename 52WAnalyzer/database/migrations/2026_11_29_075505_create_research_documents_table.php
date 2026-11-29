<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Annual reports and earnings-call transcripts read for research reports: what was found in each
 * (an AI summary of selected passages), kept per document so each is read only once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('research_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_id')->constrained()->cascadeOnDelete();
            $table->string('url_hash', 64);
            $table->text('url');
            $table->string('kind', 30);
            $table->string('title', 300);
            $table->string('status', 20)->default('pending');
            $table->json('analysis')->nullable();
            $table->unsignedInteger('pages')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('analysed_at')->nullable();
            $table->timestamps();

            $table->unique(['stock_id', 'url_hash', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('research_documents');
    }
};
