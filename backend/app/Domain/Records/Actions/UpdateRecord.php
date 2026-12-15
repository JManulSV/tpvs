<?php

namespace App\Domain\Records\Actions;

use App\Domain\Records\BusinessValidator;
use App\Domain\Records\Exceptions\RecordUpdateBlocked;
use App\Domain\Records\RecordFinancials;
use App\Domain\Records\RecordHistoryService;
use App\Enums\HistoryAction;
use App\Enums\RecordStatus;
use App\Models\Company;
use App\Models\Record;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Replace a record's header and movements. Editing a CONFIRMED record sends it
 * back to NEEDS_REVIEW and requires at least one real change. Every save writes
 * one HistoryEvent (SPEC 31): record_reopened, record_corrected or record_reviewed.
 */
class UpdateRecord
{
    public function __construct(
        private readonly BusinessValidator $businessValidator,
        private readonly RecordHistoryService $recordHistory,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function handle(Record $record, array $validated, int $userId): Record
    {
        return DB::transaction(function () use ($record, $validated, $userId): Record {
            $record = Record::findLockedOrFail($record->getKey());

            if (! in_array($record->status, [RecordStatus::NEEDS_REVIEW, RecordStatus::CONFIRMED], true)) {
                throw RecordUpdateBlocked::invalidState();
            }

            $wasConfirmed = $record->status === RecordStatus::CONFIRMED;
            $before = $this->recordHistory->snapshot($record);

            $details = $this->businessValidator->validateManualDetails($validated);
            $financials = RecordFinancials::calculate(array_column($details, 'income'), $validated['commission_percentage']);
            $companyName = Company::query()->whereKey($validated['company_id'])->value('name');
            $after = $this->recordHistory->snapshotFromValidated($validated, $details, $companyName);
            $changes = $this->recordHistory->diff($before, $after);

            if ($wasConfirmed && $changes === []) {
                throw RecordUpdateBlocked::noChanges();
            }

            $attributes = [
                'company_id' => $validated['company_id'],
                'year' => $validated['year'],
                'week' => $validated['week'],
                'week_start_date' => CarbonImmutable::parse($validated['week_start_date'])->toDateString(),
                'week_end_date' => CarbonImmutable::parse($validated['week_end_date'])->toDateString(),
                'commission_percentage' => $financials?->commissionPercentage,
                // Derived in the same transaction as the movements they come from.
                ...RecordFinancials::attributes($financials),
            ];

            if ($wasConfirmed) {
                $attributes['status'] = RecordStatus::NEEDS_REVIEW;
            }

            $record->update($attributes);
            $record->details()->delete();
            $record->details()->createMany($details);

            $this->recordHistory->writeEvent(
                $record,
                $this->historyAction($record, $wasConfirmed),
                $userId,
                $validated['reason'] ?? '',
                $wasConfirmed
                    ? [$this->recordHistory->statusChange(RecordStatus::CONFIRMED, RecordStatus::NEEDS_REVIEW), ...$changes]
                    : $changes,
            );

            return $record;
        });
    }

    /**
     * Reopening a CONFIRMED record is its own action. A NEEDS_REVIEW edit is a
     * review until the record has been CONFIRMED once, a correction afterwards.
     * Runs with the Record locked, before the new event is written.
     */
    private function historyAction(Record $record, bool $wasConfirmed): HistoryAction
    {
        if ($wasConfirmed) {
            return HistoryAction::RECORD_REOPENED;
        }

        return $this->recordHistory->hasBeenConfirmed($record)
            ? HistoryAction::RECORD_CORRECTED
            : HistoryAction::RECORD_REVIEWED;
    }
}
