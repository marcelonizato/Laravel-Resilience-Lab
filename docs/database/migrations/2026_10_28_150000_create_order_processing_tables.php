<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the order, payment, shipment, outbox, and idempotency tables.
     */
    public function up(): void
    {
        Schema::create('shipping_quotes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('city');
            $table->string('country_code', 2);
            $table->unsignedInteger('amount_cents');
            $table->string('currency', 3);
            $table->string('provider_reference');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 32);
            $table->string('currency', 3);
            $table->unsignedInteger('subtotal_cents');
            $table->unsignedInteger('shipping_cents');
            $table->unsignedInteger('total_cents');
            $table->uuid('shipping_quote_id')->nullable();
            $table->string('destination_city')->nullable();
            $table->string('destination_country_code', 2)->nullable();
            $table->uuid('correlation_id');
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
            $table->foreign('shipping_quote_id')->references('id')->on('shipping_quotes')->nullOnDelete();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('product_name');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('unit_price_cents');
            $table->string('currency', 3);
            $table->unsignedInteger('line_total_cents');
            $table->timestamps();
            $table->unique(['order_id', 'product_id']);
        });

        Schema::create('payment_operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('idempotency_key')->unique();
            $table->string('state', 32);
            $table->unsignedInteger('amount_cents');
            $table->string('currency', 3);
            $table->string('provider_reference')->nullable()->unique();
            $table->timestamp('reconciliation_deadline')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamps();
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('idempotency_key')->unique();
            $table->string('state', 32);
            $table->string('destination_city');
            $table->string('destination_country_code', 2);
            $table->string('external_reference')->nullable()->unique();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('idempotency_key')->unique();
            $table->string('state', 32);
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamps();
        });

        Schema::create('idempotency_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope');
            $table->string('idempotency_key');
            $table->char('payload_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'scope', 'idempotency_key']);
        });

        Schema::create('outbox_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->unsignedSmallInteger('version')->default(1);
            $table->json('payload');
            $table->string('state', 32);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->string('lease_owner')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['state', 'available_at']);
        });

        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('order_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->string('message');
            $table->string('from_state')->nullable();
            $table->string('to_state')->nullable();
            $table->uuid('correlation_id');
            $table->json('context')->nullable();
            $table->timestamp('created_at');
            $table->index(['order_id', 'created_at']);
        });

        Schema::create('integration_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('provider');
            $table->string('operation');
            $table->uuid('order_id')->nullable();
            $table->uuid('operation_id')->nullable();
            $table->uuid('correlation_id')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->string('outcome', 32);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->timestamp('created_at');
            $table->index('created_at');
            $table->index('order_id');
        });

        DB::statement("alter table shipping_quotes add constraint shipping_quotes_currency_iso_code check (currency ~ '^[A-Z]{3}$')");
        DB::statement('alter table shipping_quotes add constraint shipping_quotes_amount_non_negative check (amount_cents >= 0)');
        DB::statement("alter table shipping_quotes add constraint shipping_quotes_country_code check (country_code ~ '^[A-Z]{2}$')");

        DB::statement("alter table orders add constraint orders_status check (status in ('draft', 'placed'))");
        DB::statement("alter table orders add constraint orders_currency_iso_code check (currency ~ '^[A-Z]{3}$')");
        DB::statement('alter table orders add constraint orders_total_matches_parts check (total_cents = subtotal_cents + shipping_cents)');

        DB::statement('alter table order_items add constraint order_items_quantity_positive check (quantity >= 1)');
        DB::statement('alter table order_items add constraint order_items_line_total check (line_total_cents = unit_price_cents * quantity)');
        DB::statement("alter table order_items add constraint order_items_currency_iso_code check (currency ~ '^[A-Z]{3}$')");

        DB::statement("alter table payment_operations add constraint payment_operations_state check (state in ('pending', 'processing', 'unknown', 'succeeded', 'failed', 'needs_review'))");
        DB::statement("alter table payment_operations add constraint payment_operations_currency_iso_code check (currency ~ '^[A-Z]{3}$')");

        DB::statement("alter table shipments add constraint shipments_state check (state in ('pending', 'processing', 'created', 'failed', 'needs_review'))");
        DB::statement("alter table shipments add constraint shipments_country_code check (destination_country_code ~ '^[A-Z]{2}$')");

        DB::statement("alter table notifications add constraint notifications_state check (state in ('pending', 'processing', 'sent', 'failed'))");

        DB::statement("alter table outbox_messages add constraint outbox_messages_state check (state in ('pending', 'publishing', 'published', 'quarantined'))");

        DB::statement("alter table integration_attempts add constraint integration_attempts_outcome check (outcome in ('succeeded', 'failed', 'unknown', 'transient'))");
    }

    /**
     * Drop the order-processing tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('integration_attempts');
        Schema::dropIfExists('order_events');
        Schema::dropIfExists('outbox_messages');
        Schema::dropIfExists('idempotency_requests');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('payment_operations');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('shipping_quotes');
    }
};
