<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI analyst's written judgement for a stock's research report (business and moat assessment,
 * industry context, management, growth drivers, risks, scenarios, verdict), with the model used
 * and any web sources it cited. Regenerated when it is more than a week old.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('research_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 100);
            $table->json('payload');
            $table->json('sources')->nullable();
            $table->timestamps();

            $table->index(['stock_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('research_analyses');
    }
};
