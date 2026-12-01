<?php

namespace Tests\Feature\Deliveries;

use App\Enums\HistoryAction;
use App\Enums\UserRole;
use App\Models\Delivery;
use App\Models\HistoryChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\Concerns\AssertsHistoryEvents;
use Tests\Support\Concerns\BuildsDeliveryPayloads;
use Tests\TestCase;

class UpdateDeliveryTest extends TestCase
{
    use AssertsHistoryEvents, BuildsDeliveryPayloads, RefreshDatabase;

    public function test_second_preparation_updates_the_same_delivery_and_records_changes(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = $this->createRecordWithReturn('9800.00');

        $deliveryId = $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload())
            ->assertOk()
            ->json('data.id');

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload([
                'delivery_date' => '2026-09-19',
                'delivered_by_name' => 'Maria Lopez Actualizada',
                'received_by_name' => '   ',
                'denominations' => [
                    ['value' => '1000.00', 'quantity' => 9],
                    ['value' => '500.00', 'quantity' => 1],
                    ['value' => '200.00', 'quantity' => 1],
                    ['value' => '100.00', 'quantity' => 1],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('data.id', $deliveryId)
            ->assertJsonPath('data.delivery_date', '2026-09-19')
            ->assertJsonPath('data.delivered_by_name', 'Maria Lopez Actualizada')
            ->assertJsonPath('data.received_by_name', null)
            ->assertJsonPath('data.prepared_return_amount', '9800.00')
            ->assertJsonPath('data.is_stale', false);

        $this->assertDatabaseCount('deliveries', 1);
        $this->assertDatabaseHas('deliveries', [
            'id' => $deliveryId,
            'record_id' => $record->id,
            'received_by_name' => null,
            'prepared_return_amount' => '9800.00',
        ]);
        $this->assertDatabaseCount('delivery_cash_denominations', 4);
        $this->assertDatabaseHas('delivery_cash_denominations', [
            'delivery_id' => $deliveryId,
            'value' => '1000.00',
            'quantity' => 9,
        ]);

        $events = $this->historyEventsOf($record);
        $this->assertSame(
            [HistoryAction::DELIVERY_CREATED->value, HistoryAction::DELIVERY_UPDATED->value],
            array_column($events, 0),
        );

        $updated = $this->latestHistoryEvent($record);
        $this->assertSame('Preparación de entrega actualizada', $updated->reason);
        $this->assertSame($deliveryId, $updated->delivery_id);
        $this->assertSame($editor->id, $updated->user_id);
        $this->assertSame([
            ['delivery_date', '2026-09-18', '2026-09-19'],
            ['delivered_by_name', 'Maria Lopez', 'Maria Lopez Actualizada'],
            ['received_by_name', 'Juan Perez', null],
            ['denominations[1000.00]', '5', '9'],
            ['denominations[500.00]', '5', '1'],
            ['denominations[200.00]', '10', '1'],
            ['denominations[100.00]', '3', '1'],
        ], $events[1][2]);
    }

    public function test_identical_preparation_is_a_noop_without_history_or_timestamp_changes(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = $this->createRecordWithReturn('9800.00');

        $delivery = $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload())
            ->assertOk()
            ->json('data');

        $updatedAt = Delivery::query()->findOrFail($delivery['id'])->updated_at->toISOString();

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload([
                'delivered_by_name' => '  Maria Lopez  ',
                'denominations' => [
                    ['value' => '100', 'quantity' => 3],
                    ['value' => '200.0', 'quantity' => 10],
                    ['value' => '500', 'quantity' => 5],
                    ['value' => '1000.00', 'quantity' => 5],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('data.id', $delivery['id']);

        $this->assertSame(
            $updatedAt,
            Delivery::query()->findOrFail($delivery['id'])->updated_at->toISOString(),
        );
        // Only the delivery_created event of the first preparation.
        $this->assertDatabaseCount('history_events', 1);
        $this->assertDatabaseCount('history_changes', 10);
        $this->assertDatabaseCount('delivery_cash_denominations', 4);
    }

    public function test_stale_delivery_is_reported_and_can_be_updated_in_the_same_row(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = $this->createRecordWithReturn('9800.00');

        $deliveryId = $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload())
            ->assertOk()
            ->json('data.id');

        $record->update(['return_amount' => '10000.00']);

        $this->actingAs($editor, 'web')
            ->getJson('/api/records/'.$record->id.'/delivery')
            ->assertOk()
            ->assertJsonPath('data.id', $deliveryId)
            ->assertJsonPath('data.prepared_return_amount', '9800.00')
            ->assertJsonPath('data.current_return_amount', '10000.00')
            ->assertJsonPath('data.is_stale', true);

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload([
                'denominations' => [
                    ['value' => '1000.00', 'quantity' => 10],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('data.id', $deliveryId)
            ->assertJsonPath('data.prepared_return_amount', '10000.00')
            ->assertJsonPath('data.current_return_amount', '10000.00')
            ->assertJsonPath('data.is_stale', false);

        $this->assertDatabaseCount('deliveries', 1);
        $this->assertDatabaseHas('deliveries', [
            'id' => $deliveryId,
            'prepared_return_amount' => '10000.00',
        ]);
        $updated = $this->latestHistoryEvent($record);
        $this->assertSame(HistoryAction::DELIVERY_UPDATED, $updated->action);
        $this->assertSame($deliveryId, $updated->delivery_id);
        $this->assertEventHasChanges($updated, [
            ['prepared_return_amount', '9800.00', '10000.00'],
        ]);
    }

    public function test_delivery_events_are_visible_in_the_existing_record_history(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $viewer = User::factory()->create(['role' => UserRole::VIEWER]);
        $record = $this->createRecordWithReturn('9800.00');

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload())
            ->assertOk();

        $this->actingAs($viewer, 'web')
            ->getJson('/api/records/'.$record->id.'/history')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action', HistoryAction::DELIVERY_CREATED->value)
            ->assertJsonPath('data.0.reason', 'Preparación de entrega creada')
            ->assertJsonPath('data.0.delivery_id', $record->delivery->id)
            ->assertJsonCount(10, 'data.0.changes')
            ->assertJsonPath('data.0.changes.0', [
                'field_name' => 'delivery_date',
                'previous_value' => null,
                'new_value' => '2026-09-18',
            ])
            ->assertJsonPath('data.0.changes.6', [
                'field_name' => 'denominations[1000.00]',
                'previous_value' => null,
                'new_value' => '5',
            ]);
    }

    public function test_failed_history_write_rolls_back_delivery_creation(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = $this->createRecordWithReturn('9800.00');

        Event::listen('eloquent.creating: '.HistoryChange::class, static function (): void {
            throw new \RuntimeException('Simulated delivery history failure.');
        });

        try {
            $this->actingAs($editor, 'web')
                ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload())
                ->assertStatus(500);
        } finally {
            Event::forget('eloquent.creating: '.HistoryChange::class);
        }

        $this->assertDatabaseCount('deliveries', 0);
        $this->assertDatabaseCount('delivery_cash_denominations', 0);
        $this->assertNoHistoryWritten();
    }

    public function test_failed_history_write_rolls_back_delivery_update(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = $this->createRecordWithReturn('9800.00');

        $deliveryId = $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload())
            ->assertOk()
            ->json('data.id');

        Event::listen('eloquent.creating: '.HistoryChange::class, static function (): void {
            throw new \RuntimeException('Simulated delivery history failure.');
        });

        try {
            $this->actingAs($editor, 'web')
                ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload([
                    'delivered_by_name' => 'Rollback Name',
                ]))
                ->assertStatus(500);
        } finally {
            Event::forget('eloquent.creating: '.HistoryChange::class);
        }

        $this->assertDatabaseHas('deliveries', [
            'id' => $deliveryId,
            'delivered_by_name' => 'Maria Lopez',
        ]);
        $this->assertDatabaseCount('delivery_cash_denominations', 4);
        // The delivery_created event survives; the failed update leaves nothing.
        $this->assertDatabaseCount('history_events', 1);
        $this->assertDatabaseCount('history_changes', 10);
    }

    public function test_changing_the_split_audits_only_its_inputs(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = $this->createRecordWithReturn('200.00');
        $allCash = [
            'requested_cash_amount' => '200.00',
            'cash_commission_percentage' => '0.00',
            'denominations' => [['value' => '200.00', 'quantity' => 1]],
        ];

        $deliveryId = $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload($allCash))
            ->assertOk()
            ->json('data.id');

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload([
                'requested_cash_amount' => '100.00',
                'cash_commission_percentage' => '10.00',
                'denominations' => [['value' => '50.00', 'quantity' => 1], ['value' => '20.00', 'quantity' => 2]],
            ]))
            ->assertOk();

        $updated = $this->latestHistoryEvent($record);
        $this->assertSame(HistoryAction::DELIVERY_UPDATED, $updated->action);
        $this->assertSame($deliveryId, $updated->delivery_id);
        // The 2 split inputs + denominations: 200 removed, 50 and 20 added. Derived amounts are not audited.
        $this->assertSame([
            ['requested_cash_amount', '200.00', '100.00'],
            ['cash_commission_percentage', '0.00', '10.00'],
            ['denominations[200.00]', '1', null],
            ['denominations[50.00]', null, '1'],
            ['denominations[20.00]', null, '2'],
        ], $this->historyEventsOf($record)[1][2]);
        $this->assertEventLacksFields($updated, ['transfer_amount', 'cash_commission', 'cash_amount']);
    }

    public function test_changing_only_the_cash_commission_percentage_is_not_a_noop(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = $this->createRecordWithReturn('9800.00');

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload())
            ->assertOk();

        // 9800.00 × 0.01% = 0.98, so the 9800.00 breakdown is 0.98 over the 9799.02 to deliver.
        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload([
                'cash_commission_percentage' => '0.01',
            ]))
            ->assertOk()
            ->assertJsonPath('data.cash_commission', '0.98')
            ->assertJsonPath('data.cash_amount', '9799.02');

        $this->assertSame(
            [HistoryAction::DELIVERY_UPDATED->value, 'Preparación de entrega actualizada', [
                ['cash_commission_percentage', '0.00', '0.01'],
            ]],
            $this->historyEventsOf($record)[1],
        );
        $this->assertDatabaseCount('history_events', 2);
    }

    public function test_stale_delivery_keeps_its_split_and_the_transfer_absorbs_the_new_return(): void
    {
        $editor = User::factory()->create(['role' => UserRole::EDITOR]);
        $record = $this->createRecordWithReturn('200.00');

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload([
                'requested_cash_amount' => '100.00',
                'cash_commission_percentage' => '10.00',
                'denominations' => [['value' => '50.00', 'quantity' => 1], ['value' => '20.00', 'quantity' => 2]],
            ]))
            ->assertOk();

        $record->update(['return_amount' => '250.00']);

        // The stored split is read against the stored official return.
        $this->actingAs($editor, 'web')
            ->getJson('/api/records/'.$record->id.'/delivery')
            ->assertOk()
            ->assertJsonPath('data.is_stale', true)
            ->assertJsonPath('data.prepared_return_amount', '200.00')
            ->assertJsonPath('data.current_return_amount', '250.00')
            ->assertJsonPath('data.requested_cash_amount', '100.00')
            ->assertJsonPath('data.transfer_amount', '100.00');

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload([
                'requested_cash_amount' => '100.00',
                'cash_commission_percentage' => '10.00',
                'denominations' => [['value' => '50.00', 'quantity' => 1], ['value' => '20.00', 'quantity' => 2]],
            ]))
            ->assertOk()
            ->assertJsonPath('data.is_stale', false)
            ->assertJsonPath('data.prepared_return_amount', '250.00')
            ->assertJsonPath('data.transfer_amount', '150.00')
            ->assertJsonPath('data.cash_amount', '90.00');
    }
}
