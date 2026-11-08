<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Collections through a gateway (PAY01, PAY04–PAY07, docs/01 §8.2, §8.4).
     */
    public function up(): void
    {
        // One attempt to collect money. Its ID is the reference the gateway sees.
        Schema::create('payment_intents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // What is being paid for: 'order' today; Pro plans and featured placements later.
            $table->string('payable_type', 20);
            $table->ulid('payable_id');
            $table->foreignUlid('payer_id')->constrained('users')->restrictOnDelete();
            $table->string('gateway', 20);
            $table->unsignedBigInteger('amount_kobo');
            $table->char('currency', 3)->default('NGN');
            $table->string('state', 30)->default('created');
            $table->text('checkout_url')->nullable();
            $table->string('access_code', 100)->nullable();
            // What the gateway reported once verified.
            $table->string('gateway_transaction_id', 64)->nullable();
            $table->string('channel', 30)->nullable();
            $table->unsignedBigInteger('paid_amount_kobo')->nullable();
            $table->unsignedBigInteger('fees_kobo')->nullable();
            $table->string('gateway_response', 255)->nullable();
            // Reconciliation (PAY07): how often and when it was checked, and when to check next.
            $table->unsignedInteger('check_attempts')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('succeeded_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['payable_type', 'payable_id']);
            $table->index(['state', 'next_check_at']);
        });

        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('payment_intent_id')->constrained()->restrictOnDelete();
            $table->string('from_state', 30)->nullable();
            $table->string('to_state', 30);
            // checkout | return | webhook | reconcile
            $table->string('source', 20);
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['payment_intent_id', 'id']);
        });

        // Every webhook as received, once (AT28): a replay finds its key and does nothing.
        Schema::create('provider_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 20);
            $table->string('event_key', 150);
            $table->string('type', 60);
            $table->string('reference', 64)->nullable();
            $table->json('payload');
            $table->string('outcome', 60)->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->unique(['gateway', 'event_key']);
            $table->index('reference');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_events');
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('payment_intents');
    }
};
