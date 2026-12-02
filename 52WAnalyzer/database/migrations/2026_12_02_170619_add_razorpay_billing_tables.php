<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pay-per-period subscriptions through a payment gateway (Razorpay first):
 * - payments gain exact amounts in paise, the period bought, the invoice number and how it was confirmed;
 * - webhook_events keeps every gateway notification once, so a repeated one is never processed twice;
 * - subscription_events is the history of each user's plan changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('base_paise')->default(0)->after('amount');
            $table->unsignedBigInteger('gst_paise')->default(0)->after('base_paise');
            $table->unsignedBigInteger('total_paise')->default(0)->after('gst_paise');
            $table->string('invoice_number', 20)->nullable()->unique()->after('status');
            $table->timestamp('period_starts_at')->nullable()->after('invoice_number');
            $table->timestamp('period_ends_at')->nullable()->after('period_starts_at');
            $table->timestamp('paid_at')->nullable()->after('period_ends_at');
            $table->string('verified_via', 20)->nullable()->after('paid_at');
            $table->string('failure_reason', 255)->nullable()->after('verified_via');
            $table->unique(['gateway', 'gateway_order_id']);
            $table->unique(['gateway', 'gateway_payment_id']);
        });

        DB::table('payments')->update(['total_paise' => DB::raw('ROUND(amount * 100)')]);

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 30);
            $table->string('event_id', 100);
            $table->string('event_type', 60);
            $table->char('payload_hash', 64);
            $table->json('payload');
            $table->string('status', 20)->default('received');
            $table->string('error', 255)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['gateway', 'event_id']);
        });

        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('action', 30);
            $table->string('plan_tier', 20)->nullable();
            $table->string('billing_cycle', 20)->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('webhook_events');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['gateway', 'gateway_order_id']);
            $table->dropUnique(['gateway', 'gateway_payment_id']);
            $table->dropUnique(['invoice_number']);
            $table->dropColumn(['base_paise', 'gst_paise', 'total_paise', 'invoice_number', 'period_starts_at', 'period_ends_at', 'paid_at', 'verified_via', 'failure_reason']);
        });
    }
};
