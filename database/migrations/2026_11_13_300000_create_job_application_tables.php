<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 20)->unique();
            $table->string('client_id', 64)->nullable();
            $table->foreignUlid('vacancy_id')->constrained('vacancies')->cascadeOnDelete();
            $table->foreignUlid('employer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('applicant_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('cv_id')->nullable()->constrained('cvs')->nullOnDelete();
            $table->text('cover_note')->nullable();
            $table->string('status', 24)->default('applied');
            $table->json('moderation_flags')->nullable();
            $table->string('status_note', 500)->nullable();
            $table->json('profile_snapshot')->nullable();
            $table->json('cv_snapshot');
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('client_created_at')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('shortlisted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->unique(['vacancy_id', 'applicant_id']);
            $table->unique(['applicant_id', 'client_id']);
            $table->index(['employer_id', 'status']);
            $table->index(['vacancy_id', 'status']);
        });

        Schema::create('application_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('application_id')->constrained('applications')->cascadeOnDelete();
            $table->string('from_state', 24)->nullable();
            $table->string('to_state', 24);
            $table->string('actor_type', 16);
            $table->string('actor_id', 26)->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at');

            $table->index(['application_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_events');
        Schema::dropIfExists('applications');
    }
};
