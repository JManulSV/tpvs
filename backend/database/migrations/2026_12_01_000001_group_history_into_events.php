<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SPEC 31 — Historial agrupado por evento.
 *
 * Splits the flat `histories` table into a parent `history_events` table (one
 * row per human action: record, delivery, user, action, reason, date) and
 * `history_changes` (the per-field changes of each event).
 *
 * DATA LOSS: existing `histories` rows are deleted on purpose. The application
 * is not deployed yet and there is no history to keep (user decision, SPEC 31);
 * the environment is rebuilt with `migrate:fresh --seed`. The rows have to go
 * before the required `history_event_id` FK is added. `down()` restores the
 * schema only, never the data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('history_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->constrained()->restrictOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('action');
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();

            $table->index('record_id');
            $table->index('delivery_id');
            $table->index('user_id');
            $table->index('action');
            $table->index('created_at');
        });

        DB::table('histories')->delete();

        Schema::rename('histories', 'history_changes');

        // PostgreSQL keeps the old names of the primary key and its sequence
        // after a table rename; align them with the new table name.
        DB::statement('ALTER INDEX histories_pkey RENAME TO history_changes_pkey');
        DB::statement('ALTER SEQUENCE histories_id_seq RENAME TO history_changes_id_seq');

        Schema::table('history_changes', function (Blueprint $table) {
            // Constraint and index names still carry the old table name.
            $table->dropForeign('histories_record_id_foreign');
            $table->dropForeign('histories_record_detail_id_foreign');
            $table->dropForeign('histories_delivery_id_foreign');
            $table->dropForeign('histories_user_id_foreign');

            $table->dropIndex('histories_record_id_index');
            $table->dropIndex('histories_record_detail_id_index');
            $table->dropIndex('histories_delivery_id_index');
            $table->dropIndex('histories_user_id_index');
            $table->dropIndex('histories_created_at_index');

            $table->dropColumn([
                'record_id',
                'record_detail_id',
                'delivery_id',
                'user_id',
                'reason',
                'created_at',
            ]);
        });

        Schema::table('history_changes', function (Blueprint $table) {
            $table->foreignId('history_event_id')
                ->constrained('history_events')
                ->cascadeOnDelete();

            $table->index('history_event_id');
        });
    }

    public function down(): void
    {
        DB::table('history_changes')->delete();

        Schema::table('history_changes', function (Blueprint $table) {
            $table->dropForeign(['history_event_id']);
            $table->dropIndex(['history_event_id']);
            $table->dropColumn('history_event_id');
        });

        Schema::rename('history_changes', 'histories');

        DB::statement('ALTER INDEX history_changes_pkey RENAME TO histories_pkey');
        DB::statement('ALTER SEQUENCE history_changes_id_seq RENAME TO histories_id_seq');

        Schema::table('histories', function (Blueprint $table) {
            $table->foreignId('record_id')->constrained()->restrictOnDelete();
            $table->foreignId('record_detail_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();

            $table->index('record_id');
            $table->index('record_detail_id');
            $table->index('delivery_id');
            $table->index('user_id');
            $table->index('created_at');
        });

        Schema::dropIfExists('history_events');
    }
};
