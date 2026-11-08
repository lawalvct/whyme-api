<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buyer–seller chat (COM*, docs/01 §7). A conversation is about one thing (a
 * listing or a business/provider page now; a request or order later) between
 * the person who asked and its owner. Messages are screened by ContentGuard:
 * clear contact details are refused, uncertain ones are held for a moderator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // Morph-map alias (listing, profile) and the ULID of what it's about.
            $table->string('subject_type', 40);
            $table->ulid('subject_id');
            $table->foreignUlid('buyer_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('seller_id')->constrained('users')->restrictOnDelete();
            $table->ulid('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            // Everything before these times has been read by that side.
            $table->timestamp('buyer_read_at')->nullable();
            $table->timestamp('seller_read_at')->nullable();
            // Closed by WHY ME staff: both sides still read it, nobody can send.
            $table->timestamp('closed_at')->nullable();
            $table->string('closed_reason', 300)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            // One conversation per person per thing: "Message seller" again reopens it.
            $table->unique(['subject_type', 'subject_id', 'buyer_id']);
            $table->index(['buyer_id', 'last_message_at']);
            $table->index(['seller_id', 'last_message_at']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('sender_id')->constrained('users')->restrictOnDelete();
            // The sending device's ID for this message: a resend returns the same message.
            $table->string('client_id', 64)->nullable();
            $table->text('body');
            // sent (both see it) | held (sender only, waiting for a moderator) | rejected (sender only)
            // | removed (taken down by staff: both see "removed by WHY ME", never the text)
            $table->string('status', 20)->default('sent');
            $table->json('moderation_reasons')->nullable();
            $table->string('rejection_reason', 300)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            // When the other side could first see it (sent: at once; held: when approved). Unread counts use it.
            $table->timestamp('delivered_at')->nullable();
            // Staff removal: the internal reason stays in the admin console and the audit log.
            $table->timestamp('removed_at')->nullable();
            $table->string('removed_reason', 300)->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->unique(['sender_id', 'client_id']);
            $table->index(['conversation_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
    }
};
