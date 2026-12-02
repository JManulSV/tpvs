<?php

namespace App\Domain\Records\Actions;

use App\Domain\Records\Exceptions\RecordCancellationBlocked;
use App\Domain\Records\RecordHistoryService;
use App\Enums\HistoryAction;
use App\Enums\RecordStatus;
use App\Models\Record;
use Illuminate\Support\Facades\DB;

/** Cancel a record that never reached CONFIRMED: NEEDS_REVIEW or ERROR. */
class CancelRecord
{
    public function __construct(private readonly RecordHistoryService $recordHistory) {}

    public function handle(Record $record, int $userId, string $reason): Record
    {
        return DB::transaction(function () use ($record, $userId, $reason): Record {
            $record = Record::findLockedOrFail($record->getKey());

            if (! in_array($record->status, [RecordStatus::NEEDS_REVIEW, RecordStatus::ERROR], true)) {
                throw RecordCancellationBlocked::invalidState();
            }

            $previousStatus = $record->status;
            $record->status = RecordStatus::CANCELED;
            $record->save();

            $this->recordHistory->writeEvent(
                $record,
                HistoryAction::RECORD_CANCELED,
                $userId,
                $reason,
                [$this->recordHistory->statusChange($previousStatus, RecordStatus::CANCELED)],
            );

            return $record;
        });
    }
}
