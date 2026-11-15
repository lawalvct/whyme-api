<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Protected orders (ORD01–ORD08, PRD §5, docs/01 §8.4). Fulfilment and funds have
     * separate state columns; the payment's own state lives on payment_intents.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // What people quote to support: WM-7K3F9Q2A.
            $table->string('number', 12)->unique();
            $table->string('client_id', 64)->nullable();
            $table->foreignUlid('buyer_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('seller_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('listing_id')->nullable()->constrained('listings')->restrictOnDelete();
            $table->string('kind', 10);
            // Snapshot at purchase (ORD01): later listing edits don't change the agreement.
            $table->string('title', 120);
            $table->json('snapshot');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price_kobo');
            $table->unsignedBigInteger('subtotal_kobo');
            $table->unsignedBigInteger('delivery_fee_kobo')->default(0);
            $table->unsignedBigInteger('buyer_fee_kobo')->default(0);
            $table->unsignedBigInteger('total_kobo');
            // Commission and fees stay 0 until the owner sets them (MON07, DEC09).
            $table->unsignedBigInteger('commission_kobo')->default(0);
            $table->char('currency', 3)->default('NGN');
            $table->string('fulfilment_method', 10);
            $table->foreignId('delivery_location_id')->nullable()->constrained('locations')->restrictOnDelete();
            // Address and instructions, encrypted: only the buyer and seller see them (ORD03).
            $table->text('delivery_details')->nullable();
            $table->foreignId('terms_version_id')->constrained('terms_versions')->restrictOnDelete();
            $table->string('fulfilment_state', 30)->default('awaiting_payment');
            $table->string('funds_state', 30)->default('awaiting_collection');
            // Set when staff must look: stock_short, paid_after_cancel, duplicate_payment.
            $table->string('attention', 40)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            // The seller said it was delivered: the buyer should confirm or report a problem by then (DEC07).
            $table->timestamp('confirm_due_at')->nullable();
            $table->timestamps();
            $table->unique(['buyer_id', 'client_id']);
            $table->index(['buyer_id', 'created_at']);
            $table->index(['seller_id', 'fulfilment_state']);
            $table->index('attention');
            $table->index('confirm_due_at');
        });

        // Append-only history of every state change (PRD §5, ORD06).
        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->constrained()->restrictOnDelete();
            $table->string('domain', 20);
            $table->string('from_state', 30)->nullable();
            $table->string('to_state', 30);
            $table->string('actor_type', 10);
            $table->string('actor_id', 26)->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_events');
        Schema::dropIfExists('orders');
    }
};
