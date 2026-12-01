<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company analysis reports a user has opened in a month, counted against their plan's monthly
 * allowance (config/plans.php). Opening the same stock again in the same month is free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_unlocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7);
            $table->timestamp('created_at')->nullable();
            $table->unique(['user_id', 'stock_id', 'month']);
            $table->index(['user_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_unlocks');
    }
};
