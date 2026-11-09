<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Refunds through the gateway that collected the money (PAY08, DSP05, docs/01 §8.2).
     */
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            // Also our reference at the gateway: a retried request can never create a second refund.
            $table->ulid('id')->primary();
            $table->foreignUlid('payment_intent_id')->constrained()->restrictOnDelete();
            $table->string('payable_type', 20);
            $table->ulid('payable_id');
            $table->string('gateway', 20);
            // Taken off what WHY ME holds for the order.
            $table->unsignedBigInteger('amount_kobo');
            // Paystack's checkout fee on that part, which Paystack keeps: borne by the buyer, so the
            // buyer receives amount_kobo - fee_kobo (owner's decision, DEC09).
            $table->unsignedBigInteger('fee_kobo')->default(0);
            $table->char('currency', 3)->default('NGN');
            // requested | processing | needs_attention | succeeded | failed
            $table->string('state', 30)->default('requested');
            $table->string('reason', 500);
            // Shown to the buyer.
            $table->string('customer_note', 300)->nullable();
            $table->foreignId('approved_by')->constrained('admins')->restrictOnDelete();
            $table->string('gateway_refund_id', 64)->nullable();
            $table->string('gateway_status', 30)->nullable();
            $table->timestamp('expected_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->unsignedInteger('check_attempts')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['payable_type', 'payable_id']);
            $table->index(['state', 'next_check_at']);
        });

        Schema::create('refund_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('refund_id')->constrained()->restrictOnDelete();
            $table->string('from_state', 30)->nullable();
            $table->string('to_state', 30);
            // staff | gateway | webhook | reconcile
            $table->string('source', 20);
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['refund_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_events');
        Schema::dropIfExists('refunds');
    }
};
