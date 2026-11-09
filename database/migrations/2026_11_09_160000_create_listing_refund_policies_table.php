<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a seller says about returns and refunds on a listing, checked by WHY ME staff
     * before buyers see it. Its own review, so it never holds the listing back.
     */
    public function up(): void
    {
        Schema::create('listing_refund_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('listing_id')->unique()->constrained()->restrictOnDelete();
            $table->boolean('accepts_returns');
            // How long after delivery the buyer can ask (when returns are accepted).
            $table->unsignedTinyInteger('return_days')->nullable();
            // The seller's conditions, e.g. "Unused, in the original box".
            $table->string('conditions', 500)->nullable();
            // pending | approved | rejected
            $table->string('state', 20)->default('pending');
            // Shown to the seller when staff reject it.
            $table->string('review_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_refund_policies');
    }
};
