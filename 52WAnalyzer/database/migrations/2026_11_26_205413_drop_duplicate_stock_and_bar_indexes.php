<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * stocks.symbol and ohlcv_bars(stock_id, bar_date) each had a plain index next to a unique index on
 * the same columns. The unique index already serves every lookup, so the copies only cost disk space
 * and slow down the daily imports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stocks', function (Blueprint $table): void {
            $table->dropIndex(['symbol']);
        });

        Schema::table('ohlcv_bars', function (Blueprint $table): void {
            $table->dropIndex(['stock_id', 'bar_date']);
        });
    }

    public function down(): void
    {
        Schema::table('stocks', function (Blueprint $table): void {
            $table->index('symbol');
        });

        Schema::table('ohlcv_bars', function (Blueprint $table): void {
            $table->index(['stock_id', 'bar_date']);
        });
    }
};
