<?php

namespace Tests\Feature\Records;

use App\Enums\RecordStatus;
use App\Models\Image;
use App\Models\Record;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class PurgeErrorRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Record::flushEventListeners();

        parent::tearDown();
    }

    public function test_purges_only_error_records_older_than_thirty_days(): void
    {
        Storage::fake('record_images');
        Storage::disk('record_images')->put('old-error.png', 'bytes');

        $oldError = $this->recordUpdatedDaysAgo(RecordStatus::ERROR, 31);
        Image::factory()->for($oldError, 'record')->create(['file_path' => 'old-error.png']);
        $recentError = $this->recordUpdatedDaysAgo(RecordStatus::ERROR, 29);
        $oldNeedsReview = $this->recordUpdatedDaysAgo(RecordStatus::NEEDS_REVIEW, 90);
        $oldConfirmed = $this->recordUpdatedDaysAgo(RecordStatus::CONFIRMED, 90);

        $this->artisan('records:purge-errors')->assertExitCode(0);

        $this->assertDatabaseMissing('records', ['id' => $oldError->id]);
        $this->assertDatabaseMissing('images', ['record_id' => $oldError->id]);
        Storage::disk('record_images')->assertMissing('old-error.png');
        $this->assertDatabaseHas('records', ['id' => $recentError->id]);
        $this->assertDatabaseHas('records', ['id' => $oldNeedsReview->id]);
        $this->assertDatabaseHas('records', ['id' => $oldConfirmed->id]);
    }

    public function test_running_twice_is_safe_and_deletes_nothing_the_second_time(): void
    {
        $this->recordUpdatedDaysAgo(RecordStatus::ERROR, 45);

        $this->artisan('records:purge-errors')->assertExitCode(0);
        $this->artisan('records:purge-errors')->assertExitCode(0);

        $this->assertDatabaseCount('records', 0);
    }

    public function test_exits_successfully_when_there_is_nothing_to_purge(): void
    {
        $this->artisan('records:purge-errors')->assertExitCode(0);
    }

    public function test_a_failing_record_does_not_stop_the_run(): void
    {
        $failing = $this->recordUpdatedDaysAgo(RecordStatus::ERROR, 40);
        $other = $this->recordUpdatedDaysAgo(RecordStatus::ERROR, 40);

        Record::deleting(static function (Record $record) use ($failing): void {
            if ($record->getKey() === $failing->getKey()) {
                throw new RuntimeException('Simulated failure for one record.');
            }
        });

        $this->artisan('records:purge-errors')->assertExitCode(0);

        $this->assertDatabaseHas('records', ['id' => $failing->id]);
        $this->assertDatabaseMissing('records', ['id' => $other->id]);
    }

    public function test_is_scheduled_daily_at_two_in_the_business_timezone(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'records:purge-errors'));

        $this->assertNotNull($event);
        $this->assertSame('0 2 * * *', $event->expression);
        $this->assertSame(config('tpvs.business_timezone'), $event->timezone);
    }

    private function recordUpdatedDaysAgo(RecordStatus $status, int $days): Record
    {
        $record = Record::factory()->create(['status' => $status]);

        // Query builder update: keeps updated_at as set, instead of stamping "now".
        Record::query()->whereKey($record->getKey())->update(['updated_at' => now()->subDays($days)]);

        return $record->refresh();
    }
}
