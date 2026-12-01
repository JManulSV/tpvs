<?php

namespace App\Domain\Deliveries;

use App\Domain\Shared\History\CanonicalValue;
use App\Domain\Shared\History\SnapshotDiff;
use App\Enums\HistoryAction;
use App\Models\Delivery;
use App\Models\HistoryEvent;

class DeliveryHistoryService
{
    public function __construct(private readonly DeliveryInputNormalizer $normalizer) {}

    /**
     * Build a canonical snapshot of the delivery and its cash denominations.
     *
     * @return array<string, string|null>
     */
    public function snapshot(Delivery $delivery): array
    {
        $delivery->load('cashDenominations');

        return $this->buildSnapshot(
            $delivery->delivery_date,
            $delivery->delivered_by_name,
            $delivery->received_by_name,
            $delivery->prepared_return_amount,
            $delivery->requested_cash_amount,
            $delivery->cash_commission_percentage,
            $delivery->cashDenominations->map(static fn ($denomination): array => [
                'value' => $denomination->value,
                'quantity' => $denomination->quantity,
            ])->all(),
        );
    }

    /**
     * Build the canonical snapshot that the validated replacement payload would persist.
     *
     * @param  iterable<array{value: string, quantity: int}>  $denominations
     * @return array<string, string|null>
     */
    public function snapshotFromValues(
        mixed $deliveryDate,
        mixed $deliveredByName,
        mixed $receivedByName,
        mixed $preparedReturnAmount,
        mixed $requestedCashAmount,
        mixed $cashCommissionPercentage,
        iterable $denominations,
    ): array {
        return $this->buildSnapshot(
            $deliveryDate,
            $deliveredByName,
            $receivedByName,
            $preparedReturnAmount,
            $requestedCashAmount,
            $cashCommissionPercentage,
            $denominations,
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
     * One delivery_created event: every field and denomination goes from null
     * to its stored value (SPEC 31).
     */
    public function writeDeliveryCreated(Delivery $delivery, int $userId): HistoryEvent
    {
        return $this->writeEvent(
            $delivery,
            HistoryAction::DELIVERY_CREATED,
            $userId,
            'Preparación de entrega creada',
            $this->diff([], $this->snapshot($delivery)),
        );
    }

    /**
     * One delivery_updated event with the changes from $before to the stored
     * delivery. Writes nothing when nothing changed.
     *
     * @param  array<string, string|null>  $before
     */
    public function writeDeliveryUpdated(Delivery $delivery, array $before, int $userId): ?HistoryEvent
    {
        $changes = $this->diff($before, $this->snapshot($delivery));

        if ($changes === []) {
            return null;
        }

        return $this->writeEvent(
            $delivery,
            HistoryAction::DELIVERY_UPDATED,
            $userId,
            'Preparación de entrega actualizada',
            $changes,
        );
    }

    /**
     * Record that the Word document was generated; an event with no changes.
     */
    public function writeDocumentGenerated(Delivery $delivery, int $userId): HistoryEvent
    {
        return $this->writeEvent(
            $delivery,
            HistoryAction::DOCUMENT_GENERATED,
            $userId,
            'Documento Word generado',
        );
    }

    /**
     * Delivery events belong to the delivery's record too, so they show in the
     * record's history. Must run inside the caller's transaction.
     *
     * @param  list<array{field_name: string, previous_value: string|null, new_value: string|null}>  $changes
     */
    private function writeEvent(
        Delivery $delivery,
        HistoryAction $action,
        int $userId,
        string $reason,
        array $changes = [],
    ): HistoryEvent {
        $event = $delivery->historyEvents()->create([
            'record_id' => $delivery->record_id,
            'user_id' => $userId,
            'action' => $action,
            'reason' => $reason,
        ]);

        $event->changes()->createMany($changes);

        return $event;
    }

    /**
     * @param  iterable<array{value: string, quantity: int}>  $denominations
     * @return array<string, string|null>
     */
    private function buildSnapshot(
        mixed $deliveryDate,
        mixed $deliveredByName,
        mixed $receivedByName,
        mixed $preparedReturnAmount,
        mixed $requestedCashAmount,
        mixed $cashCommissionPercentage,
        iterable $denominations,
    ): array {
        $snapshot = [
            'delivery_date' => CanonicalValue::date($deliveryDate),
            'delivered_by_name' => CanonicalValue::string($deliveredByName),
            'received_by_name' => CanonicalValue::string($receivedByName),
            'prepared_return_amount' => $this->normalizer->canonicalAmount($preparedReturnAmount),
            // The split inputs (SPEC 28). transfer_amount, cash_commission and cash_amount are derived and not audited.
            'requested_cash_amount' => $this->normalizer->canonicalAmount($requestedCashAmount),
            'cash_commission_percentage' => $this->normalizer->canonicalAmount($cashCommissionPercentage),
        ];

        $ordered = [];

        foreach ($denominations as $denomination) {
            $value = $this->normalizer->canonicalAmount($denomination['value']);
            $ordered[$value] = CanonicalValue::integer($denomination['quantity']);
        }

        uksort(
            $ordered,
            static fn (string $left, string $right): int => (float) $right <=> (float) $left,
        );

        foreach ($ordered as $value => $quantity) {
            $snapshot["denominations[{$value}]"] = $quantity;
        }

        return $snapshot;
    }
}
