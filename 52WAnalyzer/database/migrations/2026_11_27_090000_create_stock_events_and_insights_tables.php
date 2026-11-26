<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One timeline for everything that happens around a stock or its sector.
        Schema::create('stock_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('sector', 120)->nullable(); // set for sector-wide news (stock_id is then null)
            $table->string('source', 20); // bulk_deal, block_deal, news, sector_news
            $table->string('category', 30)->default('general');
            $table->string('headline', 500);
            $table->text('detail')->nullable();
            $table->string('url', 1000)->nullable();
            $table->string('publisher', 120)->nullable();
            $table->date('event_date');
            $table->timestamp('published_at')->nullable();
            $table->smallInteger('sentiment')->nullable(); // -2 very negative .. +2 very positive
            $table->unsignedTinyInteger('importance')->default(2); // 1 minor .. 5 major
            $table->string('sentiment_reason', 255)->nullable();
            $table->string('classified_by', 10)->nullable(); // llm, rules
            $table->json('meta')->nullable();
            $table->string('external_id', 64);
            $table->timestamps();

            $table->unique(['source', 'external_id']);
            $table->index(['stock_id', 'event_date']);
            $table->index(['sector', 'event_date']);
        });

        // The latest computed 360 report for each stock.
        Schema::create('stock_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('score', 5, 2);
            $table->string('label', 20); // Strengthening, Neutral, Weakening
            $table->json('report');
            $table->timestamp('generated_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_insights');
        Schema::dropIfExists('stock_events');
    }
};
