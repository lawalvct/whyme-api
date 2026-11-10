<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Business (vendor) and service provider profiles (LST03, LST04): one table
     * with a `kind`, like listings, because they share the lifecycle, moderation,
     * images and search. One of each kind per user.
     */
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('display_name', 120);
            // The public address, /p/{slug}, made from the name (unique; old ones redirect).
            $table->string('slug', 100)->unique();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->text('about')->nullable();
            // Business: {"mon": [{"open": "08:00", "close": "18:00"}], "sun": []}
            $table->json('opening_hours')->nullable();
            // Provider: areas served, experience and indicative rates (quotes set the price).
            $table->json('service_area_ids')->nullable();
            $table->unsignedTinyInteger('years_experience')->nullable();
            $table->string('rate_note', 200)->nullable();
            $table->string('availability_note', 200)->nullable();
            $table->string('status', 20)->default('draft');
            $table->json('moderation_flags')->nullable();
            $table->string('status_reason', 500)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->text('search_text')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'kind']);
            $table->index(['kind', 'status', 'category_id']);
            $table->index(['status', 'location_id']);
            $table->index(['status', 'published_at']);
            $table->fullText('search_text');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
