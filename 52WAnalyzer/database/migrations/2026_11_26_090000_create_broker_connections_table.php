<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per user per linked broker account. The broker access token is
     * stored encrypted (see the model's "encrypted" cast) and never exposed.
     */
    public function up(): void
    {
        Schema::create('broker_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('broker_user_id', 60);
            $table->string('broker_user_name', 120)->nullable();
            $table->string('broker_email', 190)->nullable();
            $table->text('access_token');
            $table->timestamp('token_expires_at')->nullable();
            $table->string('status', 20)->default('connected'); // connected, expired, error
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->foreignId('portfolio_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'provider', 'broker_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broker_connections');
    }
};
