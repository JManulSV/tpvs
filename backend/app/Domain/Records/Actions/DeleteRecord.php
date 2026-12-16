<?php

namespace App\Domain\Records\Actions;

use App\Domain\Images\RecordImageStorage;
use App\Domain\Records\Exceptions\RecordDeletionBlocked;
use App\Enums\RecordStatus;
use App\Models\AiProcessing;
use App\Models\Delivery;
use App\Models\HistoryEvent;
use App\Models\Image;
use App\Models\Record;
use App\Models\RecordDetail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Irreversibly deletes a record and everything derived from it.
 *
 * History events are removed explicitly because their foreign keys are restrictOnDelete.
 * Details, image, AI processings, delivery and cash denominations fall through cascades.
 * Image files are removed only after the transaction commits.
 *
 * `$userId` is null when no user is behind the call (the purge command). An optional
 * `$stillDeletable` guard runs under the row lock, so a caller can re-check its own
 * condition atomically; when it returns false nothing is deleted.
 */
class DeleteRecord
{
    private const DELETABLE_STATUSES = [
        RecordStatus::NEEDS_REVIEW,
        RecordStatus::ERROR,
        RecordStatus::CONFIRMED,
    ];

    public function __construct(private readonly RecordImageStorage $imageStorage) {}

    /**
     * @param  (\Closure(Record): bool)|null  $stillDeletable
     * @return bool false when the guard rejected the locked record and nothing was deleted
     */
    public function handle(Record $record, ?int $userId, ?\Closure $stillDeletable = null): bool
    {
        /** @var array{previous_status: string, company_id: ?int, record_id: int, counts: array<string, int>, file_path: ?string}|null $result */
        $result = DB::transaction(function () use ($record, $stillDeletable): ?array {
            $locked = Record::findLockedOrFail($record->getKey());

            if (! in_array($locked->status, self::DELETABLE_STATUSES, true)) {
                throw RecordDeletionBlocked::invalidState();
            }

            if ($stillDeletable !== null && ! $stillDeletable($locked)) {
                return null;
            }

            $image = Image::query()->where('record_id', $locked->getKey())->first();

            $counts = [
                'history_events' => HistoryEvent::query()->where('record_id', $locked->getKey())->count(),
                'record_details' => RecordDetail::query()->where('record_id', $locked->getKey())->count(),
                'images' => $image ? 1 : 0,
                'ai_processings' => $image
                    ? AiProcessing::query()->where('image_id', $image->getKey())->count()
                    : 0,
                'deliveries' => Delivery::query()->where('record_id', $locked->getKey())->count(),
            ];

            $previousStatus = $locked->status->value;
            $companyId = $locked->company_id;
            $recordId = $locked->getKey();

            HistoryEvent::query()->where('record_id', $recordId)->delete();
            $locked->delete();

            return [
                'previous_status' => $previousStatus,
                'company_id' => $companyId,
                'record_id' => $recordId,
                'counts' => $counts,
                'file_path' => $image?->file_path,
            ];
        });

        if ($result === null) {
            return false;
        }

        if ($result['file_path'] !== null) {
            $this->imageStorage->deleteQuietly($result['file_path']);
        }

        $this->logDeletion($userId, $result);

        return true;
    }

    /**
     * @param  array{previous_status: string, company_id: ?int, record_id: int, counts: array<string, int>, file_path: ?string}  $result
     */
    private function logDeletion(?int $userId, array $result): void
    {
        $counts = $result['counts'];

        Log::info(sprintf(
            'record.deleted user_id=%s record_id=%d company_id=%s previous_status=%s history_events=%d record_details=%d images=%d ai_processings=%d deliveries=%d',
            $userId ?? 'system',
            $result['record_id'],
            $result['company_id'] ?? 'null',
            $result['previous_status'],
            $counts['history_events'],
            $counts['record_details'],
            $counts['images'],
            $counts['ai_processings'],
            $counts['deliveries'],
        ));
    }
}
