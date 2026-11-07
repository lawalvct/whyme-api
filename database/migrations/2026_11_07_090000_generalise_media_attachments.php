<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Listing photos become one case of "uploads attached to something", so
     * profiles (and later jobs and chat) use the same gallery rules.
     */
    public function up(): void
    {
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

        DB::table('media_attachments')->insertUsing(
            ['attachable_type', 'attachable_id', 'collection', 'upload_id', 'position', 'created_at', 'updated_at'],
            DB::table('listing_media')->selectRaw("'listing', listing_id, 'photos', upload_id, position, created_at, updated_at"),
        );

        Schema::drop('listing_media');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('listing_media', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('listing_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('upload_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();
            $table->index(['listing_id', 'position']);
        });

        DB::table('listing_media')->insertUsing(
            ['listing_id', 'upload_id', 'position', 'created_at', 'updated_at'],
            DB::table('media_attachments')->where('attachable_type', 'listing')->where('collection', 'photos')
                ->select(['attachable_id', 'upload_id', 'position', 'created_at', 'updated_at']),
        );

        Schema::drop('media_attachments');
    }
};
