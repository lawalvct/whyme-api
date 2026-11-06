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
        // Every user file starts here, in private quarantine (OFF05, SAF03).
        Schema::create('uploads', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_id')->constrained('users')->restrictOnDelete();
            $table->string('client_id', 64)->nullable();
            $table->string('purpose', 30);
            $table->string('status', 20)->default('processing');
            $table->string('mime', 100);
            $table->unsignedInteger('size_bytes');
            $table->char('checksum', 64);
            $table->string('original_path')->nullable();
            $table->json('variants')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('rejection_reason', 100)->nullable();
            // Set when a moderator approves the listing (or, later, the profile or
            // message) showing it. Without OCR, photos can't be trusted unseen (SAF04).
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('attached_at')->nullable();
            $table->timestamps();
            $table->unique(['owner_id', 'client_id']);
            $table->index(['owner_id', 'purpose', 'status']);
            $table->index(['attached_at', 'created_at']);
        });

        // A photo belongs to one listing; its order is the gallery order.
        Schema::create('listing_media', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('listing_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('upload_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();
            $table->index(['listing_id', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('listing_media');
        Schema::dropIfExists('uploads');
    }
};
