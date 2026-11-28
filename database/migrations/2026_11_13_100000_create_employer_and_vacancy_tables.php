<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employer_profiles')) {
            Schema::create('employer_profiles', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
                $table->string('company_name', 120);
                $table->string('slug', 120)->unique();
                $table->foreignId('location_id')->constrained('locations');
                $table->text('about')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vacancies')) {
            Schema::create('vacancies', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->uuid('client_id')->nullable();
                $table->foreignUlid('employer_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('category_id')->constrained('categories');
                $table->foreignId('location_id')->constrained('locations');
                $table->string('title', 140);
                $table->string('slug', 120)->unique();
                $table->string('company_name', 120);
                $table->string('employment_type', 30);
                $table->text('description');
                $table->text('requirements')->nullable();
                $table->string('experience', 160)->nullable();
                $table->unsignedBigInteger('salary_min_kobo')->nullable();
                $table->unsignedBigInteger('salary_max_kobo')->nullable();
                $table->char('currency', 3)->default('NGN');
                $table->timestamp('deadline_at');
                $table->string('application_method', 20)->default('in_app');
                $table->string('status', 24)->default('draft');
                $table->string('status_reason', 500)->nullable();
                $table->json('moderation_flags')->nullable();
                $table->text('search_text')->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('published_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['employer_id', 'client_id']);
                $table->index(['status', 'published_at']);
                $table->index(['employer_id', 'status']);
                $table->index(['category_id', 'status']);
                $table->index(['location_id', 'status']);
                $table->fullText('search_text');
            });
        }

        Schema::dropIfExists('job_entitlements');
        Schema::create('job_entitlements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('employer_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->foreignUlid('vacancy_id')->nullable()->constrained('vacancies')->nullOnDelete();
            $table->unsignedSmallInteger('term_days')->default(30);
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->char('free_first_employer_id', 26)->nullable()->storedAs("IF(kind = 'free_first', employer_id, NULL)");
            $table->timestamps();

            $table->unique('free_first_employer_id');
            $table->index(['employer_id', 'kind']);
            $table->index('vacancy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_entitlements');
        Schema::dropIfExists('vacancies');
        Schema::dropIfExists('employer_profiles');
    }
};
