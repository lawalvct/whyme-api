<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Products and services share one table: same lifecycle, caps, moderation and search (LST05, LST06).
        Schema::create('listings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('client_id', 64)->nullable();
            $table->foreignUlid('seller_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 10);
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('title', 120);
            // The public address, /listings/{slug}, made from the title (unique; old ones redirect).
            $table->string('slug', 100)->unique();
            $table->text('description');
            // Product: the price. Service: an indicative "from" price; the quote sets the real charge (LST05).
            $table->unsignedBigInteger('price_kobo')->nullable();
            $table->char('currency', 3)->default('NGN');
            $table->unsignedInteger('quantity')->nullable();
            $table->json('fulfilment')->nullable();
            $table->json('service_area_ids')->nullable();
            $table->string('availability_note', 200)->nullable();
            $table->string('status', 20)->default('draft');
            $table->json('moderation_flags')->nullable();
            $table->string('status_reason', 500)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->text('search_text')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['seller_id', 'client_id']);
            $table->index(['seller_id', 'kind', 'status']);
            $table->index(['kind', 'status', 'category_id']);
            $table->index(['status', 'location_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('listings');
    }
};
