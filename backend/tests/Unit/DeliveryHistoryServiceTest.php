<?php

namespace Tests\Unit;

use App\Domain\Deliveries\DeliveryHistoryService;
use App\Enums\HistoryAction;
use App\Models\Delivery;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Concerns\AssertsHistoryEvents;
use Tests\TestCase;

class DeliveryHistoryServiceTest extends TestCase
{
    use AssertsHistoryEvents, RefreshDatabase;

    public function test_snapshot_canonicalizes_delivery_fields_and_sorts_denominations(): void
    {
        $record = Record::factory()->create();
        $delivery = Delivery::factory()->for($record)->create([
            'delivery_date' => '2026-09-18',
            'delivered_by_name' => '  Maria Lopez  ',
            'received_by_name' => null,
            'prepared_return_amount' => '9800',
        ]);
        $delivery->cashDenominations()->createMany([
            ['value' => '100.00', 'quantity' => 3],
            ['value' => '1000.00', 'quantity' => 5],
            ['value' => '500.00', 'quantity' => 5],
            ['value' => '200.00', 'quantity' => 10],
        ]);

        $snapshot = $this->service()->snapshot($delivery);

        $this->assertSame([
            'delivery_date' => '2026-09-18',
            'delivered_by_name' => 'Maria Lopez',
            'received_by_name' => null,
            'prepared_return_amount' => '9800.00',
            'requested_cash_amount' => '9800.00',
            'cash_commission_percentage' => '0.00',
            'denominations[1000.00]' => '5',
            'denominations[500.00]' => '5',
            'denominations[200.00]' => '10',
            'denominations[100.00]' => '3',
        ], $snapshot);
    }

    public function test_snapshot_omits_denominations_that_are_not_persisted(): void
    {
        $record = Record::factory()->create();
        $delivery = Delivery::factory()->for($record)->create([
            'prepared_return_amount' => '0.00',
        ]);

        $snapshot = $this->service()->snapshot($delivery);

        $this->assertSame([
            'delivery_date' => $delivery->delivery_date->toDateString(),
            'delivered_by_name' => $delivery->delivered_by_name,
            'received_by_name' => $delivery->received_by_name,
            'prepared_return_amount' => '0.00',
            'requested_cash_amount' => '0.00',
            'cash_commission_percentage' => '0.00',
        ], $snapshot);
    }

    public function test_diff_detects_added_removed_and_changed_denominations(): void
    {
        $changes = collect($this->service()->diff(
            [
                'delivery_date' => '2026-09-18',
                'prepared_return_amount' => '9800.00',
                'denominations[1000.00]' => '5',
                'denominations[500.00]' => '5',
            ],
            [
                'delivery_date' => '2026-09-19',
                'prepared_return_amount' => '9800.00',
                'denominations[1000.00]' => '6',
                'denominations[100.00]' => '3',
            ],
        ))->keyBy('field_name');

        $this->assertSame('2026-09-18', $changes['delivery_date']['previous_value']);
        $this->assertSame('2026-09-19', $changes['delivery_date']['new_value']);
        $this->assertSame('5', $changes['denominations[1000.00]']['previous_value']);
        $this->assertSame('6', $changes['denominations[1000.00]']['new_value']);
        $this->assertSame('5', $changes['denominations[500.00]']['previous_value']);
        $this->assertNull($changes['denominations[500.00]']['new_value']);
        $this->assertNull($changes['denominations[100.00]']['previous_value']);
        $this->assertSame('3', $changes['denominations[100.00]']['new_value']);
        $this->assertArrayNotHasKey('prepared_return_amount', $changes->all());
    }

    public function test_diff_does_not_report_canonical_equivalents(): void
    {
        $this->assertSame([], $this->service()->diff(
            ['prepared_return_amount' => '9800.00', 'denominations[1000.00]' => '5'],
            ['prepared_return_amount' => '9800.00', 'denominations[1000.00]' => '5'],
        ));
    }

    public function test_update_writes_one_event_with_the_changed_fields_and_the_delivery_id(): void
    {
        $record = Record::factory()->create();
        $user = User::factory()->create();
        $delivery = Delivery::factory()->for($record)->create(['delivery_date' => '2026-09-19']);
        $delivery->cashDenominations()->create(['value' => '1000.00', 'quantity' => 6]);
        $delivery->cashDenominations()->create(['value' => '500.00', 'quantity' => 2]);
        $before = [
            ...$this->service()->snapshot($delivery),
            'delivery_date' => '2026-09-18',
            'denominations[1000.00]' => '5',
        ];
        unset($before['denominations[500.00]']);

        $event = $this->service()->writeDeliveryUpdated($delivery, $before, $user->id);

        $this->assertNotNull($event);
        $this->assertSingleHistoryEvent($record, HistoryAction::DELIVERY_UPDATED, 'Preparación de entrega actualizada', [
            ['delivery_date', '2026-09-18', '2026-09-19'],
            ['denominations[1000.00]', '5', '6'],
            ['denominations[500.00]', null, '2'],
        ], $user->id, $delivery->id);
    }

    public function test_creation_writes_one_event_with_a_change_for_every_persisted_field(): void
    {
        $record = Record::factory()->create();
        $user = User::factory()->create();
        $delivery = Delivery::factory()->for($record)->create([
            'delivery_date' => '2026-09-18',
            'delivered_by_name' => 'Maria Lopez',
            'received_by_name' => 'Juan Perez',
            'prepared_return_amount' => '9800.00',
            'requested_cash_amount' => '5000.00',
            'cash_commission_percentage' => '0.00',
        ]);
        $delivery->cashDenominations()->create(['value' => '1000.00', 'quantity' => 5]);

        $this->service()->writeDeliveryCreated($delivery, $user->id);

        $this->assertSingleHistoryEvent($record, HistoryAction::DELIVERY_CREATED, 'Preparación de entrega creada', [
            ['delivery_date', null, '2026-09-18'],
            ['delivered_by_name', null, 'Maria Lopez'],
            ['received_by_name', null, 'Juan Perez'],
            ['prepared_return_amount', null, '9800.00'],
            ['requested_cash_amount', null, '5000.00'],
            ['cash_commission_percentage', null, '0.00'],
            ['denominations[1000.00]', null, '5'],
        ], $user->id, $delivery->id);
    }

    public function test_update_without_differences_writes_nothing(): void
    {
        $delivery = Delivery::factory()->create();
        $delivery->cashDenominations()->create(['value' => '1000.00', 'quantity' => 5]);

        $event = $this->service()->writeDeliveryUpdated(
            $delivery,
            $this->service()->snapshot($delivery),
            User::factory()->create()->id,
        );

        $this->assertNull($event);
        $this->assertNoHistoryWritten();
    }

    public function test_document_generated_is_an_event_without_changes(): void
    {
        $delivery = Delivery::factory()->create();
        $user = User::factory()->create();

        $this->service()->writeDocumentGenerated($delivery, $user->id);

        $this->assertSingleHistoryEvent(
            $delivery->record,
            HistoryAction::DOCUMENT_GENERATED,
            'Documento Word generado',
            [],
            $user->id,
            $delivery->id,
        );
    }

    private function service(): DeliveryHistoryService
    {
        return app(DeliveryHistoryService::class);
    }
}
