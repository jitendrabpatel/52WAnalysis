<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * stock_fundamentals: a company's published financials (P&L, balance sheet, cash flow, ratios,
 * shareholding, documents) as last fetched, so reports do not re-download them every time.
 * research_reports: each generated research report, kept so the page and the Word download match.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_fundamentals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('source', 50);
            $table->string('source_url')->nullable();
            $table->json('payload');
            $table->timestamp('fetched_at');
            $table->timestamps();
        });

        Schema::create('research_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('payload');
            $table->timestamps();

            $table->index(['stock_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('research_reports');
        Schema::dropIfExists('stock_fundamentals');
    }
};
