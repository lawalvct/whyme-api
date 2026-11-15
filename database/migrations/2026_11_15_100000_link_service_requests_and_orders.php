<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links accepted service request quotes to protected orders (ORD05, JRN02).
 *
 * When a customer accepts a provider's quote (or pays for an agreed service request),
 * an Order (`kind = service`) is created with a snapshot of the agreed amount and scope,
 * so the customer pays into WHY ME protection and the money stays held until the
 * customer confirms completion and staff approve release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignUlid('service_request_id')
                ->nullable()
                ->after('listing_id')
                ->constrained('service_requests')
                ->restrictOnDelete();
            $table->foreignUlid('quote_id')
                ->nullable()
                ->after('service_request_id')
                ->constrained('quotes')
                ->restrictOnDelete();
            $table->index('service_request_id');
        });

        Schema::table('service_requests', function (Blueprint $table) {
            $table->foreignUlid('order_id')
                ->nullable()
                ->after('accepted_quote_id')
                ->constrained('orders')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('service_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['service_request_id']);
            $table->dropConstrainedForeignId('quote_id');
            $table->dropConstrainedForeignId('service_request_id');
        });
    }
};
