<?php

namespace Tests\Feature\Records;

use App\Enums\RecordStatus;
use App\Models\HistoryEvent;
use App\Models\Image;
use App\Models\Record;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeleteCanceledRecordsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_removes_canceled_records_with_their_evidence_and_the_status(): void
    {
        Storage::fake('record_images');
        Storage::disk('record_images')->put('canceled.png', 'bytes');

        // Reopen the constraint as it was before SPEC 37, so CANCELED rows can exist.
        DB::statement('ALTER TABLE records DROP CONSTRAINT records_status_check');
        DB::statement("ALTER TABLE records ADD CONSTRAINT records_status_check CHECK (status IN ('PENDING', 'PROCESSING', 'NEEDS_REVIEW', 'ERROR', 'CONFIRMED', 'CANCELED'))");

        $canceled = Record::factory()->create(['status' => RecordStatus::ERROR]);
        DB::table('records')->where('id', $canceled->id)->update(['status' => 'CANCELED']);
        $image = Image::factory()->for($canceled, 'record')->create(['file_path' => 'canceled.png']);
        $event = HistoryEvent::factory()->for($canceled, 'record')->create();
        DB::table('history_events')->where('id', $event->id)->update(['action' => 'record_canceled']);

        $kept = Record::factory()->create(['status' => RecordStatus::NEEDS_REVIEW]);

        $migration = require database_path('migrations/2026_12_16_000001_delete_canceled_records.php');
        $migration->up();

        $this->assertDatabaseMissing('records', ['id' => $canceled->id]);
        $this->assertDatabaseMissing('images', ['id' => $image->id]);
        $this->assertDatabaseMissing('history_events', ['id' => $event->id]);
        $this->assertDatabaseMissing('history_events', ['action' => 'record_canceled']);
        $this->assertDatabaseHas('records', ['id' => $kept->id, 'status' => RecordStatus::NEEDS_REVIEW->value]);
        Storage::disk('record_images')->assertMissing('canceled.png');

        $this->expectException(QueryException::class);
        DB::table('records')->where('id', $kept->id)->update(['status' => 'CANCELED']);
    }
}
