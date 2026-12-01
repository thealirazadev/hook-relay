<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the queries the relay runs most, which until now fell back to
 * full scans plus a temporary sort:
 *
 * - webhook_events(received_at): the events browse screen and the dashboard sort
 *   every source by received_at, and retention pruning filters on it.
 * - deliveries(webhook_event_id, status): an event's deliveries (event detail,
 *   the prune NOT EXISTS check, and the cascade when pruning). MySQL creates an
 *   implicit index for the foreign key, SQLite does not, so on SQLite every
 *   lookup and every cascaded delete scanned the whole table.
 * - deliveries(status, updated_at) and deliveries(updated_at): the DLQ and the
 *   deliveries browse screen, filtered by status or not, newest first. The
 *   composite supersedes the old single-column status index.
 * - delivery_attempts(delivery_id, attempt_number): the attempt history on the
 *   delivery detail page, and the cascade from deliveries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->index('received_at');
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->index(['webhook_event_id', 'status']);
            $table->index(['status', 'updated_at']);
            $table->index('updated_at');
            $table->dropIndex(['status']);
        });

        Schema::table('delivery_attempts', function (Blueprint $table) {
            $table->index(['delivery_id', 'attempt_number']);
        });
    }

    public function down(): void
    {
        Schema::table('delivery_attempts', function (Blueprint $table) {
            $table->dropIndex(['delivery_id', 'attempt_number']);
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->index('status');
            $table->dropIndex(['updated_at']);
            $table->dropIndex(['status', 'updated_at']);
            $table->dropIndex(['webhook_event_id', 'status']);
        });

        Schema::table('webhook_events', function (Blueprint $table) {
            $table->dropIndex(['received_at']);
        });
    }
};
