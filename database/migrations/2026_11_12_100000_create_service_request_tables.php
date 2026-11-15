<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Service requests (REQ01–REQ03, JRN02, docs/01 §4 Requests). A customer asks one
 * provider for a service; the provider accepts or declines, starts and finishes the
 * work, and the customer confirms. A request is not a payment: the budget is only a
 * guide (JRN02), and paying for services goes through quotes and orders later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // What people quote to support: RQ-7K3F9Q2A.
            $table->string('number', 12)->unique();
            // The sending device's ID for this request: a replay from the offline queue returns the same request.
            $table->string('client_id', 64)->nullable();
            $table->foreignUlid('customer_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('provider_id')->constrained('users')->restrictOnDelete();
            // Where the customer started: one of the provider's services, or their provider page.
            $table->foreignUlid('listing_id')->nullable()->constrained('listings')->restrictOnDelete();
            $table->foreignUlid('profile_id')->nullable()->constrained('profiles')->restrictOnDelete();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('title', 120);
            $table->text('description');
            $table->date('preferred_date')->nullable();
            // morning | afternoon | evening | any
            $table->string('preferred_time', 10)->nullable();
            // A guide for the provider, never a binding price (JRN02).
            $table->unsignedBigInteger('budget_min_kobo')->nullable();
            $table->unsignedBigInteger('budget_max_kobo')->nullable();
            $table->char('currency', 3)->default('NGN');
            // Snapshotted when the customer accepts a specific quote version (ORD05).
            $table->ulid('accepted_quote_id')->nullable();
            $table->unsignedBigInteger('agreed_amount_kobo')->nullable();
            $table->text('agreed_scope')->nullable();
            $table->timestamp('quote_accepted_at')->nullable();
            // held | submitted | accepted | declined | in_progress | completion_submitted | completed | cancelled | rejected
            $table->string('status', 30)->default('submitted');
            // Why ContentGuard held it for a moderator (SAF05), or why a moderator refused it.
            $table->json('moderation_flags')->nullable();
            $table->string('rejection_reason', 300)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            // When the customer made it on their device, which can be long before it reached us (REQ03).
            $table->timestamp('client_created_at')->nullable();
            // When the server received it.
            $table->timestamp('submitted_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'client_id']);
            $table->index(['customer_id', 'created_at']);
            $table->index(['provider_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        // Versioned provider quotes on a service request (ORD05). Each version is immutable once sent;
        // revising creates v2, v3… and marks the previous sent version `superseded`.
        Schema::create('quotes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_request_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('provider_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('amount_kobo');
            $table->char('currency', 3)->default('NGN');
            $table->text('scope');
            $table->unsignedSmallInteger('estimated_days')->nullable();
            // sent | superseded | accepted | rejected
            $table->string('status', 20)->default('sent');
            $table->string('rejection_note', 300)->nullable();
            $table->timestamp('sent_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->unique(['service_request_id', 'version']);
            $table->index(['service_request_id', 'status']);
        });

        // Append-only history of every status change (PRD §5).
        Schema::create('service_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('service_request_id')->constrained()->restrictOnDelete();
            $table->string('from_state', 30)->nullable();
            $table->string('to_state', 30);
            // customer | provider | admin | system
            $table->string('actor_type', 10);
            $table->string('actor_id', 26)->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['service_request_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_request_events');
        Schema::dropIfExists('quotes');
        Schema::dropIfExists('service_requests');
    }
};
