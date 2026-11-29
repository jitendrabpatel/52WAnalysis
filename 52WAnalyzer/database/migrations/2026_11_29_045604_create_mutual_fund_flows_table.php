<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per scheme and stock for each month: what the scheme actually did since the month before
 * (opened, added, trimmed, exited or held), measured in shares adjusted for bonuses and splits.
 * Rebuilt from mutual_fund_holdings after every import, so every signal reads from here quickly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mutual_fund_flows', function (Blueprint $table) {
            $table->id();
            $table->date('holding_month');
            $table->date('previous_month');
            $table->string('scheme_name');
            $table->unsignedInteger('scheme_code')->nullable();
            $table->string('amc', 150)->nullable();
            $table->string('category', 100);
            $table->boolean('is_passive')->default(false);
            $table->string('stock_key');
            $table->foreignId('stock_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stock_name');
            $table->unsignedBigInteger('previous_shares')->default(0);
            $table->unsignedBigInteger('shares')->default(0);
            $table->decimal('split_factor', 10, 4)->default(1);
            $table->bigInteger('share_change')->default(0);
            $table->decimal('change_pct', 12, 2)->nullable();
            $table->string('action', 8);
            $table->decimal('weight_pct', 12, 4)->default(0);
            $table->decimal('previous_weight_pct', 12, 4)->default(0);
            $table->decimal('value_cr', 16, 2)->default(0);
            $table->decimal('flow_value_cr', 16, 2)->default(0);

            $table->unique(['holding_month', 'scheme_name', 'stock_key'], 'mf_flows_month_scheme_stock_unique');
            $table->index(['holding_month', 'is_passive', 'category'], 'mf_flows_month_passive_category_index');
            $table->index(['holding_month', 'stock_key'], 'mf_flows_month_stock_index');
            $table->index(['amc', 'holding_month'], 'mf_flows_amc_month_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mutual_fund_flows');
    }
};
