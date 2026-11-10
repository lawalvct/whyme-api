<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Slugs a listing or seller page used before its title changed, so links people
     * shared keep working: /listings/{old-slug} redirects to the current one. An old
     * slug stays reserved for its record and is never given to another.
     */
    public function up(): void
    {
        Schema::create('old_slugs', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20); // listing | profile
            $table->string('slug', 100);
            $table->ulid('target_id');
            $table->timestamp('created_at')->nullable();
            $table->unique(['type', 'slug']);
            $table->index('target_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('old_slugs');
    }
};
