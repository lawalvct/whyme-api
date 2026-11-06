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
        // Keyword search over public text only (docs/01 §10). Production MySQL runs
        // with innodb_ft_min_token_size=2; ListingSearch also copes with the default 3.
        Schema::table('listings', function (Blueprint $table) {
            $table->fullText('search_text');
            $table->index(['status', 'published_at']);
        });

        // Admin-managed word groups, e.g. ["ac", "air conditioner", "aircon"].
        Schema::create('search_synonyms', function (Blueprint $table) {
            $table->id();
            $table->json('terms');
            $table->string('note', 200)->nullable();
            $table->timestamps();
        });

        // What people searched for and didn't find, counted per normalised query.
        Schema::create('search_misses', function (Blueprint $table) {
            $table->id();
            $table->string('query', 100);
            $table->string('kind', 20)->default('any');
            $table->unsignedInteger('misses')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->unique(['query', 'kind']);
            $table->index('misses');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('search_misses');
        Schema::dropIfExists('search_synonyms');
        Schema::table('listings', function (Blueprint $table) {
            $table->dropFullText(['search_text']);
            $table->dropIndex(['status', 'published_at']);
        });
    }
};
