<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable notifications (NOT01, NOT02, AT52): one row per person per event. The event key is
 * unique per person, so a replayed action never notifies twice; the in-app inbox is the record,
 * and texts (and later push) are best-effort copies of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            // e.g. "order_event:01J…:order_paid_seller" or "order:01J…:confirm_reminder:1763380800".
            $table->string('event_key', 160);
            $table->string('type', 60);
            $table->string('category', 20);
            // Approved, non-sensitive values only (order number, listing title, amount): never message
            // text, CVs, IDs or bank details (SAF06). Text is written from these in the reader's language.
            $table->json('params')->nullable();
            // Where the website and apps open it, e.g. /orders/{id}.
            $table->string('link', 255)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('sms_sent_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['user_id', 'event_key']);
            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'read_at']);
        });

        // Optional categories a person can turn off. Money and security notices are always on.
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->foreignUlid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->boolean('requests')->default(true);
            $table->boolean('jobs')->default(true);
            $table->boolean('listings')->default(true);
            $table->boolean('plans')->default(true);
            // Texts for the few essential notices, when WHY ME has texts switched on.
            $table->boolean('sms')->default(true);
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('user_notifications');
    }
};
