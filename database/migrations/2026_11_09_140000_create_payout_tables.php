<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Seller bank accounts, releases and payouts (FIN03–FIN06, STA02–STA04, docs/01 §8.3, §8.6).
     */
    public function up(): void
    {
        // Where a seller's money goes (FIN04). The number is encrypted; screens show the last 4.
        Schema::create('payout_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained()->restrictOnDelete();
            $table->string('bank_code', 20);
            $table->string('bank_name', 120);
            $table->text('account_number');
            $table->char('account_last4', 4);
            // As the bank returned it through the gateway's account lookup.
            $table->string('account_name', 150);
            $table->timestamp('verified_at');
            // Each gateway's transfer recipient, created the first time a payout goes through it.
            $table->json('recipients')->nullable();
            // A changed account waits before the next payout (DEC15).
            $table->timestamp('payouts_allowed_from')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        // One payout per order (the seller's share). Its ID is the transfer reference, so a retry
        // can never pay twice (FIN05).
        Schema::create('payouts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('order_id')->constrained()->restrictOnDelete();
            // The order's ID while the payout is live, null once cancelled: one live payout per order.
            $table->ulid('active_order_id')->nullable()->unique();
            $table->foreignUlid('seller_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('payout_account_id')->constrained()->restrictOnDelete();
            // Bank name, last 4 and account name as they were when approved.
            $table->json('account_snapshot');
            $table->string('gateway', 20);
            $table->unsignedBigInteger('amount_kobo');
            $table->unsignedBigInteger('commission_kobo')->default(0);
            $table->char('currency', 3)->default('NGN');
            // requested | pending_approval | queued | processing | succeeded | failed | needs_funding | reversed | reconciliation_required | cancelled
            $table->string('state', 30);
            // The seller pressed "Request payout" after seeing the breakdown.
            $table->timestamp('requested_at')->nullable();
            // Staff who approved the release (null while only requested).
            $table->foreignId('approved_by')->nullable()->constrained('admins')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('second_approved_by')->nullable()->constrained('admins')->restrictOnDelete();
            $table->timestamp('second_approved_at')->nullable();
            $table->string('transfer_code', 64)->nullable();
            $table->string('gateway_status', 30)->nullable();
            $table->unsignedBigInteger('fees_kobo')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('check_attempts')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['seller_id', 'created_at']);
            $table->index(['state', 'next_check_at']);
        });

        Schema::create('payout_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('payout_id')->constrained()->restrictOnDelete();
            $table->string('from_state', 30)->nullable();
            $table->string('to_state', 30);
            // staff | worker | webhook | reconcile
            $table->string('source', 20);
            $table->string('actor_id', 26)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['payout_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_events');
        Schema::dropIfExists('payouts');
        Schema::dropIfExists('payout_accounts');
    }
};
