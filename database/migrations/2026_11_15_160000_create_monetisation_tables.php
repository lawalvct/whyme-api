<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_purchases', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 24)->unique();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('sku', 40)->index();
            $table->string('kind', 32)->index();
            $table->string('title', 160);
            $table->unsignedBigInteger('amount_kobo');
            $table->char('currency', 3)->default('NGN');
            $table->unsignedSmallInteger('term_days');
            $table->string('target_type', 32)->nullable();
            $table->char('target_id', 26)->nullable();
            $table->string('status', 32)->default('awaiting_payment')->index();
            $table->timestamp('paid_at')->nullable();
            $table->json('snapshot')->nullable();
            $table->uuid('client_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['user_id', 'client_id']);
            $table->index(['target_type', 'target_id']);
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('plan', 32);
            $table->string('status', 24)->default('active');
            $table->foreignUlid('billing_purchase_id')->nullable()->constrained('billing_purchases')->nullOnDelete();
            $table->unsignedSmallInteger('term_days')->default(30);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('expired_processed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'plan', 'status', 'ends_at']);
        });

        Schema::create('featured_placements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('listing_id')->constrained('listings')->cascadeOnDelete();
            $table->foreignUlid('billing_purchase_id')->nullable()->constrained('billing_purchases')->nullOnDelete();
            $table->unsignedSmallInteger('term_days');
            $table->string('status', 24)->default('pending_approval');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();

            $table->index(['listing_id', 'status', 'ends_at']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('listings', function (Blueprint $table) {
            $table->timestamp('featured_until')->nullable()->after('published_at');
            $table->index(['status', 'featured_until']);
        });

        Schema::table('vacancies', function (Blueprint $table) {
            $table->boolean('is_featured')->default(false)->after('application_method');
            $table->timestamp('featured_until')->nullable()->after('published_at');
            $table->index(['status', 'is_featured', 'featured_until']);
        });

        Schema::table('job_entitlements', function (Blueprint $table) {
            $table->foreignUlid('billing_purchase_id')
                ->nullable()
                ->after('vacancy_id')
                ->constrained('billing_purchases')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('job_entitlements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('billing_purchase_id');
        });

        Schema::table('vacancies', function (Blueprint $table) {
            $table->dropIndex(['status', 'is_featured', 'featured_until']);
            $table->dropColumn(['is_featured', 'featured_until']);
        });

        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['status', 'featured_until']);
            $table->dropColumn('featured_until');
        });

        Schema::dropIfExists('featured_placements');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('billing_purchases');
    }
};
