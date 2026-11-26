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
        Schema::create('mutual_fund_holdings', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('scheme_code')->nullable();
            $table->string('scheme_name');
            $table->string('category', 100);
            $table->string('amc', 150)->nullable();
            $table->string('fincode', 30)->nullable();
            $table->foreignId('stock_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stock_key');
            $table->string('stock_name');
            $table->string('month_label', 20);
            $table->date('holding_month');
            $table->unsignedBigInteger('shares')->default(0);
            $table->decimal('weight_pct', 12, 4)->default(0);
            $table->decimal('value_cr', 16, 2)->default(0);
            $table->timestamps();

            $table->unique(
                ['scheme_name', 'stock_key', 'holding_month'],
                'mf_holdings_scheme_stock_month_unique'
            );
            $table->index(['holding_month', 'category']);
            $table->index(['stock_id', 'holding_month']);
            $table->index('stock_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mutual_fund_holdings');
    }
};
