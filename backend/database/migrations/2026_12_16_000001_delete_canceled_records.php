<?php

use App\Domain\Images\RecordImageStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SPEC 37: the CANCELED status is removed. The canceled records are deleted with their
 * image rows, AI processings, deliveries, cash denominations and history, and CANCELED
 * leaves records_status_check. Back up the database before running it: this is irreversible
 * for the data (the operator takes the backup, nothing here does).
 */
return new class extends Migration
{
    /**
     * Runs outside the migration transaction so the image files are removed only after
     * the rows are committed, as in DeleteRecord.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $filePaths = DB::transaction(function (): array {
            $recordIds = DB::table('records')->where('status', 'CANCELED')->pluck('id');

            if ($recordIds->isEmpty()) {
                return [];
            }

            $filePaths = DB::table('images')->whereIn('record_id', $recordIds)->pluck('file_path')->all();

            // history_events.record_id is restrictOnDelete: events go first. The rest cascades from records.
            DB::table('history_events')->whereIn('record_id', $recordIds)->delete();
            DB::table('records')->whereIn('id', $recordIds)->delete();

            return $filePaths;
        });

        $imageStorage = app(RecordImageStorage::class);
        foreach ($filePaths as $path) {
            $imageStorage->deleteQuietly($path);
        }

        DB::statement('ALTER TABLE records DROP CONSTRAINT IF EXISTS records_status_check');
        DB::statement(<<<'SQL'
            ALTER TABLE records
            ADD CONSTRAINT records_status_check
            CHECK (status IN ('PENDING', 'PROCESSING', 'NEEDS_REVIEW', 'ERROR', 'CONFIRMED'))
        SQL);
    }

    /**
     * Restores the constraint only. The deleted records are not recoverable from here.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE records DROP CONSTRAINT IF EXISTS records_status_check');
        DB::statement(<<<'SQL'
            ALTER TABLE records
            ADD CONSTRAINT records_status_check
            CHECK (status IN ('PENDING', 'PROCESSING', 'NEEDS_REVIEW', 'ERROR', 'CONFIRMED', 'CANCELED'))
        SQL);
    }
};
