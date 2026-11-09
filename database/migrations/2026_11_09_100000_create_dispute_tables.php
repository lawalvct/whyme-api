<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Report a problem" on a paid order (DSP02–DSP04, PRD §5 "Dispute").
     */
    public function up(): void
    {
        Schema::create('disputes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('order_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('opened_by')->constrained('users')->restrictOnDelete();
            $table->string('category', 30);
            $table->text('description');
            // What the buyer says is affected (the order total unless they say less).
            $table->unsignedBigInteger('amount_kobo');
            $table->string('state', 30)->default('open');
            // The order's ID while the dispute is active, null once resolved or withdrawn: the unique
            // index allows one active dispute per order, even when two requests race (STA04).
            $table->ulid('active_order_id')->nullable()->unique();
            $table->foreignId('assigned_to')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('evidence_due_at')->nullable();
            // refund_full | refund_partial | release | rework | withdrawn
            $table->string('outcome', 30)->nullable();
            $table->unsignedBigInteger('refund_kobo')->nullable();
            // Shown to both sides with the outcome (DSP04: reasons, amounts, actor, timeline).
            $table->text('resolution_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['state', 'created_at']);
        });

        // What each side (and WHY ME staff) wrote, in order. Visible to both sides.
        Schema::create('dispute_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('dispute_id')->constrained()->restrictOnDelete();
            $table->string('author_type', 10);
            $table->string('author_id', 26)->nullable();
            $table->text('body');
            $table->timestamp('created_at');
            $table->index(['dispute_id', 'id']);
        });

        // Append-only state history (PRD §5).
        Schema::create('dispute_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('dispute_id')->constrained()->restrictOnDelete();
            $table->string('from_state', 30)->nullable();
            $table->string('to_state', 30);
            $table->string('actor_type', 10);
            $table->string('actor_id', 26)->nullable();
            $table->string('reason', 1000)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['dispute_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispute_events');
        Schema::dropIfExists('dispute_statements');
        Schema::dropIfExists('disputes');
    }
};
