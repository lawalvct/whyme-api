<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Double-entry, append-only ledger (FIN02, docs/01 §8.5). Rows are never edited or
     * deleted; a correction is a new, reversing transaction.
     */
    public function up(): void
    {
        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('kind', 30);
            // Makes each posting happen once, e.g. collection:{payment intent id}.
            $table->string('key', 120)->unique();
            $table->ulid('order_id')->nullable()->index();
            $table->ulid('payment_intent_id')->nullable()->index();
            $table->string('memo', 255)->nullable();
            $table->timestamp('created_at');
        });

        // Debits are positive and credits negative, so every transaction's entries sum to zero.
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('ledger_transaction_id')->constrained()->restrictOnDelete();
            $table->string('account', 80);
            $table->ulid('order_id')->nullable();
            $table->bigInteger('amount_kobo');
            $table->char('currency', 3)->default('NGN');
            $table->timestamp('created_at');
            $table->index(['account', 'order_id']);
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('ledger_transactions');
    }
};
