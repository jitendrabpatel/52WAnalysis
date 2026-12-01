<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every recommendation shown to clients in registered (SEBI Research Analyst) mode, kept permanently:
 * what was recommended, when, and a hash of the exact content, for the record-keeping SEBI requires.
 * Rows are only ever added, never changed or deleted by the application.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recommendation_logs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30);
            $table->foreignId('stock_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 40);
            $table->json('payload');
            $table->char('content_hash', 64);
            $table->string('ra_registration_number', 30);
            $table->timestamp('published_at');
            $table->unique(['kind', 'stock_id', 'reference']);
            $table->index('published_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recommendation_logs');
    }
};
