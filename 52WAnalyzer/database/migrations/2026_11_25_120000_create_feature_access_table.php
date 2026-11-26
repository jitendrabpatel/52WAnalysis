<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin-managed overrides of the default feature access rules.
     * category '*' is the feature's master switch (a row with enabled = false puts it on hold).
     */
    public function up(): void
    {
        Schema::create('feature_access', function (Blueprint $table) {
            $table->id();
            $table->string('feature', 64);
            $table->string('category', 20);
            $table->boolean('enabled');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['feature', 'category']);
        });

        // Carry over the current decision: both simulation modules start on hold.
        foreach (['strategy_simulator', 'simulation_lab'] as $feature) {
            DB::table('feature_access')->insert([
                'feature' => $feature,
                'category' => '*',
                'enabled' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_access');
    }
};
