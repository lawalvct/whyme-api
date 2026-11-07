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

        // Uploads attached to something (a listing's photos, a profile's logo and
        // photos; later jobs and chat), so every gallery follows the same rules.
        // `attachable_type` is a morph-map alias (listing, profile); the order of
        // `position` is the gallery order.
        Schema::create('media_attachments', function (Blueprint $table) {
            $table->id();
            $table->string('attachable_type', 40);
            $table->ulid('attachable_id');
            // e.g. photos, logo. An upload belongs to one place only.
            $table->string('collection', 30)->default('photos');
            $table->foreignUlid('upload_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();
            $table->index(['attachable_type', 'attachable_id', 'collection', 'position'], 'media_attachments_owner_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('media_attachments');
        Schema::dropIfExists('uploads');
    }
};
