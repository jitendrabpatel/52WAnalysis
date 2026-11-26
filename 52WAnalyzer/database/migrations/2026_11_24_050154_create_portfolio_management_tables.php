<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('portfolios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('portfolio_type', 20)->default('MIXED');
            $table->string('currency', 3)->default('INR');
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('portfolio_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_id')->nullable()->constrained()->nullOnDelete();
            $table->string('asset_type', 20);
            $table->string('transaction_type', 20);
            $table->string('instrument_key', 150);
            $table->string('instrument_name', 255);
            $table->string('symbol', 30)->nullable();
            $table->unsignedInteger('scheme_code')->nullable();
            $table->date('transaction_date');
            $table->decimal('quantity', 20, 6)->nullable();
            $table->decimal('unit_price', 20, 6)->nullable();
            $table->decimal('amount', 20, 2)->nullable();
            $table->decimal('fees', 16, 2)->default(0);
            $table->string('external_id', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['portfolio_id', 'external_id']);
            $table->index(['portfolio_id', 'instrument_key', 'transaction_date', 'id'], 'portfolio_ledger_lookup');
        });

        Schema::create('portfolio_asset_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('asset_type', 20);
            $table->string('instrument_key', 150);
            $table->string('instrument_name', 255);
            $table->decimal('price', 20, 6);
            $table->date('price_date');
            $table->timestamps();

            $table->unique(['user_id', 'asset_type', 'instrument_key'], 'portfolio_price_user_asset_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('portfolio_asset_prices');
        Schema::dropIfExists('portfolio_transactions');
        Schema::dropIfExists('portfolios');
    }
};
