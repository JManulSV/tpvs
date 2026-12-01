<?php

namespace Tests\Support\Concerns;

use App\Enums\HistoryAction;
use App\Models\HistoryChange;
use App\Models\HistoryEvent;
use App\Models\Record;

/** Assertions over the grouped history of SPEC 31: one event, its ordered changes. */
trait AssertsHistoryEvents
{
    /**
     * The record's events as [action, reason, [[field, previous, new], ...]],
     * oldest first, with changes in their stored order.
     *
     * @return list<array{0: string, 1: string, 2: list<array{0: string, 1: string|null, 2: string|null}>}>
     */
    protected function historyEventsOf(Record $record): array
    {
        return HistoryEvent::query()
            ->where('record_id', $record->getKey())
            ->with('changes')
            ->orderBy('id')
            ->get()
            ->map(fn (HistoryEvent $event): array => [
                $event->action->value,
                $event->reason,
                $event->changes
                    ->map(fn (HistoryChange $change): array => [
                        $change->field_name,
                        $change->previous_value,
                        $change->new_value,
                    ])
                    ->all(),
            ])
            ->all();
    }

    /** The newest event of the record, with its changes loaded. */
    protected function latestHistoryEvent(Record $record): HistoryEvent
    {
        return HistoryEvent::query()
            ->where('record_id', $record->getKey())
            ->with('changes')
            ->latest('id')
            ->firstOrFail();
    }

    /**
     * Assert the record has exactly one event and return it.
     *
     * @param  list<array{0: string, 1: string|null, 2: string|null}>  $changes  [field, previous, new]
     */
    protected function assertSingleHistoryEvent(
        Record $record,
        HistoryAction $action,
        string $reason,
        array $changes,
        ?int $userId = null,
        ?int $deliveryId = null,
    ): HistoryEvent {
        $this->assertSame([[$action->value, $reason, $changes]], $this->historyEventsOf($record));

        $event = $this->latestHistoryEvent($record);

        if ($userId !== null) {
            $this->assertSame($userId, $event->user_id);
        }

        $this->assertSame($deliveryId, $event->delivery_id);

        return $event;
    }

    /**
     * Assert the record has exactly one event, with this action and reason, and return it.
     * Use it when only some of the event's changes matter; see assertEventHasChanges().
     */
    protected function assertOnlyHistoryEvent(
        Record $record,
        HistoryAction $action,
        string $reason,
        ?int $userId = null,
    ): HistoryEvent {
        $this->assertSame(1, HistoryEvent::query()->where('record_id', $record->getKey())->count());

        $event = $this->latestHistoryEvent($record);
        $this->assertSame($action, $event->action);
        $this->assertSame($reason, $event->reason);

        if ($userId !== null) {
            $this->assertSame($userId, $event->user_id);
        }

        return $event;
    }

    /**
     * @param  list<array{0: string, 1: string|null, 2: string|null}>  $expected  [field, previous, new]
     */
    protected function assertEventHasChanges(HistoryEvent $event, array $expected): void
    {
        $changes = $event->changes
            ->map(fn (HistoryChange $change): array => [$change->field_name, $change->previous_value, $change->new_value])
            ->all();

        foreach ($expected as $change) {
            $this->assertContains($change, $changes);
        }
    }

    /**
     * @param  list<string>  $fields
     */
    protected function assertEventLacksFields(HistoryEvent $event, array $fields): void
    {
        $names = $event->changes->pluck('field_name')->all();

        foreach ($fields as $field) {
            $this->assertNotContains($field, $names);
        }
    }

    protected function assertNoHistoryWritten(): void
    {
        $this->assertDatabaseCount('history_events', 0);
        $this->assertDatabaseCount('history_changes', 0);
    }
}
