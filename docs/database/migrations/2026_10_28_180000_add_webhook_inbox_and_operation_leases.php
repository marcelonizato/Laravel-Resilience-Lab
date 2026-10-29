<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the webhook inbox, outbox consumption, and recoverable operation leases.
     */
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider');
            $table->string('external_id');
            $table->string('event_type');
            $table->unsignedInteger('event_version');
            $table->json('payload');
            $table->string('signature_timestamp');
            $table->timestamp('received_at');
            $table->string('state', 32);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->string('lease_owner')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'external_id']);
            $table->index(['state', 'available_at']);
        });

        Schema::create('outbox_consumptions', function (Blueprint $table) {
            $table->uuid('outbox_message_id')->primary();
            $table->timestamp('consumed_at');
            $table->foreign('outbox_message_id')->references('id')->on('outbox_messages')->cascadeOnDelete();
        });

        Schema::table('payment_operations', function (Blueprint $table) {
            $table->unsignedInteger('event_version')->default(0);
            $table->string('lease_owner')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->string('lease_owner')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->string('lease_owner')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
        });

        DB::statement("alter table webhook_events add constraint webhook_events_state check (state in ('pending', 'processing', 'processed', 'quarantined'))");
        DB::statement('alter table webhook_events add constraint webhook_events_version_positive check (event_version >= 1)');
    }

    /**
     * Remove the inbox, consumption records, and operation leases.
     */
    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn(['lease_owner', 'lease_expires_at']);
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn(['lease_owner', 'lease_expires_at']);
        });

        Schema::table('payment_operations', function (Blueprint $table) {
            $table->dropColumn(['event_version', 'lease_owner', 'lease_expires_at']);
        });

        Schema::dropIfExists('outbox_consumptions');
        Schema::dropIfExists('webhook_events');
    }
};
