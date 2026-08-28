<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12 index pass.
 *
 * Laravel's `constrained()` already indexes every foreign key, so what's added
 * here is the *non-FK* columns the app filters and sorts on. Each one backs a
 * query on a page a user waits for, or a job that scans a whole table.
 *
 * Deliberately not exhaustive. An index costs something on every write, so a
 * column is only indexed here when the rows it narrows can actually grow
 * without bound. `trip_members(user_id, status)` and
 * `expense_shares(expense_id, is_settled)` were both tried and dropped again:
 * a trip has tens of members, an expense has a handful of shares, and the
 * existing key already narrows to that handful — the scan that remains is
 * shorter than the index lookup that would replace it.
 *
 * One MySQL wrinkle worth knowing: when a composite index leads with a foreign
 * key column, InnoDB adopts it as the index backing that constraint and
 * discards the one it generated. The composite then can't be dropped while the
 * constraint exists (error 1553), so `down()` restores the plain index first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            // BookingService::expireUnpaid() runs hourly and on every package
            // view, and matched on three unindexed columns — a full table scan
            // of every booking ever made.
            $table->index(['status', 'payment_status', 'payment_due_at'], 'bookings_expiry_sweep_index');
        });

        Schema::table('trips', function (Blueprint $table) {
            // Browse Trips filters on both of these on every request.
            $table->index(['status', 'visibility'], 'trips_status_visibility_index');
            // Date-range filtering, and the matching service's proximity score.
            $table->index('start_date', 'trips_start_date_index');
            // Browse sorts by latest().
            $table->index('created_at', 'trips_created_at_index');
        });

        Schema::table('users', function (Blueprint $table) {
            // People discovery lists travellers and excludes suspended accounts.
            $table->index(['type', 'is_blocked'], 'users_type_blocked_index');
        });

        Schema::table('reports', function (Blueprint $table) {
            // The admin queue opens on status, and resolving a report looks its
            // subject up polymorphically — neither column was indexed at all.
            $table->index('status', 'reports_status_index');
            $table->index(['reported_type', 'reported_id'], 'reports_subject_index');
        });

        Schema::table('agencies', function (Blueprint $table) {
            // The verification queue, and the nav badge that counts it.
            $table->index('is_verified', 'agencies_is_verified_index');
        });

        Schema::table('agency_packages', function (Blueprint $table) {
            // Packages browse shows published only, ordered by departure.
            $table->index(['status', 'start_date'], 'agency_packages_status_date_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            // The admin revenue breakdown scans settled payments by month.
            $table->index(['status', 'paid_at'], 'payments_status_paid_at_index');
        });

        Schema::table('community_posts', function (Blueprint $table) {
            // Every feed query starts by excluding hidden posts, then sorts.
            $table->index(['is_hidden', 'created_at'], 'community_posts_hidden_created_index');
        });

        // ── FK-leading composites (see the note above about error 1553) ──
        // Chats are the one place rows grow without limit, so "newest 50 in
        // this chat" is worth a dedicated index in both message tables.

        Schema::table('messages', function (Blueprint $table) {
            $table->index(['chat_id', 'created_at'], 'messages_chat_created_index');
        });

        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->index(['conversation_id', 'created_at'], 'conv_messages_conversation_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $t) => $t->dropIndex('bookings_expiry_sweep_index'));

        Schema::table('trips', function (Blueprint $table) {
            $table->dropIndex('trips_status_visibility_index');
            $table->dropIndex('trips_start_date_index');
            $table->dropIndex('trips_created_at_index');
        });

        Schema::table('users', fn (Blueprint $t) => $t->dropIndex('users_type_blocked_index'));

        Schema::table('reports', function (Blueprint $table) {
            $table->dropIndex('reports_status_index');
            $table->dropIndex('reports_subject_index');
        });

        Schema::table('agencies', fn (Blueprint $t) => $t->dropIndex('agencies_is_verified_index'));

        Schema::table('agency_packages', fn (Blueprint $t) => $t->dropIndex('agency_packages_status_date_index'));

        Schema::table('payments', fn (Blueprint $t) => $t->dropIndex('payments_status_paid_at_index'));

        Schema::table('community_posts', fn (Blueprint $t) => $t->dropIndex('community_posts_hidden_created_index'));

        // Give each foreign key back a plain index of its own before removing
        // the composite it adopted, or InnoDB refuses the drop.
        Schema::table('messages', function (Blueprint $table) {
            $table->index('chat_id', 'messages_chat_id_foreign');
            $table->dropIndex('messages_chat_created_index');
        });

        Schema::table('conversation_messages', function (Blueprint $table) {
            $table->index('conversation_id', 'conversation_messages_conversation_id_foreign');
            $table->dropIndex('conv_messages_conversation_created_index');
        });
    }
};
