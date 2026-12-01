<?php

namespace App\Domain\Records;

use App\Domain\Shared\History\CanonicalValue;
use App\Domain\Shared\History\SnapshotDiff;
use App\Enums\HistoryAction;
use App\Enums\RecordStatus;
use App\Models\HistoryChange;
use App\Models\HistoryEvent;
use App\Models\Record;

class RecordHistoryService
{
    private const DETAIL_TEXT_FIELDS = [
        'affiliation',
        'bank',
    ];

    private const DETAIL_DECIMAL_FIELDS = [
        'income',
    ];

    /**
     * Build a canonical snapshot of the record and its ordered details.
     *
     * The Record's commission and return_amount are left out on purpose: they
     * are derived from the percentage and the incomes, which are tracked instead.
     *
     * @return array<string, string|null>
     */
    public function snapshot(Record $record): array
    {
        $record->load(['company', 'details']);

        return $this->buildSnapshot(
            $record->company?->name,
            $record->year,
            $record->week,
            $record->week_start_date,
            $record->week_end_date,
            $record->commission_percentage,
            $record->details->map(static fn ($detail): array => $detail->toArray())->all(),
        );
    }

    /**
     * Build the canonical snapshot that the validated replacement payload would persist.
     *
     * @param  array<string, mixed>  $record
     * @param  list<array<string, mixed>>  $details
     * @return array<string, string|null>
     */
    public function snapshotFromValidated(array $record, array $details, ?string $companyName): array
    {
        return $this->buildSnapshot(
            $companyName,
            $record['year'] ?? null,
            $record['week'] ?? null,
            $record['week_start_date'] ?? null,
            $record['week_end_date'] ?? null,
            $record['commission_percentage'] ?? null,
            $details,
        );
    }

    /**
     * Compare two canonical snapshots and return the field-level changes.
     *
     * @param  array<string, string|null>  $previous
     * @param  array<string, string|null>  $current
     * @return list<array{field_name: string, previous_value: string|null, new_value: string|null}>
     */
    public function diff(array $previous, array $current): array
    {
        return SnapshotDiff::diff($previous, $current);
    }

    /**
     * Write one HistoryEvent for a human action on the record, with its
     * field changes in the given order (SPEC 31). The caller puts the `status`
     * change first when there is one. Must run inside the caller's transaction.
     *
     * @param  list<array{field_name: string, previous_value: string|null, new_value: string|null}>  $changes
     */
    public function writeEvent(
        Record $record,
        HistoryAction $action,
        int $userId,
        string $reason,
        array $changes = [],
    ): HistoryEvent {
        $event = $record->historyEvents()->create([
            'user_id' => $userId,
            'action' => $action,
            'reason' => $reason,
        ]);

        $event->changes()->createMany($changes);

        return $event;
    }

    /**
     * The `status` change of an event. `$previous` is null on creation.
     *
     * @return array{field_name: string, previous_value: string|null, new_value: string}
     */
    public function statusChange(?RecordStatus $previous, RecordStatus $new): array
    {
        return [
            'field_name' => 'status',
            'previous_value' => $previous?->value,
            'new_value' => $new->value,
        ];
    }

    /**
     * Whether the record was CONFIRMED at some point: some change of its
     * history set `status` to CONFIRMED (manual creation, confirmation).
     * Call it inside the transaction, with the Record locked.
     */
    public function hasBeenConfirmed(Record $record): bool
    {
        return HistoryChange::query()
            ->where('field_name', 'status')
            ->where('new_value', RecordStatus::CONFIRMED->value)
            ->whereHas('event', fn ($query) => $query->where('record_id', $record->id))
            ->exists();
    }

    /**
     * @param  iterable<array<string, mixed>>  $details
     * @return array<string, string|null>
     */
    private function buildSnapshot(
        ?string $companyName,
        mixed $year,
        mixed $week,
        mixed $weekStartDate,
        mixed $weekEndDate,
        mixed $commissionPercentage,
        iterable $details,
    ): array {
        $snapshot = [
            'company' => CanonicalValue::string($companyName),
            'year' => CanonicalValue::integer($year),
            'week' => CanonicalValue::integer($week),
            'week_start_date' => CanonicalValue::date($weekStartDate),
            'week_end_date' => CanonicalValue::date($weekEndDate),
            'commission_percentage' => CanonicalValue::decimal($commissionPercentage),
        ];

        foreach ($details as $detail) {
            $order = (int) $detail['order'];
            $snapshot["details[{$order}].order"] = CanonicalValue::integer($detail['order']);

            foreach (self::DETAIL_TEXT_FIELDS as $field) {
                $snapshot["details[{$order}].{$field}"] = CanonicalValue::string($detail[$field] ?? null);
            }

            foreach (self::DETAIL_DECIMAL_FIELDS as $field) {
                $snapshot["details[{$order}].{$field}"] = CanonicalValue::decimal($detail[$field] ?? null);
            }
        }

        return $snapshot;
    }
}
