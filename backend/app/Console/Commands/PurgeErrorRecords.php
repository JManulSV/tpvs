<?php

namespace App\Console\Commands;

use App\Domain\Records\Actions\DeleteRecord;
use App\Enums\RecordStatus;
use App\Models\Record;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes ERROR records whose last update is older than the retention window.
 * Each record is deleted through DeleteRecord, which re-checks status and age under its lock.
 */
class PurgeErrorRecords extends Command
{
    protected $signature = 'records:purge-errors';

    protected $description = 'Delete ERROR records not updated in the last 30 days';

    private const RETENTION_DAYS = 30;

    private const CHUNK_SIZE = 100;

    public function handle(DeleteRecord $deleteRecord): int
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);
        $deleted = 0;
        $failed = 0;

        Record::query()
            ->where('status', RecordStatus::ERROR->value)
            ->where('updated_at', '<', $cutoff)
            ->chunkById(self::CHUNK_SIZE, function ($records) use ($deleteRecord, $cutoff, &$deleted, &$failed): void {
                foreach ($records as $record) {
                    try {
                        $wasDeleted = $deleteRecord->handle(
                            $record,
                            null,
                            static fn (Record $locked): bool => $locked->status === RecordStatus::ERROR
                                && $locked->updated_at->lt($cutoff),
                        );

                        if ($wasDeleted) {
                            $deleted++;
                        }
                    } catch (Throwable $exception) {
                        $failed++;
                        Log::error(sprintf(
                            'records:purge-errors failed record_id=%d exception=%s message="%s"',
                            $record->getKey(),
                            $exception::class,
                            str_replace('"', '\\"', $exception->getMessage()),
                        ));
                    }
                }
            });

        Log::info(sprintf(
            'records:purge-errors deleted=%d failed=%d cutoff=%s',
            $deleted,
            $failed,
            $cutoff->toIso8601String(),
        ));

        $this->info(sprintf('Deleted %d ERROR record(s); %d failed.', $deleted, $failed));

        return self::SUCCESS;
    }
}
