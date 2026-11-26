<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_id', 64)->nullable()->unique();
            $table->timestamp('phone_verified_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
        });

        // Short-lived one-time codes. Only a keyed hash of the code is stored.
        Schema::create('login_codes', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 10); // email, sms
            $table->string('destination', 190);
            $table->string('purpose', 20); // login, register, verify_phone
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['channel', 'destination', 'purpose']);
        });

        // Audit trail of sign-ins, shown to the user as "recent activity".
        Schema::create('login_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('method', 20); // password, email_code, sms_code, google, passkey
            $table->boolean('successful')->default(true);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_events');
        Schema::dropIfExists('login_codes');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['google_id', 'phone_verified_at', 'last_login_at']);
        });
    }
};
